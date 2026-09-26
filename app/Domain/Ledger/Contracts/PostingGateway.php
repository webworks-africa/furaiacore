<?php

declare(strict_types=1);

namespace Domain\Ledger\Contracts;

use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\Models\Journal;

interface PostingGateway
{
    /**
     * Persist the draft and post it atomically via core.post_journal.
     *
     * Returns the posted Journal with lines eager-loaded.
     *
     * @throws \Domain\Ledger\Exceptions\JournalPostException
     */
    public function post(JournalDraft $draft): Journal;

    /**
     * Reverse a posted journal by writing an opposite-lines journal
     * linked via original_journal_id. Fails if the original already has
     * a reversal.
     *
     * @throws \Domain\Ledger\Exceptions\JournalPostException
     */
    public function reverse(
        Journal $original,
        string $postingKind,
        string $reasonCode,
        \DateTimeImmutable $occurredAt,
    ): Journal;
}