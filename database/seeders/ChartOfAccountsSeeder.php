<?php

declare(strict_types=1);

namespace Database\Seeders;

use Domain\Accounts\Enums\AccountClass;
use Domain\Accounts\Enums\AccountOwnerKind;
use Domain\Accounts\Enums\AccountState;
use Domain\Accounts\Enums\Side;
use Domain\Accounts\Models\Account;
use Domain\Accounts\Models\AccountBalance;
use Domain\Identity\Models\LegalEntity;
use Illuminate\Database\Seeder;

class ChartOfAccountsSeeder extends Seeder
{
    public function run(): void
    {
        $le = LegalEntity::query()->firstOrFail();

        $definitions = [
            [
                'code' => '1000',
                'class' => AccountClass::ASSET,
                'normal_side' => Side::DEBIT,
                'owner_kind' => AccountOwnerKind::SETTLEMENT,
                'owner_id' => null,
                'spendable' => false,
                'allows_negative' => true,
            ],
            [
                'code' => '1100',
                'class' => AccountClass::ASSET,
                'normal_side' => Side::DEBIT,
                'owner_kind' => AccountOwnerKind::OPERATIONAL,
                'owner_id' => null,
                'spendable' => false,
                'allows_negative' => false,
            ],
            [
                'code' => '2000',
                'class' => AccountClass::LIABILITY,
                'normal_side' => Side::CREDIT,
                'owner_kind' => AccountOwnerKind::OPERATIONAL,
                'owner_id' => null,
                'spendable' => false,
                'allows_negative' => false,
            ],
            [
                'code' => '2100',
                'class' => AccountClass::LIABILITY,
                'normal_side' => Side::CREDIT,
                'owner_kind' => AccountOwnerKind::OPERATIONAL,
                'owner_id' => null,
                'spendable' => false,
                'allows_negative' => false,
            ],
            [
                'code' => '2200',
                'class' => AccountClass::LIABILITY,
                'normal_side' => Side::CREDIT,
                'owner_kind' => AccountOwnerKind::SUSPENSE,
                'owner_id' => null,
                'spendable' => false,
                'allows_negative' => false,
            ],
            [
                'code' => '4000',
                'class' => AccountClass::REVENUE,
                'normal_side' => Side::CREDIT,
                'owner_kind' => AccountOwnerKind::OPERATIONAL,
                'owner_id' => null,
                'spendable' => false,
                'allows_negative' => true,
            ],
            [
                'code' => '5000',
                'class' => AccountClass::EXPENSE,
                'normal_side' => Side::DEBIT,
                'owner_kind' => AccountOwnerKind::OPERATIONAL,
                'owner_id' => null,
                'spendable' => false,
                'allows_negative' => true,
            ],
        ];

        foreach ($definitions as $def) {
            $account = Account::updateOrCreate(
                [
                    'legal_entity_id' => $le->id,
                    'currency' => 'KES',
                    'owner_kind' => $def['owner_kind']->value,
                    'owner_id' => $def['owner_id'],
                    'code' => $def['code'],
                ],
                [
                    'class' => $def['class']->value,
                    'normal_side' => $def['normal_side']->value,
                    'spendable' => $def['spendable'],
                    'allows_negative' => $def['allows_negative'],
                    'state' => AccountState::OPEN->value,
                ],
            );

            AccountBalance::firstOrCreate(
                ['account_id' => $account->id],
                ['posted_minor' => 0, 'reserved_minor' => 0, 'version' => 0],
            );
        }
    }
}
