<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION post_journal(p_journal uuid)
RETURNS void
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public, pg_temp
AS $$
DECLARE
    j journals%ROWTYPE;
    x record;
    debit_sum numeric;
    credit_sum numeric;
    line_count int;
    new_amount bigint;
BEGIN
    SELECT * INTO j FROM journals WHERE id = p_journal FOR UPDATE;
    IF NOT FOUND OR j.status <> 'DRAFT' THEN
        RAISE EXCEPTION 'journal not draft';
    END IF;

    SELECT count(*),
           coalesce(sum(amount_minor) FILTER (WHERE side = 'DEBIT'), 0),
           coalesce(sum(amount_minor) FILTER (WHERE side = 'CREDIT'), 0)
      INTO line_count, debit_sum, credit_sum
      FROM journal_lines
     WHERE journal_id = p_journal;

    IF line_count < 2 OR debit_sum <> credit_sum OR debit_sum <= 0 THEN
        RAISE EXCEPTION 'unbalanced journal';
    END IF;

    IF EXISTS (
        SELECT 1
          FROM journal_lines l
          JOIN accounts a ON a.id = l.account_id
         WHERE l.journal_id = p_journal
           AND (a.currency <> j.currency
                OR a.legal_entity_id <> j.legal_entity_id
                OR a.state <> 'OPEN')
    ) THEN
        RAISE EXCEPTION 'account mismatch or closed';
    END IF;

    FOR x IN
        SELECT DISTINCT account_id
          FROM journal_lines
         WHERE journal_id = p_journal
         ORDER BY account_id
    LOOP
        PERFORM 1 FROM account_balances WHERE account_id = x.account_id FOR UPDATE;
        IF NOT FOUND THEN
            RAISE EXCEPTION 'missing projection';
        END IF;
    END LOOP;

    FOR x IN
        SELECT a.id,
               a.normal_side,
               a.spendable,
               a.allows_negative,
               sum(CASE WHEN l.side = a.normal_side THEN l.amount_minor ELSE -l.amount_minor END)::numeric AS delta
          FROM journal_lines l
          JOIN accounts a ON a.id = l.account_id
         WHERE l.journal_id = p_journal
         GROUP BY a.id, a.normal_side, a.spendable, a.allows_negative
         ORDER BY a.id
    LOOP
        IF x.delta > 9223372036854775807 OR x.delta < -9223372036854775808 THEN
            RAISE EXCEPTION 'overflow';
        END IF;

        UPDATE account_balances
           SET posted_minor = posted_minor + x.delta::bigint,
               version = version + 1,
               updated_at = clock_timestamp()
         WHERE account_id = x.id
         RETURNING posted_minor INTO new_amount;

        IF NOT FOUND THEN
            RAISE EXCEPTION 'missing projection';
        END IF;

        IF (x.spendable AND new_amount < (SELECT reserved_minor FROM account_balances WHERE account_id = x.id))
           OR (NOT x.allows_negative AND new_amount < 0)
        THEN
            RAISE EXCEPTION 'negative balance';
        END IF;
    END LOOP;

    UPDATE journals
       SET status = 'POSTED',
           posted_at = clock_timestamp()
     WHERE id = p_journal;
END;
$$;
SQL);

        DB::statement('REVOKE ALL ON FUNCTION post_journal(uuid) FROM PUBLIC');
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS post_journal(uuid)');
    }
};
