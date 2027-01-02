<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\BoardLabor;

final class BoardLaborTest extends TestCase
{
    /** Stefan 02.01.2027: ESP-RS232, 20 boards alone in the order — half an hour at 15 € is 7,50 € on the line, 0,375 € a board. */
    public function testOneBoardPurchaseTakesTheWholeHalfHour(): void
    {
        self::assertSame([42288 => 750], BoardLabor::shares([42288 => 20.0], 15.0, 0.5));
    }

    /** Once per order: two board purchases share it by quantity, the first takes the cent rounding leaves over. */
    public function testSharedByQuantityAndTheSumStays(): void
    {
        $shares = BoardLabor::shares([1 => 5.0, 2 => 10.0, 3 => 15.0], 15.0, 0.5);

        self::assertSame(750, array_sum($shares));
        self::assertSame([1 => 125, 2 => 250, 3 => 375], $shares);
        self::assertSame(1001, array_sum(BoardLabor::shares([1 => 1.0, 2 => 1.0, 3 => 1.0], 20.02, 0.5)));
    }

    public function testNoHoursOrNoBoardsAddNothing(): void
    {
        self::assertSame([], BoardLabor::shares([1 => 20.0], 15.0, 0.0));
        self::assertSame([], BoardLabor::shares([], 15.0, 0.5));
    }

    /** A dollar purchase holds dollars (the model adds only like amounts): € × quote; without a quote nothing. */
    public function testAmountInThePurchaseCurrency(): void
    {
        self::assertSame('7.50', BoardLabor::inCurrency(750, true, null));
        self::assertSame('8.7075', BoardLabor::inCurrency(750, false, '1.161'));
        self::assertNull(BoardLabor::inCurrency(750, false, null));
    }
}
