<?php

declare(strict_types=1);

namespace Domain\Adjustments\Services;

use Domain\Accounts\Enums\AccountState;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Adjustments\Exceptions\AdjustmentConflict;
use Domain\Adjustments\Models\AdjustmentTemplate;
use Domain\Governance\Contracts\MoneyWritesGate;
use Domain\Governance\Exceptions\MoneyWritesDisabledException;
use Domain\Governance\Exceptions\MoneyWritesGateUnavailableException;
use Domain\Ledger\Contracts\PostingGateway;
use Domain\Ledger\DTO\JournalDraft;
use Domain\Ledger\DTO\JournalDraftLine;
use Domain\Ledger\Exceptions\JournalPostException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class ExecuteAdjustment
{
    public function __construct(
        private readonly PostingGateway $posting,
        private readonly MoneyWritesGate $gate,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function apply(array $payload, string $caseId, string $actorId): array
    {
        // Gate check runs first. A fresh-false or unavailable gate must
        // not leave a terminal FAILED execution or consume the
        // execution idempotency key. MoneyWrites* exceptions propagate
        // out of the effect and are caught by the caller (the
        // ExecuteAdjustmentCase wrapper) which records a retryable
        // blocked attempt instead of a terminal failure.
        $this->assertMoneyWritesAllowed();

        $templateId = (string) ($payload['template_id'] ?? '');
        $legalEntityId = (string) ($payload['legal_entity_id'] ?? '');
        $currency = (string) ($payload['currency'] ?? '');
        $amountMinor = (int) ($payload['amount_minor'] ?? 0);
        $reasonCode = (string) ($payload['reason_code'] ?? '');
        $reasonText = (string) ($payload['reason_text'] ?? '');
        $evidenceUri = (string) ($payload['evidence_uri'] ?? '');
        $caseReference = (string) ($payload['case_reference'] ?? '');

        /** @var AdjustmentTemplate|null $template */
        $template = AdjustmentTemplate::query()->find($templateId);

        if ($template === null) {
            throw AdjustmentConflict::templateNotFound();
        }

        if (! $template->isActive(now())) {
            throw AdjustmentConflict::templateNotActive();
        }

        if ($template->legal_entity_id !== $legalEntityId || $template->currency !== $currency) {
            throw AdjustmentConflict::templateOutOfScope();
        }

        $permitted = $template->reasonCodes()->where('reason_code', $reasonCode)->exists();
        if (! $permitted) {
            throw AdjustmentConflict::reasonCodeNotPermitted($reasonCode);
        }

        if ($template->requires_evidence && trim($evidenceUri) === '') {
            throw AdjustmentConflict::evidenceRequired();
        }

        $debitAccount = Account::query()
            ->where('legal_entity_id', $legalEntityId)
            ->where('currency', $currency)
            ->where('code', $template->debit_account_code)
            ->where('state', AccountState::OPEN->value)
            ->first();

        if ($debitAccount === null) {
            throw AdjustmentConflict::accountCodeNotFound($template->debit_account_code);
        }

        $creditAccount = Account::query()
            ->where('legal_entity_id', $legalEntityId)
            ->where('currency', $currency)
            ->where('code', $template->credit_account_code)
            ->where('state', AccountState::OPEN->value)
            ->first();

        if ($creditAccount === null) {
            throw AdjustmentConflict::accountCodeNotFound($template->credit_account_code);
        }

        $draft = new JournalDraft(
            eventId: Uuid::v7()->toRfc4122(),
            legalEntityId: $legalEntityId,
            currency: $currency,
            postingKind: 'PT-15',
            reasonCode: $reasonCode,
            occurredAt: new \DateTimeImmutable('now'),
            lines: [
                new JournalDraftLine($debitAccount->id, Side::DEBIT, $amountMinor, 1),
                new JournalDraftLine($creditAccount->id, Side::CREDIT, $amountMinor, 2),
            ],
        );

        try {
            $journal = $this->posting->post($draft);
        } catch (JournalPostException $e) {
            throw AdjustmentConflict::postFailed($e->getMessage());
        }

        DB::table('journals')
            ->where('id', $journal->id)
            ->update([
                'reference_kind' => 'maker_checker_case',
                'reference_id' => $caseId,
            ]);

        return [
            'journal_id' => $journal->id,
            'template_code' => $template->code,
            'debit_account_id' => $debitAccount->id,
            'credit_account_id' => $creditAccount->id,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'reason_code' => $reasonCode,
            'reason_text' => $reasonText,
            'evidence_uri' => $evidenceUri,
            'case_reference' => $caseReference,
            'posted_at' => now()->toIso8601String(),
            'executed_by' => $actorId,
        ];
    }

    private function assertMoneyWritesAllowed(): void
    {
        $decision = $this->gate->check();

        if ($decision->allowed) {
            return;
        }

        if ($decision->code === 'MONEY_WRITES_DISABLED') {
            throw new MoneyWritesDisabledException;
        }

        throw new MoneyWritesGateUnavailableException;
    }
}
