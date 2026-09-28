<?php

declare(strict_types=1);

namespace Domain\Identity\Services;

use Domain\Audit\Contracts\AuditSink;
use Domain\Identity\Enums\KycTransitionReasonCode;
use Domain\Identity\Models\Customer;
use Illuminate\Support\Facades\DB;

/**
 * The effect for a KYC_TRANSITION maker-checker case. Runs inside the
 * MakerCheckerExecutor's transaction. On any frozen-field mismatch it
 * throws; the executor catches, records a FAILED maker_checker_execution
 * with the message as failure_reason, and returns. The caller does not
 * see an exception for these.
 *
 * Two columns are easy to confuse:
 *
 *   customers.kyc_version        text label, e.g. 'v0', 'none',
 *                                'sandbox'. NOT a lock. Not read or
 *                                written here.
 *
 *   customers.kyc_lock_version   integer, monotonic optimistic-lock
 *                                counter. Read and incremented here.
 */
final class ApplyKycTransition
{
    public function __construct(
        private readonly AuditSink $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function apply(array $payload, string $executingStaffId): array
    {
        $customerId = (string) ($payload['customer_id'] ?? '');

        if ($customerId === '') {
            throw new \RuntimeException('KYC_CUSTOMER_NOT_FOUND');
        }

        return DB::transaction(function () use ($customerId, $payload, $executingStaffId): array {
            /** @var Customer|null $customer */
            $customer = Customer::query()
                ->where('id', $customerId)
                ->lockForUpdate()
                ->first();

            if ($customer === null) {
                throw new \RuntimeException('KYC_CUSTOMER_NOT_FOUND');
            }

            $expectedState = (string) ($payload['expected_customer_state'] ?? '');
            $currentState = $customer->state->value;

            if ($currentState !== $expectedState) {
                throw new \RuntimeException(
                    'KYC_STATE_CHANGED:expected='.$expectedState.':actual='.$currentState,
                );
            }

            $expectedLockVersion = (int) ($payload['expected_kyc_version'] ?? -1);
            $currentLockVersion = (int) $customer->kyc_lock_version;

            if ($currentLockVersion !== $expectedLockVersion) {
                throw new \RuntimeException(
                    'KYC_LOCK_VERSION_CHANGED:expected='.$expectedLockVersion.':actual='.$currentLockVersion,
                );
            }

            $reasonCodeRaw = (string) ($payload['reason_code'] ?? '');
            $reasonCode = KycTransitionReasonCode::tryFrom($reasonCodeRaw);

            if ($reasonCode === null) {
                throw new \RuntimeException(
                    'KYC_GUARD_REJECTED:'.$reasonCodeRaw.':'.$currentState,
                );
            }

            $targetState = ProposeKycTransition::targetStateFor($reasonCode, $customer->state);

            if ($targetState === null) {
                throw new \RuntimeException(
                    'KYC_GUARD_REJECTED:'.$reasonCode->value.':'.$currentState,
                );
            }

            $targetStateValue = (string) ($payload['target_state'] ?? '');

            if ($targetState->value !== $targetStateValue) {
                throw new \RuntimeException(
                    'KYC_GUARD_REJECTED:'.$reasonCode->value.':'.$currentState,
                );
            }

            $frozenEvidence = (string) ($payload['evidence_sha256'] ?? '');
            $currentEvidence = $customer->kyc_evidence_sha256;

            if ($currentEvidence !== null && $currentEvidence !== $frozenEvidence) {
                throw new \RuntimeException('KYC_EVIDENCE_CHANGED');
            }

            $previousState = $currentState;
            $previousLockVersion = $currentLockVersion;
            $newLockVersion = $currentLockVersion + 1;

            $affected = DB::table('customers')
                ->where('id', $customer->id)
                ->where('state', $previousState)
                ->where('kyc_lock_version', $previousLockVersion)
                ->update([
                    'state' => $targetState->value,
                    'kyc_lock_version' => DB::raw('kyc_lock_version + 1'),
                    'kyc_evidence_sha256' => $frozenEvidence,
                ]);

            if ($affected !== 1) {
                $actual = (int) Customer::query()
                    ->where('id', $customer->id)
                    ->value('kyc_lock_version');

                throw new \RuntimeException(
                    'KYC_LOCK_VERSION_CHANGED:expected='.$previousLockVersion.':actual='.$actual,
                );
            }

            $this->audit->append(
                eventType: 'kyc_transition.committed',
                actorKind: 'STAFF',
                actorId: $executingStaffId,
                resourceKind: 'customer',
                resourceId: $customer->id,
                requestId: null,
                outcome: $targetState->value,
                redactedMetadata: [
                    'reason_code' => $reasonCode->value,
                    'reason_text' => (string) ($payload['reason_text'] ?? ''),
                    'evidence_uri' => (string) ($payload['evidence_uri'] ?? ''),
                    'evidence_sha256' => $frozenEvidence,
                    'previous_state' => $previousState,
                    'previous_kyc_lock_version' => $previousLockVersion,
                    'new_kyc_lock_version' => $newLockVersion,
                    'maker_checker_case_id' => null,
                ],
            );

            return [
                'customer_id' => $customer->id,
                'previous_state' => $previousState,
                'new_state' => $targetState->value,
                'previous_kyc_lock_version' => $previousLockVersion,
                'new_kyc_lock_version' => $newLockVersion,
                'committed_at' => now()->toIso8601String(),
            ];
        });
    }
}
