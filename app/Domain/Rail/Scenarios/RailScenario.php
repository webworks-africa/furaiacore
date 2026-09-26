<?php

declare(strict_types=1);

namespace Domain\Rail\Scenarios;

use Domain\Rail\Enums\RailResultState;

final readonly class RailScenario
{
    public function __construct(
        public string $name,
        public RailResultState $submitOutcome,
        public RailResultState $queryOutcome,
        public ?string $reasonCode = null,
        public ?int $queryDelaySeconds = null,
    ) {}

    public static function acceptedThenSuccess(): self
    {
        return new self(
            name: 'accepted-then-success',
            submitOutcome: RailResultState::ACCEPTED,
            queryOutcome: RailResultState::CONFIRMED_SUCCESS,
        );
    }

    public static function acceptedThenTimeout(): self
    {
        return new self(
            name: 'accepted-then-timeout',
            submitOutcome: RailResultState::UNKNOWN,
            queryOutcome: RailResultState::UNKNOWN,
            reasonCode: 'PROVIDER_TIMEOUT',
        );
    }

    public static function definitiveReject(): self
    {
        return new self(
            name: 'definitive-reject',
            submitOutcome: RailResultState::DEFINITIVE_REJECT,
            queryOutcome: RailResultState::DEFINITIVE_REJECT,
            reasonCode: 'INVALID_BENEFICIARY',
        );
    }

    public static function acceptedThenFailure(): self
    {
        return new self(
            name: 'accepted-then-failure',
            submitOutcome: RailResultState::ACCEPTED,
            queryOutcome: RailResultState::CONFIRMED_FAILURE,
            reasonCode: 'BENEFICIARY_REJECTED',
        );
    }

    public static function delayedSuccess(): self
    {
        return new self(
            name: 'delayed-success',
            submitOutcome: RailResultState::ACCEPTED,
            queryOutcome: RailResultState::CONFIRMED_SUCCESS,
            queryDelaySeconds: 300,
        );
    }
}
