<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\BlockedStock;

/** W1-07: «Verfügbar = physisch − reserviert − gesperrt» — the blocked part, never counted twice. */
final class BlockedStockTest extends TestCase
{
    /** @param array<int, float> $bound */
    private static function blocked(array $blocked, array $bound = [], array $held = []): array
    {
        $byPlace = [
            1 => [10 => 4.0],              // thing 100
            2 => [10 => 3.0, 20 => 2.0],   // thing 100, 20 is a reserved or Warenausgang place
            3 => [10 => 5.0],              // thing 200
        ];
        $thingOf = [1 => 100, 2 => 100, 3 => 200];

        return BlockedStock::byThing($byPlace, $blocked, $bound, static fn (int $place): bool => in_array($place, $held, true), static fn (int $lot): ?int => $thingOf[$lot] ?? null);
    }

    public function testOnlyBlockedLotsCount(): void
    {
        self::assertSame([], self::blocked([]));
        self::assertSame([100 => 4.0], self::blocked([1]));
        self::assertSame([100 => 9.0, 200 => 5.0], self::blocked([1, 2, 3]));
    }

    public function testWhatAReservedOrOutboundPlaceHoldsIsNotTakenOffTwice(): void
    {
        self::assertSame([100 => 5.0], self::blocked([2]));
        self::assertSame([100 => 3.0], self::blocked([2], held: [20]));
    }

    public function testWhatAReservationNamesIsNotTakenOffTwice(): void
    {
        self::assertSame([100 => 2.0], self::blocked([1], [1 => 2.0]));
        self::assertSame([], self::blocked([1], [1 => 9.0]), 'never below nothing');
    }

    public function testALotTwiceInTheListCountsOnce(): void
    {
        self::assertSame([200 => 5.0], self::blocked([3, 3]));
    }

    public function testALotWithoutStockOrThingAddsNothing(): void
    {
        self::assertSame([], self::blocked([9]));
    }
}
