<?php

declare(strict_types=1);

namespace Domain\Identity\Services;

use Domain\Identity\Enums\CustomerState;
use Domain\Identity\Enums\KycTransitionReasonCode;
use Domain\Identity\Models\Customer;
use Domain\Staff\Contracts\StaffAuthorizationService;
use Domain\Staff\DTO\ResourceRef;
use Domain\Staff\DTO\SeparationContext;
use Domain\Staff\Enums\StaffAction;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;
use Illuminate\Support\Facades\DB;

/**
 * Proposes a governed KYC transition as a maker-checker case.
 *
 * Divergence from the reference ProposeExceptionResolution: this
 * service authorizes at propose time in addition to the authorization
 * the maker-checker service performs at approve time. That is
 * deliberate. MakerCheckerService::propose does not authorize, and the
 * reference propose does not either. Without a propose-time check, a
 * staff principal could create a case against a customer outside their
 * grant scope. Do not "fix" this back to match the reference; the
 * stricter propose is the contract for KYC.
 *
 * Two columns are easy to confuse:
 *
 *   customers.kyc_version        text label, e.g. 'v0', 'none',
 *                                'sandbox'. Human-readable. Written by
 *                                the synthetic verify path and, later,
 *                                by the real KYC provider integration.
 *                                NOT a lock. Do not read or write it
 *                                here.
 *
 *   customers.kyc_lock_version   integer, monotonic. Incremented by
 *                                every committed governed KYC
 *                                transition. This is the optimistic
 *                                lock the payload freezes.
 */
final class ProposeKycTransition
{
    /**
     * Guard table, keyed on (reason_code, from_state) -> to_state.
     *
     * Keyed on the reason code rather than (from_state, to_state)
     * because SANCTIONS_HIT and OPERATOR_SUSPENSION have identical
     * source sets today. They may diverge later. Keying on the reason
     * code keeps propose and execute consistent through that
     * divergence.
     *
     * CUSTOMER_WITHDRAWN maps to EXPIRED because there is no WITHDRAWN
     * state in CustomerState. It is intentionally not allowed from
     * VERIFIED. Withdrawal after verification is a different workflow
     * that will need its own reason code and probably its own exit
     * state. Do not extend it here.
     *
     * NOT_STARTED has no governed entry into the evidence pipeline in
     * this batch. Reason codes that start the KYC flow are deferred to
     * a future ADR. The only governed transitions from NOT_STARTED here
     * are SANCTIONS_HIT, OPERATOR_SUSPENSION, and CUSTOMER_WITHDRAWN.
     *
     * @var array<string, array<string, CustomerState>>
     */
    private const GUARD = [
        KycTransitionReasonCode::EVIDENCE_ACCEPTED->value => [
            CustomerState::EVIDENCE_PENDING->value => CustomerState::VERIFIED,
            CustomerState::PROVIDER_PENDING->value => CustomerState::VERIFIED,
            CustomerState::REVIEW->value => CustomerState::VERIFIED,
        ],
        KycTransitionReasonCode::EVIDENCE_REJECTED->value => [
            CustomerState::EVIDENCE_PENDING->value => CustomerState::REJECTED,
            CustomerState::PROVIDER_PENDING->value => CustomerState::REJECTED,
            CustomerState::REVIEW->value => CustomerState::REJECTED,
        ],
        KycTransitionReasonCode::MANUAL_REVIEW_REQUIRED->value => [
            CustomerState::EVIDENCE_PENDING->value => CustomerState::REVIEW,
            CustomerState::PROVIDER_PENDING->value => CustomerState::REVIEW,
        ],
        KycTransitionReasonCode::SANCTIONS_HIT->value => [
            CustomerState::NOT_STARTED->value => CustomerState::SUSPENDED,
            CustomerState::EVIDENCE_PENDING->value => CustomerState::SUSPENDED,
            CustomerState::PROVIDER_PENDING->value => CustomerState::SUSPENDED,
            CustomerState::REVIEW->value => CustomerState::SUSPENDED,
            CustomerState::VERIFIED->value => CustomerState::SUSPENDED,
        ],
        KycTransitionReasonCode::CUSTOMER_WITHDRAWN->value => [
            CustomerState::NOT_STARTED->value => CustomerState::EXPIRED,
            CustomerState::EVIDENCE_PENDING->value => CustomerState::EXPIRED,
            CustomerState::PROVIDER_PENDING->value => CustomerState::EXPIRED,
            CustomerState::REVIEW->value => CustomerState::EXPIRED,
        ],
        KycTransitionReasonCode::OPERATOR_SUSPENSION->value => [
            CustomerState::NOT_STARTED->value => CustomerState::SUSPENDED,
            CustomerState::EVIDENCE_PENDING->value => CustomerState::SUSPENDED,
            CustomerState::PROVIDER_PENDING->value => CustomerState::SUSPENDED,
            CustomerState::REVIEW->value => CustomerState::SUSPENDED,
            CustomerState::VERIFIED->value => CustomerState::SUSPENDED,
        ],
    ];

