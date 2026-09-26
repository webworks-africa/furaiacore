<?php

declare(strict_types=1);

namespace Domain\Reconciliation\Contracts;

interface DailyReconciliationService
{
    /**
     * Compute the daily equation for a legal entity and currency.
     *
     *   opening_cash + confirmed_inflows - confirmed_outflows + approved_adjustments
     *     = closing_cash
     *
     * Also compare total customer liabilities against safeguarded value.
     *
     * @return array{
     *     date: string,
     *     currency: string,
     *     legal_entity_id: string,
     *     opening_cash_minor: int,
     *     confirmed_inflows_minor: int,
     *     confirmed_outflows_minor: int,
     *     approved_adjustments_minor: int,
     *     closing_cash_minor: int,
     *     expected_closing_cash_minor: int,
     *     variance_minor: int,
     *     customer_liabilities_minor: int,
     *     safeguarding_minor: int,
     *     safeguarding_variance_minor: int,
     *     reconciled: bool
     * }
     */
    public function compute(
        string $legalEntityId,
        string $currency,
        string $date,
    ): array;
}
