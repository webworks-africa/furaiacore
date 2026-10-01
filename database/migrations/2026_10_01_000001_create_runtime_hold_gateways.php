<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.reserve_customer_hold(
    p_hold_id uuid, p_account_id uuid, p_operation_id uuid,
    p_currency text, p_amount bigint, p_expires_at timestamptz
) RETURNS uuid
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $$
DECLARE
    o public.operations%ROWTYPE;
    a public.accounts%ROWTYPE;
    b public.account_balances%ROWTYPE;
BEGIN
    IF p_hold_id IS NULL OR p_amount IS NULL OR p_amount <= 0 OR p_expires_at IS NULL THEN
        RAISE EXCEPTION 'INVALID_HOLD_ARGUMENTS' USING ERRCODE = '22023';
    END IF;

    SELECT * INTO o FROM public.operations WHERE id = p_operation_id FOR UPDATE;
    IF NOT FOUND OR o.kind <> 'PAYOUT' OR o.state <> 'RECEIVED'
       OR o.source_account_id IS DISTINCT FROM p_account_id
       OR o.currency IS DISTINCT FROM p_currency OR o.amount_minor <> p_amount THEN
        RAISE EXCEPTION 'HOLD_OPERATION_MISMATCH' USING ERRCODE = '22023';
    END IF;

    SELECT * INTO a FROM public.accounts WHERE id = p_account_id FOR UPDATE;
    IF NOT FOUND OR a.owner_kind <> 'CUSTOMER' OR a.owner_id IS DISTINCT FROM o.principal_id
       OR a.tenant_id IS DISTINCT FROM o.tenant_id
       OR a.legal_entity_id IS DISTINCT FROM o.legal_entity_id
       OR a.currency IS DISTINCT FROM p_currency OR a.class <> 'LIABILITY'
       OR NOT a.spendable OR a.state <> 'OPEN' THEN
        RAISE EXCEPTION 'HOLD_ACCOUNT_MISMATCH' USING ERRCODE = '22023';
    END IF;

    SELECT * INTO b FROM public.account_balances WHERE account_id = p_account_id FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'Missing account projection.';
    END IF;
    IF b.posted_minor::numeric - b.reserved_minor::numeric < p_amount::numeric THEN
        RAISE EXCEPTION 'INSUFFICIENT_AVAILABLE_FUNDS';
    END IF;

    INSERT INTO public.holds
        (id, operation_id, account_id, currency, amount_minor, state, version, expires_at)
    VALUES (p_hold_id, p_operation_id, p_account_id, p_currency, p_amount, 'ACTIVE', 0, p_expires_at);

    UPDATE public.account_balances
    SET reserved_minor = reserved_minor + p_amount, version = version + 1,
        updated_at = clock_timestamp()
    WHERE account_id = p_account_id;

    RETURN p_hold_id;
END;
$$;
REVOKE ALL ON FUNCTION public.reserve_customer_hold(uuid, uuid, uuid, text, bigint, timestamptz) FROM PUBLIC;

CREATE OR REPLACE FUNCTION public.resolve_customer_hold(p_hold_id uuid, p_target text)
RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $$
DECLARE
    h public.holds%ROWTYPE;
    b public.account_balances%ROWTYPE;
