<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Trace;

final class TraceTest extends TestCase
{
    public function testUsedInAndContains(): void
    {
        $lines = [
            ['kind' => 'build', 'reference' => 500, 'date' => '2026-12-01', 'lot' => 1, 'thing' => 10, 'quantity' => -4.0],
            ['kind' => 'build', 'reference' => 500, 'date' => '2026-12-01', 'lot' => 2, 'thing' => 11, 'quantity' => -2.0],
            ['kind' => 'receipt', 'reference' => 500, 'date' => '2026-12-02', 'lot' => 9, 'thing' => 90, 'quantity' => 2.0],
            ['kind' => 'sale', 'reference' => 700, 'date' => '2026-12-05', 'lot' => 9, 'thing' => 90, 'quantity' => -1.0],
            ['kind' => 'consumption', 'reference' => 0, 'date' => '2026-12-06', 'lot' => 1, 'thing' => 10, 'quantity' => -1.0],
        ];

        $trace = Trace::of($lines, [1, 9]);

        self::assertSame([['reference' => 500, 'kind' => 'build', 'date' => '2026-12-01', 'quantity' => 4.0]], $trace['used'][1]);
        self::assertSame(700, $trace['used'][9][0]['reference']);
        self::assertSame([1, 2], array_column($trace['contains'][9], 'lot'));
        self::assertArrayNotHasKey(1, $trace['contains']);
    }
}
