<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the two columns that back governed KYC transitions.
 *
 *   kyc_lock_version       integer, NOT NULL, DEFAULT 0. Monotonic
 *                          optimistic-lock counter. Incremented by every
 *                          committed governed KYC transition, inside the
 *                          same transaction that mutates state. Never
 *                          incremented by the synthetic verify path.
 *
 *   kyc_evidence_sha256    text, NULL. The last evidence hash that a
 *                          governed KYC transition committed for this
 *                          customer. NULL means no governed KYC
 *                          transition has run. Used by
 *                          ApplyKycTransition to detect evidence drift
 *                          between propose and execute. It is not a
 *                          content-addressable guarantee; until the
 *                          real KYC provider lands, it is a freeze
 *                          token for the maker-checker payload.
 *
 * Neither column touches customers.kyc_version, which remains a text
 * label written by the synthetic verify path and, later, by the real
 * provider integration. See ProposeKycTransition for the distinction.
 *
 * No index is added. Neither column is queried by range or equality at
 * scale in this batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->integer('kyc_lock_version')->default(0)->nullable(false);
            $table->text('kyc_evidence_sha256')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['kyc_lock_version', 'kyc_evidence_sha256']);
        });
    }
};
