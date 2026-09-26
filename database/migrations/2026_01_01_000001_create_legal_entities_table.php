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
        Schema::create('legal_entities', function (Blueprint $table) {
            $table->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
            $table->text('name');
            $table->char('country', 2);
            $table->text('status')->default('ACTIVE');
            $table->timestampTz('effective_from');
            $table->timestampTz('effective_to')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['name', 'country', 'effective_from']);
        });

        DB::statement("ALTER TABLE legal_entities ADD CONSTRAINT legal_entities_status_check CHECK (status IN ('ACTIVE','INACTIVE'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('legal_entities');
    }
};
