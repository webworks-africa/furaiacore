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
        Schema::create('staff_users', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('display_name');
            $table->text('email_ref');
            $table->text('status')->default('ACTIVE');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique('email_ref');
        });

        DB::statement("ALTER TABLE staff_users ADD CONSTRAINT staff_users_status_check CHECK (status IN ('ACTIVE','SUSPENDED','DISABLED'))");

        Schema::create('staff_credentials', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('staff_user_id');
            $table->text('token_hash')->unique();
            $table->text('label');
            $table->timestampTz('issued_at')->useCurrent();
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('staff_user_id');
        });

        Schema::create('staff_roles', function (Blueprint $table) {
            $table->text('code')->primary();
            $table->text('label');
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('staff_role_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('role_code');
            $table->text('resource_kind');
            $table->text('action');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['role_code', 'resource_kind', 'action']);
        });

        Schema::create('staff_grants', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->uuid('staff_user_id');
            $table->text('role_code');
            $table->uuid('tenant_id');
            $table->uuid('legal_entity_id');
            $table->text('resource_kind')->nullable();
            $table->uuid('resource_id')->nullable();
            $table->timestampTz('granted_at')->useCurrent();
            $table->timestampTz('revoked_at')->nullable();

            $table->index(['staff_user_id', 'tenant_id', 'legal_entity_id']);
        });

        DB::statement('ALTER TABLE staff_grants ADD CONSTRAINT staff_grants_scope_check CHECK ((resource_kind IS NULL AND resource_id IS NULL) OR (resource_kind IS NOT NULL AND resource_id IS NOT NULL))');
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_grants');
        Schema::dropIfExists('staff_role_permissions');
        Schema::dropIfExists('staff_roles');
        Schema::dropIfExists('staff_credentials');
        Schema::dropIfExists('staff_users');
    }
};
