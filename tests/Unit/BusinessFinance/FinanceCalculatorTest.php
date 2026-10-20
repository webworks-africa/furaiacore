<?php

declare(strict_types=1);

namespace Tests\Unit\BusinessFinance;

use Domain\BusinessFinance\InvalidFinanceInput;
use Domain\BusinessFinance\Services\FinanceCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FinanceCalculatorTest extends TestCase
{
    public function test_line_rounding_discount_then_exclusive_tax_is_exact(): void
    {
        $result = (new FinanceCalculator)->calculate('KES', 2, [['quantity' => '2.5', 'unit_minor' => '101', 'discount_percent' => '10', 'tax_percent' => '16']]);
        self::assertSame(['gross_minor' => 253, 'discount_minor' => 25, 'net_minor' => 228, 'tax_minor' => 36, 'total_minor' => 264], $result['totals']);
        self::assertSame(FinanceCalculator::RULE, $result['rule_version']);
    }

    public function test_half_up_is_per_line_and_zero_and_full_discount_are_supported(): void
    {
        $calculator = new FinanceCalculator;
        $line = ['quantity' => '0.5', 'unit_minor' => '1', 'tax_percent' => '50'];
        $result = $calculator->calculate('KES', 2, [$line, $line]);
        self::assertSame(4, $result['totals']['total_minor']);
        self::assertSame(0, $calculator->calculate('KES', 2, [['quantity' => '1', 'unit_minor' => '0']])['totals']['total_minor']);
        self::assertSame(0, $calculator->calculate('KES', 2, [['quantity' => '1', 'unit_minor' => '101', 'discount_percent' => '100', 'tax_percent' => '100']])['totals']['total_minor']);
    }

    public function test_six_place_precision_and_currency_exponent_are_preserved(): void
    {
        $result = (new FinanceCalculator)->calculate('JPY', 0, [['quantity' => '0.000001', 'unit_minor' => '500000', 'tax_percent' => '0.000001']]);
        self::assertSame(0, $result['exponent']);
        self::assertSame(1, $result['totals']['total_minor']);
    }

    /** @return iterable<string, array{array<int, mixed>}> */
    public static function invalidLines(): iterable
    {
        foreach ([1.5, 1, '1e2', '-1', '0', '01', '0.0000001', '', 'NaN'] as $quantity) {
            yield 'quantity-'.serialize($quantity) => [[['quantity' => $quantity, 'unit_minor' => '100']]];
        }
        yield 'float money' => [[['quantity' => '1', 'unit_minor' => 1.0]]];
        yield 'decimal money' => [[['quantity' => '1', 'unit_minor' => '1.50']]];
        yield 'negative money' => [[['quantity' => '1', 'unit_minor' => '-1']]];
        yield 'discount above 100' => [[['quantity' => '1', 'unit_minor' => '1', 'discount_percent' => '100.000001']]];
        yield 'negative tax' => [[['quantity' => '1', 'unit_minor' => '1', 'tax_percent' => '-1']]];
        yield 'unknown field' => [[['quantity' => '1', 'unit_minor' => '1', 'tenant_id' => 'injected']]];
        yield 'overflow' => [[['quantity' => '999999999', 'unit_minor' => '999999999999']]];
        yield 'not object' => [[false]];
        yield 'empty' => [[]];
        yield 'too many' => [array_fill(0, 101, ['quantity' => '1', 'unit_minor' => '1'])];
    }

    /** @param array<int, mixed> $lines */
    #[DataProvider('invalidLines')]
    public function test_invalid_or_inexact_inputs_are_rejected(array $lines): void
    {
        $this->expectException(InvalidFinanceInput::class);
        (new FinanceCalculator)->calculate('KES', 2, $lines);
    }

    public function test_aggregate_overflow_is_rejected_without_integer_overflow(): void
    {
        $this->expectException(InvalidFinanceInput::class);
        (new FinanceCalculator)->calculate('KES', 2, array_fill(0, 100, ['quantity' => '9000', 'unit_minor' => '999999999999']));
    }
}
