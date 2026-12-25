<?php

namespace Tests\Unit;

use App\Services\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The commission formula and amount validation used by every partner wallet
 * operation: round_half_up(amount x pct / 100, 2), exact, never a float.
 */
class PartnerMoneyTest extends TestCase
{
    public static function commissions(): array
    {
        return [
            'contract example'          => ['1499.00', '5.00', '74.95'],
            'exactly half a paisa up'   => ['0.10', '5.00', '0.01'],   // 0.005
            'just under half a paisa'   => ['0.09', '5.00', '0.00'],   // 0.0045
            'half at third decimal'     => ['333.33', '12.50', '41.67'], // 41.66625
            'below half at 4th place'   => ['0.01', '49.99', '0.00'],  // 0.004999
            'half exactly at 50%'       => ['0.01', '50.00', '0.01'],  // 0.005
            'tiny pct'                  => ['1.01', '0.50', '0.01'],   // 0.00505
            'float trap 0.1+0.2 style'  => ['0.30', '10.00', '0.03'],
            'fractional pct'            => ['1234.56', '7.25', '89.51'], // 89.5056
            'hundred percent'           => ['99999999.99', '100.00', '99999999.99'],
            'zero percent'              => ['1499.00', '0.00', '0.00'],
            'return of 299 at 5%'       => ['299.00', '5.00', '14.95'],
            'round 2.675 (float says 2.67)' => ['53.50', '5.00', '2.68'], // 2.675
        ];
    }

    #[DataProvider('commissions')]
    public function test_commission_is_exact_half_up(string $amount, string $pct, string $expected): void
    {
        $this->assertSame($expected, Money::commission($amount, $pct));
    }

    public function test_addition_is_exact(): void
    {
        $this->assertSame('0.30', Money::add('0.10', '0.20'));
        $this->assertSame('925.05', Money::sub('1000.00', '74.95'));
        $this->assertSame('940.00', Money::add('925.05', '14.95'));
    }

    public static function amounts(): array
    {
        return [
            ['1000', true], ['1000.5', true], ['74.95', true], [74.95, true], [10, true], [' 5.50 ', true],
            ['0', false], ['0.00', false], ['-1', false], [-5, false], ['1.005', false], [1.005, false],
            ['1e3', false], ['abc', false], ['', false], [null, false], ['100000000.00', false], [[], false],
            ['1,000', false], ['+10', false],
        ];
    }

    #[DataProvider('amounts')]
    public function test_amount_validation($value, bool $valid): void
    {
        $this->assertSame($valid, Money::isValidAmount($value));
    }

    public function test_pct_validation(): void
    {
        $this->assertTrue(Money::isValidPct('0'));
        $this->assertTrue(Money::isValidPct('100'));
        $this->assertTrue(Money::isValidPct('12.5'));
        $this->assertTrue(Money::isValidPct(7.25));
        $this->assertFalse(Money::isValidPct('100.01'));
        $this->assertFalse(Money::isValidPct('5.125'));
        $this->assertFalse(Money::isValidPct('-1'));
        $this->assertFalse(Money::isValidPct('abc'));
    }

    public function test_of_normalises_db_values(): void
    {
        $this->assertSame('5.00', Money::of('5'));
        $this->assertSame('925.05', Money::of(925.05));
        $this->assertSame('0.00', Money::of(null));
        $this->assertSame('1000.00', Money::of(1000));
    }
}
