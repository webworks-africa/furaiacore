<?php

declare(strict_types=1);

namespace Database\Seeders;

use Domain\Adjustments\Models\AdjustmentTemplate;
use Domain\Adjustments\Models\AdjustmentTemplateReasonCode;
use Domain\Identity\Models\LegalEntity;
use Illuminate\Database\Seeder;

class AdjustmentTemplateSeeder extends Seeder
{
    public function run(): void
    {
        $le = LegalEntity::query()->first();

        if ($le === null) {
            return;
        }

        $templates = [
            [
                'code' => 'OP_CORR_CASH_TO_SUSPENSE',
                'label' => 'Operator correction: cash to suspense',
                'adjustment_type' => 'OPERATOR_CORRECTION',
                'debit_account_code' => '1000',
                'credit_account_code' => '2200',
                'reason_codes' => ['OPERATOR_CORRECTION'],
            ],
            [
                'code' => 'OP_CORR_SUSPENSE_TO_CUSTOMER',
                'label' => 'Operator correction: suspense to customer',
                'adjustment_type' => 'OPERATOR_CORRECTION',
                'debit_account_code' => '2200',
                'credit_account_code' => '2000',
                'reason_codes' => ['OPERATOR_CORRECTION'],
            ],
            [
                'code' => 'PROVIDER_FIX_SAFEGUARDING_TO_RECEIVABLE',
                'label' => 'Provider settlement fix: safeguarding to rail receivable',
                'adjustment_type' => 'PROVIDER_SETTLEMENT_FIX',
                'debit_account_code' => '1000',
                'credit_account_code' => '1100',
                'reason_codes' => ['PROVIDER_SETTLEMENT_FIX'],
            ],
            [
                'code' => 'CUSTOMER_REMEDIATION_SUSPENSE_TO_CUSTOMER',
                'label' => 'Customer remediation: suspense to customer',
                'adjustment_type' => 'CUSTOMER_REMEDIATION',
                'debit_account_code' => '2200',
                'credit_account_code' => '2000',
                'reason_codes' => ['CUSTOMER_REMEDIATION'],
            ],
        ];

        foreach ($templates as $def) {
            $template = AdjustmentTemplate::updateOrCreate(
                [
                    'code' => $def['code'],
                    'legal_entity_id' => $le->id,
                    'currency' => 'KES',
                ],
                [
                    'label' => $def['label'],
                    'adjustment_type' => $def['adjustment_type'],
                    'debit_account_code' => $def['debit_account_code'],
                    'credit_account_code' => $def['credit_account_code'],
                    'requires_evidence' => true,
                    'status' => 'ACTIVE',
                    'effective_from' => now()->subDay(),
                    'effective_to' => null,
                ],
            );

            foreach ($def['reason_codes'] as $reason) {
                AdjustmentTemplateReasonCode::updateOrCreate(
                    ['template_id' => $template->id, 'reason_code' => $reason],
                    [],
                );
            }
        }
    }
}
