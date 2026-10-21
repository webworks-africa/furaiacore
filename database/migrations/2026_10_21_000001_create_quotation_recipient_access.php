<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE public.bf_quote_shares (
 id uuid PRIMARY KEY, quote_id uuid NOT NULL, business_id uuid NOT NULL, tenant_id uuid NOT NULL,
 revision integer NOT NULL, created_by uuid NOT NULL REFERENCES public.customers(id), token_hash char(64) NOT NULL UNIQUE,
 recipient_name text NOT NULL CHECK (length(recipient_name) BETWEEN 1 AND 160),
 recipient_email text NOT NULL CHECK (length(recipient_email) BETWEEN 3 AND 254),
 expires_at timestamptz NOT NULL, revoked_at timestamptz NULL,
 created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY (quote_id, business_id, tenant_id) REFERENCES public.bf_quotes(id, business_id, tenant_id),
 FOREIGN KEY (quote_id, revision) REFERENCES public.bf_quote_revisions(quote_id, revision),
 UNIQUE (id, quote_id, revision)
);
CREATE INDEX bf_quote_shares_quote ON public.bf_quote_shares(quote_id, revision);
CREATE TABLE public.bf_quote_decisions (
 quote_id uuid NOT NULL, revision integer NOT NULL, share_id uuid NOT NULL,
 decision text NOT NULL CHECK (decision IN ('ACCEPTED','REJECTED')),
 fingerprint char(64) NOT NULL, key_hash char(64) NOT NULL,
 recipient_name text NOT NULL, recipient_email text NOT NULL,
 decided_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (quote_id, revision),
 FOREIGN KEY (share_id, quote_id, revision) REFERENCES public.bf_quote_shares(id, quote_id, revision),
 FOREIGN KEY (quote_id, revision) REFERENCES public.bf_quote_revisions(quote_id, revision)
);
CREATE OR REPLACE FUNCTION public.bf_guard_quote_decision()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
BEGIN
 RAISE EXCEPTION 'Quotation decision is immutable' USING ERRCODE = '23514';
END;
$$;
CREATE TRIGGER bf_quote_decision_immutable BEFORE UPDATE OR DELETE ON public.bf_quote_decisions
 FOR EACH ROW EXECUTE FUNCTION public.bf_guard_quote_decision();
CREATE OR REPLACE FUNCTION public.bf_guard_decided_quote()
RETURNS trigger LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp AS $$
BEGIN
 IF EXISTS (SELECT 1 FROM public.bf_quote_decisions WHERE quote_id = OLD.id AND revision = OLD.current_revision) THEN
  RAISE EXCEPTION 'Decided quotation is immutable' USING ERRCODE = '23514';
 END IF;
 RETURN NEW;
END;
$$;
CREATE TRIGGER bf_quote_decided_guard BEFORE UPDATE ON public.bf_quotes
 FOR EACH ROW EXECUTE FUNCTION public.bf_guard_decided_quote();
REVOKE ALL ON FUNCTION public.bf_guard_quote_decision() FROM PUBLIC;
REVOKE ALL ON FUNCTION public.bf_guard_decided_quote() FROM PUBLIC;
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER bf_quote_decided_guard ON public.bf_quotes;
DROP TABLE public.bf_quote_decisions, public.bf_quote_shares;
DROP FUNCTION public.bf_guard_quote_decision();
DROP FUNCTION public.bf_guard_decided_quote();
SQL);
    }
};
