<?php

declare(strict_types=1);

namespace Domain\Governance\Contracts;

interface GovernanceNotificationTransport
{
    public function hasConfirmedEmail(string $email): bool;

    /** Returns SNS acceptance evidence, not proof of inbox receipt. */
    public function sendProbe(string $reference): string;
}
