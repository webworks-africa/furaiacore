<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE public.bf_quote_counters (
 business_id uuid PRIMARY KEY, tenant_id uuid NOT NULL, last_number bigint NOT NULL CHECK (last_number > 0),
 FOREIGN KEY (business_id, tenant_id) REFERENCES public.bf_businesses(id, tenant_id)
);
CREATE TABLE public.bf_quotes (
 id uuid PRIMARY KEY, business_id uuid NOT NULL, tenant_id uuid NOT NULL,
 state text NOT NULL DEFAULT 'DRAFT' CHECK (state IN ('DRAFT','ISSUED','CANCELLED')),
 current_revision integer NOT NULL DEFAULT 1 CHECK (current_revision > 0),
 version integer NOT NULL DEFAULT 0 CHECK (version >= 0), number bigint NULL CHECK (number > 0),
 cancel_reason text NULL, created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (business_id, tenant_id) REFERENCES public.bf_businesses(id, tenant_id),
 UNIQUE (id, business_id, tenant_id), UNIQUE (business_id, number)
);
CREATE INDEX bf_quotes_scope ON public.bf_quotes(business_id, tenant_id, id);
CREATE OR REPLACE FUNCTION public.bf_quote_currency(p_tenant uuid, p_customer uuid, p_business uuid, p_code text)
RETURNS integer LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE result integer;
BEGIN
 IF NOT public.bf_lock_business(p_tenant, p_customer, p_business, 'documents.draft')
 AND NOT public.bf_lock_business(p_tenant, p_customer, p_business, 'documents.issue') THEN
  RETURN NULL;
 END IF;
 SELECT exponent INTO result FROM public.currencies WHERE code = p_code AND enabled FOR SHARE;
 RETURN result;
END;
$$;
REVOKE ALL ON FUNCTION public.bf_quote_currency(uuid, uuid, uuid, text) FROM PUBLIC;
CREATE TABLE public.bf_quote_revisions (
 quote_id uuid NOT NULL, business_id uuid NOT NULL, tenant_id uuid NOT NULL,
 revision integer NOT NULL CHECK (revision > 0), content jsonb NOT NULL,
 snapshot jsonb NULL, issued_at timestamptz NULL,
 PRIMARY KEY (quote_id, revision),
 FOREIGN KEY (quote_id, business_id, tenant_id) REFERENCES public.bf_quotes(id, business_id, tenant_id),
 CHECK ((snapshot IS NULL) = (issued_at IS NULL))
);
CREATE OR REPLACE FUNCTION public.bf_guard_quote()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
BEGIN
 IF OLD.state = 'CANCELLED' OR NEW.version <> OLD.version + 1
 OR (OLD.number IS NOT NULL AND NEW.number IS DISTINCT FROM OLD.number)
 OR NEW.id <> OLD.id OR NEW.business_id <> OLD.business_id OR NEW.tenant_id <> OLD.tenant_id
 OR NEW.current_revision NOT BETWEEN OLD.current_revision AND OLD.current_revision + 1
 OR (NEW.current_revision <> OLD.current_revision AND (OLD.state <> 'ISSUED' OR NEW.state <> 'DRAFT')) THEN
  RAISE EXCEPTION 'Quotation history or transition is immutable' USING ERRCODE = '23514';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER bf_quote_guard BEFORE UPDATE ON public.bf_quotes
 FOR EACH ROW EXECUTE FUNCTION public.bf_guard_quote();
CREATE OR REPLACE FUNCTION public.bf_guard_quote_revision()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
BEGIN
 IF TG_OP = 'DELETE' OR OLD.issued_at IS NOT NULL THEN
  RAISE EXCEPTION 'Quotation revision is immutable' USING ERRCODE = '23514';
 END IF;
 IF NEW.quote_id <> OLD.quote_id OR NEW.business_id <> OLD.business_id OR NEW.tenant_id <> OLD.tenant_id
 OR NEW.revision <> OLD.revision THEN
  RAISE EXCEPTION 'Quotation revision scope is immutable' USING ERRCODE = '23514';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER bf_quote_revision_immutable BEFORE UPDATE OR DELETE ON public.bf_quote_revisions
 FOR EACH ROW EXECUTE FUNCTION public.bf_guard_quote_revision();
CREATE OR REPLACE FUNCTION public.bf_next_quote_number(p_tenant uuid, p_customer uuid, p_business uuid)
RETURNS bigint LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, pg_temp AS $$
DECLARE result bigint;
BEGIN
 IF NOT public.bf_lock_business(p_tenant, p_customer, p_business, 'documents.issue') THEN
  RAISE EXCEPTION 'Quotation numbering denied' USING ERRCODE = '42501';
 END IF;
 INSERT INTO public.bf_quote_counters(business_id, tenant_id, last_number) VALUES(p_business, p_tenant, 1)
 ON CONFLICT (business_id) DO UPDATE SET last_number = public.bf_quote_counters.last_number + 1
 RETURNING last_number INTO result;
 RETURN result;
END;
$$;
REVOKE ALL ON FUNCTION public.bf_next_quote_number(uuid, uuid, uuid) FROM PUBLIC;
REVOKE ALL ON FUNCTION public.bf_guard_quote_revision() FROM PUBLIC;
REVOKE ALL ON FUNCTION public.bf_guard_quote() FROM PUBLIC;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TABLE public.bf_quote_revisions, public.bf_quotes, public.bf_quote_counters;
DROP FUNCTION public.bf_guard_quote_revision();
DROP FUNCTION public.bf_guard_quote();
DROP FUNCTION public.bf_next_quote_number(uuid, uuid, uuid);
DROP FUNCTION public.bf_quote_currency(uuid, uuid, uuid, text);
SQL);
    }
};
