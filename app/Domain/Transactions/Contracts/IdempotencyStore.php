<?php

declare(strict_types=1);

namespace Domain\Transactions\Contracts;

use Domain\Transactions\Models\IdempotencyClaim;

interface IdempotencyStore
{
    /**
     * Claim an idempotency key. Returns the row already present if the same
     * key exists (must be locked). Caller decides whether to proceed or
     * replay. Fingerprint comparison is done by the caller.
     */
    public function claim(string $scope, string $key, string $fingerprint): IdempotencyClaim;

    /**
     * Finalize a claim with the response that will be replayed verbatim.
     *
     * @param  array<string, mixed>  $responseBody
     */
    public function finalize(
        IdempotencyClaim $claim,
        int $httpStatus,
        array $responseBody,
        ?string $operationId,
    ): void;

    /**
     * Mark a claim as PROCESSING with the response that will be retried.
     * Used when the caller cannot wait for the lock within its deadline.
     */
    public function markInProgress(IdempotencyClaim $claim): void;
}
