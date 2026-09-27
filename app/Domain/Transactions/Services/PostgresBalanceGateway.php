<?php

declare(strict_types=1);

namespace Domain\Transactions\Services;

use Domain\Accounts\Enums\AccountClass;
use Domain\Accounts\Enums\AccountState;
use Domain\Accounts\Models\Account;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Enums\HoldState;
use Domain\Transactions\Models\Hold;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\Uuid;

final class PostgresBalanceGateway implements BalanceGateway
{
    public function resolveSpendable(
        string $accountId,
        string $legalEntityId,
        string $currency,
        string $ownerId,
        string $tenantId,
    ): ?Account {
        return Account::query()
            ->where('id', $accountId)
            ->where('legal_entity_id', $legalEntityId)
            ->where('currency', $currency)
            ->where('tenant_id', $tenantId)
            ->where('owner_id', $ownerId)
            ->where('class', AccountClass::LIABILITY->value)
            ->where('spendable', true)
            ->where('state', AccountState::OPEN->value)
            ->first();
    }

    public function resolveCounterparty(
        string $accountId,
        string $legalEntityId,
        string $currency,
        string $tenantId,
    ): ?Account {
        return Account::query()
            ->where('id', $accountId)
            ->where('legal_entity_id', $legalEntityId)
            ->where('currency', $currency)
            ->where('tenant_id', $tenantId)
            ->where('class', AccountClass::LIABILITY->value)
            ->where('state', AccountState::OPEN->value)
            ->first();
    }

    public function reserve(
        string $accountId,
        string $operationId,
        string $currency,
        int $amountMinor,
        \DateTimeImmutable $expiresAt,
    ): Hold {
        $row = DB::table('account_balances')
            ->where('account_id', $accountId)
            ->lockForUpdate()
            ->first();

        if ($row === null) {
            throw new \RuntimeException('Missing account projection.');
        }

        /** @var object{posted_minor: int|string, reserved_minor: int|string} $row */
        $posted = (int) $row->posted_minor;
        $reserved = (int) $row->reserved_minor;
        $available = $posted - $reserved;

        if ($available < $amountMinor) {
            throw new \RuntimeException('INSUFFICIENT_AVAILABLE_FUNDS');
        }

        DB::table('account_balances')
            ->where('account_id', $accountId)
            ->update([
                'reserved_minor' => DB::raw('reserved_minor + '.$amountMinor),
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);

        return Hold::create([
            'id' => Uuid::v7()->toRfc4122(),
            'operation_id' => $operationId,
            'account_id' => $accountId,
            'currency' => $currency,
            'amount_minor' => $amountMinor,
            'state' => HoldState::ACTIVE,
            'version' => 0,
            'expires_at' => $expiresAt,
        ]);
    }

    public function capture(Hold $hold): void
    {
        $locked = Hold::query()->lockForUpdate()->find($hold->id);

        if ($locked === null) {
            throw new \RuntimeException('Hold not found.');
        }

        if ($locked->state !== HoldState::ACTIVE) {
            throw new \RuntimeException('Hold is not ACTIVE: '.$locked->state->value);
        }

        DB::table('account_balances')
            ->where('account_id', $locked->account_id)
            ->update([
                'reserved_minor' => DB::raw('reserved_minor - '.$locked->amount_minor),
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);

        $locked->state = HoldState::CAPTURED;
        $locked->version = $locked->version + 1;
        $locked->resolved_at = now();
        $locked->save();
    }

    public function release(Hold $hold, string $reason): void
    {
        $locked = Hold::query()->lockForUpdate()->find($hold->id);

        if ($locked === null) {
            throw new \RuntimeException('Hold not found.');
        }

        if ($locked->state !== HoldState::ACTIVE) {
            throw new \RuntimeException('Hold is not ACTIVE: '.$locked->state->value);
        }

        DB::table('account_balances')
            ->where('account_id', $locked->account_id)
            ->update([
                'reserved_minor' => DB::raw('reserved_minor - '.$locked->amount_minor),
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);

        $locked->state = HoldState::RELEASED;
        $locked->version = $locked->version + 1;
        $locked->resolved_at = now();
        $locked->save();
    }
}
