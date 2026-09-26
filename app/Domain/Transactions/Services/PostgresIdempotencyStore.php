<?php

declare(strict_types=1);

namespace Domain\Transactions\Services;

use Domain\Transactions\Contracts\IdempotencyStore;
use Domain\Transactions\Enums\IdempotencyStatus;
use Domain\Transactions\Models\IdempotencyClaim;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostgresIdempotencyStore implements IdempotencyStore
{
    public function claim(string $scope, string $key, string $fingerprint): IdempotencyClaim
    {
        // Attempt an insert. ON CONFLICT DO NOTHING means a concurrent holder
        // keeps its row; we then SELECT ... FOR UPDATE to wait on it.
        DB::table('idempotency')->insertOrIgnore([
            'id' => Uuid::v7()->toRfc4122(),
            'scope' => $scope,
            'key' => $key,
            'fingerprint' => $fingerprint,
            'status' => IdempotencyStatus::PROCESSING->value,
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => now()->addDays(30),
        ]);

        /** @var IdempotencyClaim $claim */
        $claim = IdempotencyClaim::query()
            ->where('scope', $scope)
            ->where('key', $key)
            ->lockForUpdate()
            ->firstOrFail();

        return $claim;
    }

    public function finalize(
        IdempotencyClaim $claim,
        int $httpStatus,
        array $responseBody,
        ?string $operationId,
    ): void {
        $claim->status = IdempotencyStatus::FINAL;
        $claim->http_status = $httpStatus;
        $claim->response_body = $responseBody;
        $claim->operation_id = $operationId;
        $claim->save();
    }

    public function markInProgress(IdempotencyClaim $claim): void
    {
        if ($claim->status === IdempotencyStatus::FINAL) {
            return;
        }
    }
}
