<?php

declare(strict_types=1);

namespace Domain\Ledger\Services;

use Domain\Accounts\Enums\Side;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\Exceptions\JournalPostException;
use Domain\Ledger\Models\Journal;
use Domain\Ledger\Models\JournalLine;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostgresPostingGateway implements PostingGateway
{
    public function post(JournalDraft $draft): Journal
    {
        return DB::transaction(function () use ($draft): Journal {
            $journal = Journal::create([
                'id' => Uuid::v7()->toRfc4122(),
                'event_id' => $draft->eventId,
                'operation_id' => $draft->operationId,
                'reference_kind' => $draft->referenceKind,
                'reference_id' => $draft->referenceId,
                'posting_kind' => $draft->postingKind,
                'legal_entity_id' => $draft->legalEntityId,
                'currency' => $draft->currency,
                'status' => 'DRAFT',
                'reason_code' => $draft->reasonCode,
                'occurred_at' => $draft->occurredAt,
                'posted_at' => null,
            ]);

            foreach ($draft->lines as $line) {
                JournalLine::create([
                    'id' => Uuid::v7()->toRfc4122(),
                    'journal_id' => $journal->id,
                    'account_id' => $line->accountId,
                    'side' => $line->side->value,
                    'amount_minor' => $line->amountMinor,
                    'line_no' => $line->lineNo,
                ]);
            }

            try {
                DB::statement('SELECT post_journal(?)', [$journal->id]);
            } catch (\Throwable $e) {
                throw JournalPostException::fromPostgres($e->getMessage());
            }

            $journal->refresh();

            return $journal->load('lines');
        });
    }

    public function reverse(
        Journal $original,
        string $postingKind,
        string $reasonCode,
        \DateTimeImmutable $occurredAt,
    ): Journal {
        return DB::transaction(function () use ($original, $postingKind, $reasonCode, $occurredAt): Journal {
            $original->refresh();

            if ($original->status->value !== 'POSTED') {
                throw new JournalPostException('Cannot reverse a journal that is not POSTED.');
            }

            if (Journal::query()->where('original_journal_id', $original->id)->exists()) {
                throw new JournalPostException('Journal has already been reversed.');
            }

            $original->load('lines');

            $reverseLines = [];
            $lineNo = 1;
            foreach ($original->lines as $line) {
                $reverseLines[] = [
                    'account_id' => $line->account_id,
                    'side' => $line->side === Side::DEBIT ? Side::CREDIT->value : Side::DEBIT->value,
                    'amount_minor' => $line->amount_minor,
                    'line_no' => $lineNo++,
                ];
            }

            $journal = Journal::create([
                'id' => Uuid::v7()->toRfc4122(),
                'event_id' => Uuid::v7()->toRfc4122(),
                'operation_id' => null,
                'posting_kind' => $postingKind,
                'legal_entity_id' => $original->legal_entity_id,
                'currency' => $original->currency,
                'status' => 'DRAFT',
                'original_journal_id' => $original->id,
                'reason_code' => $reasonCode,
                'occurred_at' => $occurredAt,
                'posted_at' => null,
            ]);

            foreach ($reverseLines as $line) {
                JournalLine::create([
                    'id' => Uuid::v7()->toRfc4122(),
                    'journal_id' => $journal->id,
                    'account_id' => $line['account_id'],
                    'side' => $line['side'],
                    'amount_minor' => $line['amount_minor'],
                    'line_no' => $line['line_no'],
                ]);
            }

            try {
                DB::statement('SELECT post_journal(?)', [$journal->id]);
            } catch (\Throwable $e) {
                throw JournalPostException::fromPostgres($e->getMessage());
            }

            $journal->refresh();

            return $journal->load('lines');
        });
    }
}