BEGIN
    IF p_target IS NULL OR p_target NOT IN ('CAPTURED', 'RELEASED', 'EXPIRED') THEN
        RAISE EXCEPTION 'INVALID_HOLD_TARGET' USING ERRCODE = '22023';
    END IF;

    IF p_target = 'EXPIRED' THEN
        -- Same instruction-before-hold order as rail submission. New attachment
        -- and submission are also guarded by the trigger below.
        PERFORM id FROM public.rail_instructions
        WHERE hold_id = p_hold_id ORDER BY id FOR UPDATE;
    END IF;

    SELECT * INTO h FROM public.holds WHERE id = p_hold_id FOR UPDATE;
    IF NOT FOUND THEN
        IF p_target = 'EXPIRED' THEN RETURN false; END IF;
        RAISE EXCEPTION 'Hold not found.';
    END IF;
    IF h.state <> 'ACTIVE' THEN
        IF p_target = 'EXPIRED' THEN RETURN false; END IF;
        RAISE EXCEPTION 'Hold is not ACTIVE: %', h.state;
    END IF;

    IF p_target = 'EXPIRED' THEN
        IF h.expires_at > clock_timestamp() OR EXISTS (
            SELECT 1 FROM public.rail_instructions
            WHERE hold_id = p_hold_id AND state IN ('UNKNOWN', 'SUBMITTING', 'SUBMITTED')
        ) THEN
            RETURN false;
        END IF;
    END IF;

    SELECT * INTO b FROM public.account_balances WHERE account_id = h.account_id FOR UPDATE;
    IF NOT FOUND OR b.reserved_minor < h.amount_minor THEN
        RAISE EXCEPTION 'HOLD_PROJECTION_MISMATCH';
    END IF;

    UPDATE public.account_balances
    SET reserved_minor = reserved_minor - h.amount_minor, version = version + 1,
        updated_at = clock_timestamp()
    WHERE account_id = h.account_id;

    UPDATE public.holds
    SET state = p_target, version = version + 1, resolved_at = clock_timestamp()
    WHERE id = p_hold_id;

    RETURN true;
END;
$$;
REVOKE ALL ON FUNCTION public.resolve_customer_hold(uuid, text) FROM PUBLIC;

CREATE OR REPLACE FUNCTION public.guard_rail_hold_submission()
RETURNS trigger
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $$
DECLARE
    h public.holds%ROWTYPE;
    needs_guard boolean;
BEGIN
    IF NEW.hold_id IS NULL THEN RETURN NEW; END IF;

    -- Initial attachment and entry into SUBMITTING must serialize with expiry.
    -- SUBMITTED after capture remains valid: the accepted dispatch transaction
    -- captures first, posts, and then updates the instruction.
    IF TG_OP = 'INSERT' THEN
        needs_guard := true;
    ELSE
        needs_guard := NEW.hold_id IS DISTINCT FROM OLD.hold_id
            OR (NEW.state = 'SUBMITTING' AND OLD.state IS DISTINCT FROM NEW.state);
    END IF;
    IF needs_guard THEN
        SELECT * INTO h FROM public.holds WHERE id = NEW.hold_id FOR UPDATE;
        IF NOT FOUND OR h.state <> 'ACTIVE' THEN
            RAISE EXCEPTION 'RAIL_HOLD_NOT_ACTIVE' USING ERRCODE = '22023';
        END IF;
        IF h.operation_id IS DISTINCT FROM NEW.operation_id
           OR h.currency IS DISTINCT FROM NEW.currency OR h.amount_minor <> NEW.amount_minor THEN
            RAISE EXCEPTION 'RAIL_HOLD_MISMATCH' USING ERRCODE = '22023';
        END IF;
    END IF;
    RETURN NEW;
END;
$$;
REVOKE ALL ON FUNCTION public.guard_rail_hold_submission() FROM PUBLIC;
DROP TRIGGER IF EXISTS rail_hold_submission_guard ON public.rail_instructions;
CREATE TRIGGER rail_hold_submission_guard
BEFORE INSERT OR UPDATE OF hold_id, state ON public.rail_instructions
FOR EACH ROW EXECUTE FUNCTION public.guard_rail_hold_submission();
SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS rail_hold_submission_guard ON public.rail_instructions;
DROP FUNCTION IF EXISTS public.guard_rail_hold_submission();
DROP FUNCTION IF EXISTS public.resolve_customer_hold(uuid, text);
DROP FUNCTION IF EXISTS public.reserve_customer_hold(uuid, uuid, uuid, text, bigint, timestamptz);
SQL);
    }
};
