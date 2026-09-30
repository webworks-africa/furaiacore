<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION public.initialize_customer_account_balance(
    p_account_id uuid, p_tenant_id uuid, p_owner_id uuid
) RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, pg_temp
AS $$
BEGIN
    PERFORM 1 FROM public.accounts
    WHERE id = p_account_id
      AND tenant_id = p_tenant_id
      AND owner_id = p_owner_id
      AND owner_kind = 'CUSTOMER'
      AND product_code IS NOT NULL
      AND state = 'OPEN'
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'CUSTOMER_ACCOUNT_NOT_FOUND' USING ERRCODE = '22023';
    END IF;

    -- Repeated initialization cannot reset any existing projection.
    IF EXISTS (SELECT 1 FROM public.account_balances WHERE account_id = p_account_id) THEN
        RETURN;
    END IF;

    -- Never reconstruct a missing projection as zero for an account with history.
    IF EXISTS (SELECT 1 FROM public.journal_lines WHERE account_id = p_account_id) THEN
        RAISE EXCEPTION 'ACCOUNT_HAS_LEDGER_HISTORY' USING ERRCODE = '22023';
    END IF;

    INSERT INTO public.account_balances
        (account_id, posted_minor, reserved_minor, version, updated_at)
    VALUES (p_account_id, 0, 0, 0, CURRENT_TIMESTAMP);
END;
$$;
REVOKE ALL ON FUNCTION public.initialize_customer_account_balance(uuid, uuid, uuid) FROM PUBLIC;
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS public.initialize_customer_account_balance(uuid, uuid, uuid)');
    }
};
