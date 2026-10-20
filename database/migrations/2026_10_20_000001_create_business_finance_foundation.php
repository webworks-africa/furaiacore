<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE public.bf_businesses (
 id uuid PRIMARY KEY, tenant_id uuid NOT NULL, legal_entity_id uuid NOT NULL REFERENCES public.legal_entities(id),
 owner_customer_id uuid NOT NULL REFERENCES public.customers(id),
 environment text NOT NULL CHECK (environment = 'SANDBOX'),
 state text NOT NULL CHECK (state IN ('ACTIVE','SUSPENDED')),
 UNIQUE (id, tenant_id)
);
CREATE TABLE public.bf_memberships (
 business_id uuid NOT NULL, tenant_id uuid NOT NULL, customer_id uuid NOT NULL REFERENCES public.customers(id),
 state text NOT NULL CHECK (state IN ('ACTIVE','REVOKED')),
 permissions jsonb NOT NULL CHECK (jsonb_typeof(permissions) = 'array'),
 PRIMARY KEY (business_id, tenant_id, customer_id),
 FOREIGN KEY (business_id, tenant_id) REFERENCES public.bf_businesses(id, tenant_id)
);
CREATE TABLE public.bf_receiving_accounts (
 business_id uuid NOT NULL, tenant_id uuid NOT NULL, account_id uuid NOT NULL REFERENCES public.accounts(id),
 active boolean NOT NULL DEFAULT false,
 PRIMARY KEY (business_id, tenant_id, account_id),
 FOREIGN KEY (business_id, tenant_id) REFERENCES public.bf_businesses(id, tenant_id)
);
CREATE TABLE public.bf_settings (
 business_id uuid PRIMARY KEY, tenant_id uuid NOT NULL,
 receiving_account_id uuid NULL, content jsonb NOT NULL DEFAULT '{}'::jsonb,
 version integer NOT NULL DEFAULT 0 CHECK (version >= 0),
 FOREIGN KEY (business_id, tenant_id) REFERENCES public.bf_businesses(id, tenant_id),
 FOREIGN KEY (business_id, tenant_id, receiving_account_id)
 REFERENCES public.bf_receiving_accounts(business_id, tenant_id, account_id)
);
CREATE TABLE public.bf_contacts (
 id uuid PRIMARY KEY, business_id uuid NOT NULL, tenant_id uuid NOT NULL,
 content jsonb NOT NULL, version integer NOT NULL DEFAULT 0 CHECK (version >= 0),
 archived_at timestamptz NULL, created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (business_id, tenant_id) REFERENCES public.bf_businesses(id, tenant_id)
);
CREATE INDEX bf_contacts_scope ON public.bf_contacts (business_id, tenant_id, id);

CREATE OR REPLACE FUNCTION public.bf_lock_business(p_tenant uuid, p_customer uuid, p_business uuid, p_permission text)
RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
 PERFORM 1 FROM public.bf_businesses b JOIN public.customers o ON o.id = b.owner_customer_id
 WHERE b.id = p_business AND b.tenant_id = p_tenant AND b.state = 'ACTIVE' AND b.environment = 'SANDBOX'
 AND o.tenant_id = b.tenant_id AND o.legal_entity_id = b.legal_entity_id AND o.state <> 'SUSPENDED'
 FOR SHARE OF b, o;
 IF NOT FOUND THEN RETURN false; END IF;
 PERFORM 1 FROM public.bf_memberships m JOIN public.customers c ON c.id = m.customer_id
 JOIN public.bf_businesses b ON b.id = m.business_id AND b.tenant_id = m.tenant_id
 WHERE m.business_id = p_business AND m.tenant_id = p_tenant AND m.customer_id = p_customer
 AND m.state = 'ACTIVE' AND m.permissions ? p_permission
 AND c.tenant_id = m.tenant_id AND c.legal_entity_id = b.legal_entity_id AND c.state <> 'SUSPENDED'
 FOR SHARE OF m, c;
 RETURN FOUND;
END;
$$;
CREATE OR REPLACE FUNCTION public.bf_lock_receiving_account(p_tenant uuid, p_business uuid, p_account uuid)
RETURNS boolean LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
BEGIN
 PERFORM 1 FROM public.bf_receiving_accounts r
 JOIN public.bf_businesses b ON b.id = r.business_id AND b.tenant_id = r.tenant_id
 JOIN public.accounts a ON a.id = r.account_id
 JOIN public.currencies c ON c.code = a.currency
 WHERE r.business_id = p_business AND r.tenant_id = p_tenant AND r.account_id = p_account AND r.active
 AND b.state = 'ACTIVE' AND b.environment = 'SANDBOX' AND a.tenant_id = b.tenant_id
 AND a.legal_entity_id = b.legal_entity_id AND a.owner_kind = 'CUSTOMER'
 AND a.owner_id = b.owner_customer_id AND a.state = 'OPEN' AND c.enabled
 FOR SHARE OF r, a, c;
 RETURN FOUND;
END;
$$;
REVOKE ALL ON FUNCTION public.bf_lock_business(uuid, uuid, uuid, text) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.bf_lock_receiving_account(uuid, uuid, uuid) FROM PUBLIC;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP FUNCTION public.bf_lock_receiving_account(uuid, uuid, uuid);
DROP FUNCTION public.bf_lock_business(uuid, uuid, uuid, text);
DROP TABLE public.bf_contacts, public.bf_settings, public.bf_receiving_accounts, public.bf_memberships, public.bf_businesses;
SQL);
    }
};
