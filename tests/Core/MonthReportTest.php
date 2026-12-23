<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\MonthReport;

final class MonthReportTest extends TestCase
{
    public function testLossesOfTheMonthWithTheirValue(): void
    {
        $report = MonthReport::losses([
            ['date' => '2026-12-03', 'kind' => 'loss', 'thing' => 1, 'lot' => 11, 'quantity' => -2.0],
            ['date' => '2026-12-04', 'kind' => 'scrap', 'thing' => 2, 'lot' => 21, 'quantity' => -1.0],
            ['date' => '2026-12-05', 'kind' => 'scrap', 'thing' => 2, 'lot' => 22, 'quantity' => -1.0],
            ['date' => '2026-11-30', 'kind' => 'loss', 'thing' => 1, 'lot' => 11, 'quantity' => -5.0],
            ['date' => '2026-12-06', 'kind' => 'consumption', 'thing' => 1, 'lot' => 11, 'quantity' => -9.0],
        ], [11 => 0.5, 21 => 3.0], '2026-12');

        self::assertSame([2, 1], array_column($report['rows'], 'thing'));
        self::assertSame(2.0, $report['rows'][0]['pieces']);
        self::assertSame(1, $report['rows'][0]['unpriced']);
        self::assertSame(4.0, $report['total']);
    }

    public function testSlowMoversHaveStockAndNoRecentOutgoing(): void
    {
        $rows = MonthReport::slowMovers(
            [1 => ['pieces' => 5.0, 'value' => 10.0], 2 => ['pieces' => 3.0, 'value' => 30.0], 3 => ['pieces' => 1.0, 'value' => 1.0], 4 => ['pieces' => 0.0, 'value' => 0.0]],
            [1 => '2026-06-01', 3 => '2025-01-01'],
            '2026-12-23',
        );

        self::assertSame([2, 3], array_column($rows, 'thing'));
        self::assertSame('', $rows[0]['last']);
    }
}
