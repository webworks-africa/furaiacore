<?php

declare(strict_types=1);

namespace Domain\BusinessFinance\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Domain\BusinessFinance\InvalidFinanceInput;

final class FinanceCalculator
{
    public const RULE = 'BF1-HALF-UP-LINE-v1';

    /**
     * @param  array<int, mixed>  $lines
     * @return array<string, mixed>
     */
    public function calculate(string $currency, int $exponent, array $lines): array
    {
        if (! preg_match('/^[A-Z]{3}$/D', $currency) || $exponent < 0 || $exponent > 6 || count($lines) < 1 || count($lines) > 100 || ! array_is_list($lines)) {
            throw new InvalidFinanceInput('Invalid calculation inputs.');
        }
        $totals = ['gross_minor' => 0, 'discount_minor' => 0, 'net_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0];
        $results = [];
        foreach ($lines as $line) {
            if (! is_array($line) || array_diff(array_keys($line), ['quantity', 'unit_minor', 'discount_percent', 'tax_percent']) !== [] || ! is_string($line['unit_minor'] ?? null) || ! preg_match('/^(0|[1-9][0-9]{0,11})$/D', $line['unit_minor'])) {
                throw new InvalidFinanceInput('Invalid calculation line.');
            }
            $quantity = $this->decimal($line['quantity'] ?? null, false);
            $discount = $this->decimal($line['discount_percent'] ?? '0', true);
            $tax = $this->decimal($line['tax_percent'] ?? '0', true);
            $gross = $this->minor($quantity->multipliedBy($line['unit_minor']));
            $reduction = $this->minor(BigDecimal::of($gross)->multipliedBy($discount)->dividedBy(100, 12, RoundingMode::UNNECESSARY));
            $net = $gross - $reduction;
            $taxMinor = $this->minor(BigDecimal::of($net)->multipliedBy($tax)->dividedBy(100, 12, RoundingMode::UNNECESSARY));
            $row = ['gross_minor' => $gross, 'discount_minor' => $reduction, 'net_minor' => $net, 'tax_minor' => $taxMinor, 'total_minor' => $this->minor(BigDecimal::of($net)->plus($taxMinor))];
            foreach ($row as $key => $value) {
                $totals[$key] = $this->minor(BigDecimal::of($totals[$key])->plus($value));
            }
            $results[] = $row;
        }

        return ['currency' => $currency, 'exponent' => $exponent, 'rule_version' => self::RULE, 'lines' => $results, 'totals' => $totals];
    }

    public function validateRate(mixed $value): void
    {
        $this->decimal($value, true);
    }

    private function decimal(mixed $value, bool $rate): BigDecimal
    {
        if (! is_string($value) || ! preg_match('/^(0|[1-9][0-9]{0,8})(\.[0-9]{1,6})?$/D', $value)) {
            throw new InvalidFinanceInput('Exact decimal strings required.');
        }
        $number = BigDecimal::of($value);
        if ((! $rate && $number->isLessThanOrEqualTo(0)) || ($rate && $number->isGreaterThan(100))) {
            throw new InvalidFinanceInput('Decimal outside allowed range.');
        }

        return $number;
    }

    private function minor(BigDecimal $value): int
    {
        $rounded = $value->toScale(0, RoundingMode::HALF_UP);
        if ($rounded->isLessThan(0) || $rounded->isGreaterThan('9000000000000000')) {
            throw new InvalidFinanceInput('Calculated amount outside supported range.');
        }

        return $rounded->toInt();
    }
}
