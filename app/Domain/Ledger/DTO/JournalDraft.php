<?php

declare(strict_types=1);

namespace Domain\Ledger\DTO;

final readonly class JournalDraft
{
    /**
     * @param  list<JournalDraftLine>  $lines
     */
    public function __construct(
        public string $eventId,
        public string $legalEntityId,
        public string $currency,
        public string $postingKind,
        public string $reasonCode,
        public \DateTimeImmutable $occurredAt,
        public array $lines,
        public ?string $operationId = null,
        public ?string $referenceKind = null,
        public ?string $referenceId = null,
    ) {
        if (count($lines) < 2) {
            throw new \InvalidArgumentException('A journal needs at least two lines.');
        }
    }
}
