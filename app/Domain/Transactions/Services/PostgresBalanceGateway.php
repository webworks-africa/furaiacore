<?php

declare(strict_types=1);

namespace Domain\Transactions\Services;

use Domain\Accounts\Enums\AccountClass;
use Domain\Accounts\Enums\AccountState;
use Domain\Accounts\Models\Account;
use Domain\Transactions\Contracts\BalanceGateway;
use Domain\Transactions\Models\Hold;
use Illuminate\Database\QueryException;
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
        try {
            return DB::transaction(function () use ($accountId, $operationId, $currency, $amountMinor, $expiresAt): Hold {
                $id = Uuid::v7()->toRfc4122();
                DB::select('SELECT public.reserve_customer_hold(?, ?, ?, ?, ?, ?)', [
                    $id,
                    $accountId,
                    $operationId,
                    $currency,
                    $amountMinor,
                    $expiresAt->format('Y-m-d H:i:s.uP'),
                ]);

                return Hold::query()->findOrFail($id);
            });
        } catch (QueryException $e) {
            // The savepoint has rolled back before the handler records a rejection.
            if (($e->errorInfo[0] ?? null) === 'P0001'
                && str_contains((string) ($e->errorInfo[2] ?? ''), 'INSUFFICIENT_AVAILABLE_FUNDS')
            ) {
                throw new \RuntimeException('INSUFFICIENT_AVAILABLE_FUNDS', 0, $e);
            }

            throw $e;
        }
    }

    public function capture(Hold $hold): void
    {
        $this->resolve($hold, 'CAPTURED');
    }

    public function release(Hold $hold, string $reason): void
    {
        $this->resolve($hold, 'RELEASED');
    }

    private function resolve(Hold $hold, string $target): void
    {
        DB::transaction(function () use ($hold, $target): void {
            DB::select('SELECT public.resolve_customer_hold(?, ?)', [$hold->id, $target]);
        });
    }
}
