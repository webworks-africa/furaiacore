<?php

declare(strict_types=1);

namespace Domain\Identity\Enums;

/**
 * Reason codes for governed KYC transitions.
 *
 * There is deliberately no OTHER case. Every governed transition must
 * name a specific reason. If a future workflow needs a reason that is
 * not here, it is a new reason code and a new ADR, not a catch-all.
 */
enum KycTransitionReasonCode: string
{
    case EVIDENCE_ACCEPTED = 'EVIDENCE_ACCEPTED';
    case EVIDENCE_REJECTED = 'EVIDENCE_REJECTED';
    case MANUAL_REVIEW_REQUIRED = 'MANUAL_REVIEW_REQUIRED';
    case SANCTIONS_HIT = 'SANCTIONS_HIT';
    case CUSTOMER_WITHDRAWN = 'CUSTOMER_WITHDRAWN';
    case OPERATOR_SUSPENSION = 'OPERATOR_SUSPENSION';
}
