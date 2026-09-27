<?php

declare(strict_types=1);

namespace Application\Queries\ListAccounts;

use Domain\Accounts\Models\Account;
use Domain\Identity\ValueObjects\SandboxPrincipal;
use Illuminate\Support\Facades\DB;

final class ListAccountsHandler
{
    /**
     * @return array{items: list<array<string, mixed>>}
     */
    public function handle(SandboxPrincipal $principal, string $legalEntityId): array
    {
        $rows = Account::query()
            ->where('legal_entity_id', $legalEntityId)
            ->where('tenant_id', $principal->tenantId)
            ->where('owner_kind', 'CUSTOMER')
            ->where('owner_id', $principal->subjectId)
            ->orderBy('code')
            ->get();

        $items = array_values($rows->map(function (Account $account): array {
            $balance = DB::table('account_balances')
                ->where('account_id', $account->id)
                ->first();

            return [
                'id' => $account->id,
                'currency' => $account->currency,
                'code' => $account->code,
                'class' => $account->class->value,
                'normal_side' => $account->normal_side->value,
                'spendable' => $account->spendable,
                'state' => $account->state->value,
                'balance' => [
                    'posted_minor' => (int) ($balance->posted_minor ?? 0),
                    'reserved_minor' => (int) ($balance->reserved_minor ?? 0),
                    'available_minor' => (int) ($balance->posted_minor ?? 0) - (int) ($balance->reserved_minor ?? 0),
                    'as_of' => now()->toIso8601String(),
                ],
            ];
        })->all());

        return ['items' => $items];
    }
}
