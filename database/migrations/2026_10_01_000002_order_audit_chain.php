<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PostgreSQL migrations are transactional. Validate under an exclusive
        // table lock before assigning positions; never repair or rewrite hashes.
        DB::statement('LOCK TABLE audit_events IN ACCESS EXCLUSIVE MODE');
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE total bigint; reached bigint;
            BEGIN
                SELECT count(*) INTO total FROM audit_events;
                IF total > 0 THEN
                    IF (SELECT count(*) FROM audit_events WHERE previous_hash IS NULL) <> 1
                       OR EXISTS (SELECT 1 FROM audit_events GROUP BY hash HAVING count(*) > 1)
                       OR EXISTS (SELECT 1 FROM audit_events WHERE previous_hash IS NOT NULL
                                  GROUP BY previous_hash HAVING count(*) > 1) THEN
                        RAISE EXCEPTION 'AUDIT_CHAIN_INVALID: duplicate hash, genesis or successor';
                    END IF;
                    WITH RECURSIVE chain AS (
                        SELECT id, hash FROM audit_events WHERE previous_hash IS NULL
                        UNION ALL
                        SELECT e.id, e.hash FROM audit_events e JOIN chain c ON e.previous_hash = c.hash
                    ) SELECT count(*) INTO reached FROM chain;
                    IF reached <> total THEN
                        RAISE EXCEPTION 'AUDIT_CHAIN_INVALID: disconnected or cyclic history';
                    END IF;
                END IF;
            END $$;
            SQL);
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->bigInteger('chain_position')->nullable();
        });
        DB::statement(<<<'SQL'
            WITH RECURSIVE chain AS (
                SELECT id, hash, 1::bigint AS position FROM audit_events WHERE previous_hash IS NULL
                UNION ALL
                SELECT e.id, e.hash, c.position + 1 FROM audit_events e JOIN chain c ON e.previous_hash = c.hash
            ) UPDATE audit_events e SET chain_position = c.position FROM chain c WHERE e.id = c.id
            SQL);
        DB::statement('ALTER TABLE audit_events ALTER COLUMN chain_position SET NOT NULL');
        DB::statement('ALTER TABLE audit_events ADD CONSTRAINT audit_chain_position_positive CHECK (chain_position > 0)');
        DB::statement('CREATE UNIQUE INDEX audit_chain_position_unique ON audit_events (chain_position)');
        DB::statement('CREATE UNIQUE INDEX audit_hash_unique ON audit_events (hash)');
        DB::statement('CREATE UNIQUE INDEX audit_successor_unique ON audit_events (previous_hash) WHERE previous_hash IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX audit_genesis_unique ON audit_events ((1)) WHERE previous_hash IS NULL');
        DB::statement('ALTER TABLE audit_events ADD CONSTRAINT audit_previous_hash_fk FOREIGN KEY (previous_hash) REFERENCES audit_events (hash)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE audit_events DROP CONSTRAINT audit_previous_hash_fk');
        DB::statement('DROP INDEX audit_genesis_unique');
        DB::statement('DROP INDEX audit_successor_unique');
        DB::statement('DROP INDEX audit_hash_unique');
        DB::statement('DROP INDEX audit_chain_position_unique');
        DB::statement('ALTER TABLE audit_events DROP CONSTRAINT audit_chain_position_positive');
        Schema::table('audit_events', function (Blueprint $table): void {
            $table->dropColumn('chain_position');
        });
    }
};
