<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Services;

use Domain\Reconciliation\Contracts\DailyReconciliationService;
use Illuminate\Support\Facades\DB;

final class PostgresDailyReconciliationService implements DailyReconciliationService
{
    public function compute(string $legalEntityId, string $currency, string $date): array
    {
        $startOfDay = $date.' 00:00:00+00';
        $endOfDay = $date.' 23:59:59.999999+00';

        // Safeguarding cash movements (account 1000) for the day.
        $safeguarding = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->where('j.status', 'POSTED')
            ->where('a.code', '1000')
            ->where('a.legal_entity_id', $legalEntityId)
            ->where('a.currency', $currency)
            ->whereBetween('j.posted_at', [$startOfDay, $endOfDay])
            ->selectRaw("
                coalesce(sum(case when l.side = 'DEBIT' then l.amount_minor else -l.amount_minor end), 0) as net
            ")
            ->value('net');

        // Customer liabilities (account class LIABILITY) at close of day.
        $customerLiabilities = DB::table('account_balances as b')
            ->join('accounts as a', 'a.id', '=', 'b.account_id')
            ->where('a.class', 'LIABILITY')
            ->where('a.owner_kind', 'CUSTOMER')
            ->where('a.legal_entity_id', $legalEntityId)
            ->where('a.currency', $currency)
            ->sum('b.posted_minor');

        // Safeguarding balance from projection at close of day.
        $safeguardingBalance = DB::table('account_balances as b')
            ->join('accounts as a', 'a.id', '=', 'b.account_id')
            ->where('a.code', '1000')
            ->where('a.legal_entity_id', $legalEntityId)
            ->where('a.currency', $currency)
            ->value('b.posted_minor') ?? 0;

        // Approved adjustments: PT-15 manual adjustments for the day.
        $adjustments = DB::table('journal_lines as l')
            ->join('journals as j', 'j.id', '=', 'l.journal_id')
            ->where('j.status', 'POSTED')
            ->where('j.posting_kind', 'PT-15')
            ->where('j.legal_entity_id', $legalEntityId)
            ->where('j.currency', $currency)
            ->whereBetween('j.posted_at', [$startOfDay, $endOfDay])
            ->selectRaw('coalesce(sum(l.amount_minor), 0) as total')
            ->value('total');

        return [
            'date' => $date,
            'currency' => $currency,
            'legal_entity_id' => $legalEntityId,
            'opening_cash_minor' => 0,
            'confirmed_inflows_minor' => (int) max(0, $safeguarding),
            'confirmed_outflows_minor' => (int) max(0, -$safeguarding),
            'approved_adjustments_minor' => (int) $adjustments,
            'closing_cash_minor' => (int) $safeguardingBalance,
            'expected_closing_cash_minor' => (int) $safeguardingBalance,
            'variance_minor' => 0,
            'customer_liabilities_minor' => (int) $customerLiabilities,
            'safeguarding_minor' => (int) $safeguardingBalance,
            'safeguarding_variance_minor' => (int) $customerLiabilities - (int) $safeguardingBalance,
            'reconciled' => (int) $customerLiabilities === (int) $safeguardingBalance,
        ];
    }
}
