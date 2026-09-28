<?php

declare(strict_types=1);

namespace Domain\Staff\Enums;

enum MakerCheckerExecutionState: string
{
    case PENDING = 'PENDING';
    case BLOCKED = 'BLOCKED';
    case SUCCEEDED = 'SUCCEEDED';
    case FAILED = 'FAILED';
    case REJECTED_NOT_APPROVED = 'REJECTED_NOT_APPROVED';

    /**
     * True when the effect did not run and the same execution key may
     * be retried without opening a new case. BLOCKED covers gate
     * denial and gate unavailability; both are transient conditions
     * from the perspective of the approved case.
     */
    public function isRetryable(): bool
    {
        return $this === self::BLOCKED;
    }

    /**
     * True when the state is terminal for this case. A terminal state
     * requires a new case to attempt the action again.
     */
    public function isTerminal(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::FAILED, self::REJECTED_NOT_APPROVED], true);
    }
}
