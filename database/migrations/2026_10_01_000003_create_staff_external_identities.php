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
        Schema::create('staff_external_identities', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('staff_user_id');
            $table->text('issuer');
            $table->uuid('subject');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('staff_user_id')->references('id')->on('staff_users')->restrictOnDelete();
            $table->unique(['issuer', 'subject']);
        });
        DB::unprepared(<<<'SQL'
            REVOKE ALL ON public.staff_external_identities FROM PUBLIC;
            CREATE UNIQUE INDEX staff_external_active_binding_unique
                ON public.staff_external_identities (issuer, staff_user_id) WHERE revoked_at IS NULL;
            ALTER TABLE public.staff_external_identities ADD CONSTRAINT staff_external_identity_issuer_check
                CHECK (issuer ~ '^https://cognito-idp\.af-south-1\.amazonaws\.com/af-south-1_[A-Za-z0-9]+$');
            CREATE OR REPLACE FUNCTION public.reject_staff_identity_rebinding() RETURNS trigger
            LANGUAGE plpgsql SET search_path = pg_catalog, public AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'STAFF_IDENTITY_IMMUTABLE' USING ERRCODE = '23514';
                END IF;
                IF OLD.revoked_at IS NOT NULL AND NEW.revoked_at IS DISTINCT FROM OLD.revoked_at THEN
                    RAISE EXCEPTION 'STAFF_IDENTITY_REVOCATION_FINAL' USING ERRCODE = '23514';
                END IF;
                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.issuer IS DISTINCT FROM OLD.issuer
                    OR NEW.subject IS DISTINCT FROM OLD.subject
                    OR NEW.staff_user_id IS DISTINCT FROM OLD.staff_user_id
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'STAFF_IDENTITY_IMMUTABLE' USING ERRCODE = '23514';
                END IF;
                RETURN NEW;
            END;
            $$;
            REVOKE ALL ON FUNCTION public.reject_staff_identity_rebinding() FROM PUBLIC;
            CREATE TRIGGER staff_external_identity_immutable
                BEFORE UPDATE OR DELETE ON public.staff_external_identities
                FOR EACH ROW EXECUTE FUNCTION public.reject_staff_identity_rebinding();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_external_identities');
        DB::statement('DROP FUNCTION public.reject_staff_identity_rebinding()');
    }
};
