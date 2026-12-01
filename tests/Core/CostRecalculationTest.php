<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\CostRecalculation;
use TaxmodStock\Core\Structure;

final class CostRecalculationTest extends TestCase
{
    private const PARTS = [
        ['thing' => 7, 'lot' => 0, 'quantity' => 1.0, 'unit_price' => null, 'source' => 'none'],
        ['thing' => 8, 'lot' => 0, 'quantity' => 4.0, 'unit_price' => 0.1, 'source' => 'lot'],
        ['thing' => 9, 'lot' => 0, 'quantity' => 2.0, 'unit_price' => 0.5, 'source' => 'lot'],
    ];

    public function testEachPartTakesTodaysPriceOfTheLotsItsBuildTook(): void
    {
        $parts = CostRecalculation::parts(self::PARTS, [
            7 => [['lot' => 43386, 'quantity' => 2.0, 'unit_price' => 3.2, 'source' => 'lot']],
            8 => [
                ['lot' => 20, 'quantity' => 6.0, 'unit_price' => 0.1, 'source' => 'lot'],
                ['lot' => 21, 'quantity' => 2.0, 'unit_price' => 0.3, 'source' => 'last_purchase'],
            ],
        ]);

        self::assertSame(['thing' => 7, 'lot' => 0, 'quantity' => 1.0, 'unit_price' => 3.2, 'source' => 'lot'], $parts[0]);
        self::assertSame(0.15, $parts[1]['unit_price']);
        self::assertSame('last_purchase', $parts[1]['source']);
        // Not taken by the build found: kept as frozen.
        self::assertSame(self::PARTS[2], $parts[2]);
    }

    public function testALotStillWithoutPriceLeavesThePartWithoutPriceNeverZero(): void
    {
        $parts = CostRecalculation::parts(self::PARTS, [
            8 => [
                ['lot' => 20, 'quantity' => 6.0, 'unit_price' => 0.1, 'source' => 'lot'],
                ['lot' => 22, 'quantity' => 2.0, 'unit_price' => null, 'source' => 'none'],
            ],
        ]);

        self::assertNull($parts[1]['unit_price']);
        self::assertSame('none', $parts[1]['source']);
    }

    public function testChangesFillHeldMoneyPartsAndAddMissingOnes(): void
    {
        $s       = self::structure();
        $parts   = CostRecalculation::parts(self::PARTS, [7 => [['lot' => 43386, 'quantity' => 2.0, 'unit_price' => 3.2, 'source' => 'lot']]]);
        $changes = CostRecalculation::changes($s, [['record' => 501, 'price' => 0], ['record' => 502, 'price' => 602], ['record' => 503, 'price' => 603]], $parts, [900 => 700, 901 => 0], 12.34567);

        self::assertSame([
            ['op' => 'set_values', 'record' => '501', 'values' => ['13' => ['neu' => ['30' => '3.2', '31' => '41']], '14' => '42']],
            ['op' => 'set_values', 'record' => '502', 'values' => ['13' => ['0' => ['30' => '0.1']], '14' => '42']],
            ['op' => 'set_values', 'record' => '503', 'values' => ['13' => ['0' => ['30' => '0.5']], '14' => '42']],
            ['op' => 'set_values', 'record' => '900', 'values' => ['20' => ['0' => ['30' => '12.3457']]]],
            ['op' => 'set_values', 'record' => '901', 'values' => ['20' => ['neu' => ['30' => '12.3457', '31' => '41']]]],
        ], $changes);
    }

    public function testAPartWithoutPriceIsNotWritten(): void
    {
        $changes = CostRecalculation::changes(self::structure(), [['record' => 501, 'price' => 0]], [self::PARTS[0]], [], 0.0);

        self::assertSame([], $changes);
    }

    private static function structure(): Structure
    {
        return Structure::fromArray([
            'nodes'  => ['lot' => 2, 'money' => 8],
            'fields' => ['calc_part_price' => 13, 'calc_part_source' => 14, 'lot_value' => 20, 'money_amount' => 30, 'money_unit' => 31],
            'values' => ['currency_default' => 41, 'price_source_lot' => 42, 'price_source_last_purchase' => 43],
        ]);
    }
}
