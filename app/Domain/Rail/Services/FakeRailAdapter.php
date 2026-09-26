<?php

declare(strict_types=1);

namespace Domain\Rail\Services;

use Domain\Rail\Contracts\CallbackVerifier;
use Domain\Rail\Contracts\RailAdapter;
use Domain\Rail\DTO\CapabilityManifest;
use Domain\Rail\DTO\InquiryResult;
use Domain\Rail\DTO\Instruction;
use Domain\Rail\DTO\ProviderEvent;
use Domain\Rail\DTO\RawCallback;
use Domain\Rail\DTO\SubmissionResult;
use Domain\Rail\Enums\RailResultState;
use Domain\Rail\Exceptions\CallbackVerificationException;
use Domain\Rail\Scenarios\RailScenario;
use Domain\Rail\Scenarios\RailScenarioStore;

/**
 * Synthetic rail adapter. Deterministic outcomes are configured per
 * provider reference via RailScenarioStore. Never enabled in production.
 */
final class FakeRailAdapter implements RailAdapter
{
    public function __construct(
        private readonly RailScenarioStore $scenarios,
        private readonly CallbackVerifier $verifier,
    ) {}

    public function providerId(): string
    {
        return 'fake';
    }

    public function capability(): CapabilityManifest
    {
        return new CapabilityManifest(
            providerId: 'fake',
            version: 'v1',
            idempotentSubmit: true,
            idempotencyRetentionHours: 168,
            signedCallbacks: true,
            callbackSignatureAlgorithm: 'hmac-sha256',
            hasInquiry: true,
            maxTimeoutSeconds: 30,
            settlementFinality: 'INSTANT',
            currencies: ['KES'],
            directions: ['IN', 'OUT'],
        );
    }

    public function submit(Instruction $command): SubmissionResult
    {
        $scenario = $this->scenarios->get($command->providerReference)
            ?? RailScenario::acceptedThenSuccess();

        $outcome = $scenario->submitOutcome;

        if ($outcome === RailResultState::UNKNOWN) {
            return new SubmissionResult(
                state: RailResultState::UNKNOWN,
                providerReference: $command->providerReference,
                providerState: 'TIMEOUT',
                reasonCode: 'PROVIDER_TIMEOUT',
                raw: ['scenario' => 'accepted-then-timeout'],
            );
        }

        if ($outcome === RailResultState::DEFINITIVE_REJECT) {
            return new SubmissionResult(
                state: RailResultState::DEFINITIVE_REJECT,
                providerReference: $command->providerReference,
                providerState: 'REJECTED',
                reasonCode: $scenario->reasonCode ?? 'RAIL_REJECT',
                raw: ['scenario' => 'definitive-reject'],
            );
        }

        return new SubmissionResult(
            state: RailResultState::ACCEPTED,
            providerReference: $command->providerReference,
            providerState: 'ACCEPTED',
            reasonCode: null,
            raw: ['scenario' => 'accepted'],
        );
    }

    public function query(string $providerReference): InquiryResult
    {
        $scenario = $this->scenarios->get($providerReference)
            ?? RailScenario::acceptedThenSuccess();

        $state = $scenario->queryOutcome;

        return new InquiryResult(
            state: $state,
            providerReference: $providerReference,
            providerState: $state->value,
            reasonCode: $scenario->reasonCode,
            raw: ['scenario' => $scenario->name],
        );
    }

    public function verifyAndNormalize(RawCallback $callback): ProviderEvent
    {
        $kid = $this->verifier->verify('fake', $callback);

        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($callback->body, true);

        if (! is_array($payload)
            || ! isset($payload['event_id'], $payload['reference'], $payload['event_type'], $payload['occurred_at'])
        ) {
            throw CallbackVerificationException::malformed();
        }

        return new ProviderEvent(
            provider: 'fake',
            providerEventId: (string) $payload['event_id'],
            providerReference: (string) $payload['reference'],
            eventType: (string) $payload['event_type'],
            payload: $payload,
            rawBodySha256: hash('sha256', $callback->body),
            occurredAt: new \DateTimeImmutable((string) $payload['occurred_at']),
        );
    }
}
