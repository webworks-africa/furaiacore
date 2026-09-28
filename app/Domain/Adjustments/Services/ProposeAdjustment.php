<?php

declare(strict_types=1);

namespace Domain\Adjustments\Services;

use Domain\Adjustments\Models\AdjustmentTemplate;
use Domain\Staff\Models\MakerCheckerCase;
use Domain\Staff\Services\MakerCheckerService;
use Domain\Staff\ValueObjects\StaffPrincipal;

final class ProposeAdjustment
{
    public function __construct(
        private readonly MakerCheckerService $makerChecker,
    ) {}

    public function propose(
        StaffPrincipal $principal,
        string $tenantId,
        string $templateId,
        string $legalEntityId,
        string $currency,
        int $amountMinor,
        string $reasonCode,
        string $reasonText,
        string $evidenceUri,
        string $caseReference,
        int $ttlHours = 24,
    ): MakerCheckerCase {
        /** @var AdjustmentTemplate|null $template */
        $template = AdjustmentTemplate::query()->find($templateId);

        if ($template === null) {
            throw new \RuntimeException('Template not found.');
        }

        if (! $template->isActive(now())) {
            throw new \RuntimeException('Template is not active.');
        }

        if ($template->legal_entity_id !== $legalEntityId || $template->currency !== $currency) {
            throw new \RuntimeException('Template does not apply to this legal entity or currency.');
        }

        $permitted = $template->reasonCodes()->where('reason_code', $reasonCode)->exists();

        if (! $permitted) {
            throw new \RuntimeException("Reason code {$reasonCode} is not permitted by this template.");
        }

        if ($template->requires_evidence && trim($evidenceUri) === '') {
            throw new \RuntimeException('Evidence URI is required by this template.');
        }

        if (trim($reasonText) === '') {
            throw new \RuntimeException('Reason text is required.');
        }

        if ($amountMinor <= 0) {
            throw new \RuntimeException('Amount must be positive.');
        }

        $payload = [
            'template_id' => $template->id,
            'legal_entity_id' => $legalEntityId,
            'currency' => $currency,
            'amount_minor' => $amountMinor,
            'reason_code' => $reasonCode,
            'reason_text' => $reasonText,
            'evidence_uri' => $evidenceUri,
            'case_reference' => $caseReference,
        ];

        return $this->makerChecker->propose(
            principal: $principal,
            kind: 'MANUAL_ADJUSTMENT',
            resourceKind: 'adjustment_template',
            resourceId: $template->id,
            tenantId: $tenantId,
            legalEntityId: $legalEntityId,
            payload: $payload,
            ttlHours: $ttlHours,
        );
    }
}