    public function __construct(
        private readonly MakerCheckerService $makerChecker,
        private readonly StaffAuthorizationService $authorization,
    ) {}

    /**
     * Resolve the guard table for a (reason_code, from_state) pair.
     * Public and static so ApplyKycTransition reuses exactly this
     * table and the propose and execute checks cannot diverge.
     */
    public static function targetStateFor(
        KycTransitionReasonCode $reasonCode,
        CustomerState $fromState,
    ): ?CustomerState {
        return self::GUARD[$reasonCode->value][$fromState->value] ?? null;
    }

    public function propose(
        StaffPrincipal $principal,
        string $customerId,
        KycTransitionReasonCode $reasonCode,
        string $evidenceUri,
        string $evidenceSha256,
        string $reasonText,
        int $ttlHours = 24,
    ): MakerCheckerCase {
        if ($reasonText === '') {
            throw new \RuntimeException('reason_text is required.');
        }

        if (! preg_match('/^[0-9a-f]{64}$/', $evidenceSha256)) {
            throw new \RuntimeException('evidence_sha256 must be 64 lowercase hex characters.');
        }

        return DB::transaction(function () use (
            $principal,
            $customerId,
            $reasonCode,
            $evidenceUri,
            $evidenceSha256,
            $reasonText,
            $ttlHours,
        ): MakerCheckerCase {
            /** @var Customer|null $customer */
            $customer = Customer::query()
                ->where('id', $customerId)
                ->lockForUpdate()
                ->first();

            if ($customer === null) {
                throw new \RuntimeException('KYC_CUSTOMER_NOT_FOUND');
            }

            $targetState = self::targetStateFor($reasonCode, $customer->state);

            if ($targetState === null) {
                throw new \RuntimeException(
                    'KYC_GUARD_REJECTED:'.$reasonCode->value.':'.$customer->state->value,
                );
            }

            $resource = new ResourceRef(
                resourceKind: 'kyc_transition',
                resourceId: $customer->id,
                tenantId: $customer->tenant_id,
                legalEntityId: $customer->legal_entity_id,
            );

            $decision = $this->authorization->authorize(
                principal: $principal,
                resource: $resource,
                action: StaffAction::PROPOSE,
                separation: new SeparationContext(proposerId: null, priorActorIds: []),
            );

            if (! $decision->allowed) {
                throw new \RuntimeException('Authorization denied: '.$decision->reason);
            }

            $payload = [
                'customer_id' => $customer->id,
                'expected_customer_state' => $customer->state->value,
                'expected_kyc_version' => (int) $customer->kyc_lock_version,
                'target_state' => $targetState->value,
                'evidence_uri' => $evidenceUri,
                'evidence_sha256' => $evidenceSha256,
                'reason_code' => $reasonCode->value,
                'reason_text' => $reasonText,
            ];

            return $this->makerChecker->propose(
                principal: $principal,
                kind: 'KYC_TRANSITION',
                resourceKind: 'kyc_transition',
                resourceId: $customer->id,
                tenantId: $customer->tenant_id,
                legalEntityId: $customer->legal_entity_id,
                payload: $payload,
                ttlHours: $ttlHours,
            );
        });
    }
}
