<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\BuildPrices;
use TaxmodStock\Core\CostRecalculation;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\TestTime;
use TaxmodStock\Core\Calculation;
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

    public function testACompletePriceIsOutdatedOnceALotItsBuildTookIsWorthOtherwise(): void
    {
        // D-1645: lot 20 was 0.10 at the completion, its purchase is now 0.004 per piece (packet → pieces).
        $frozen = [self::PARTS[1], self::PARTS[2]];
        $today  = CostRecalculation::parts($frozen, [8 => [['lot' => 20, 'quantity' => 4.0, 'unit_price' => 0.004, 'source' => 'lot']]]);

        self::assertTrue(CostRecalculation::outdated($frozen, $today));
    }

    public function testTheSamePriceToTheFourthPlaceIsNotOutdated(): void
    {
        $frozen = [self::PARTS[1], self::PARTS[2]];
        $today  = CostRecalculation::parts($frozen, [8 => [['lot' => 20, 'quantity' => 4.0, 'unit_price' => 0.10004, 'source' => 'lot']]]);

        self::assertFalse(CostRecalculation::outdated($frozen, $today));
        self::assertFalse(CostRecalculation::outdated($frozen, $frozen));
    }

    public function testAPartWithoutPriceOnEitherSideDoesNotMarkOutdated(): void
    {
        // Frozen without price: incomplete, offered anyway (D-1609). Without price today: «ohne Preis» stays as frozen.
        $lost = CostRecalculation::parts(self::PARTS, [
            7 => [['lot' => 43386, 'quantity' => 1.0, 'unit_price' => 3.2, 'source' => 'lot']],
            8 => [['lot' => 22, 'quantity' => 4.0, 'unit_price' => null, 'source' => 'none']],
        ]);

        self::assertFalse(CostRecalculation::outdated(self::PARTS, $lost));
    }

    public function testChangesFillHeldMoneyPartsAndAddMissingOnes(): void
    {
        $s       = self::structure();
        $parts   = CostRecalculation::parts(self::PARTS, [7 => [['lot' => 43386, 'quantity' => 2.0, 'unit_price' => 3.2, 'source' => 'lot']]]);
        $changes = CostRecalculation::changes($s, [['record' => 501, 'price' => 0], ['record' => 502, 'price' => 602], ['record' => 503, 'price' => 603]], $parts, [900 => 700, 901 => 0], 12.34567);

        self::assertSame([
            ['op' => 'set_values', 'record' => '501', 'values' => ['13' => ['neu' => ['125' => '3.2', '126' => '208']], '14' => '42']],
            ['op' => 'set_values', 'record' => '502', 'values' => ['13' => ['0' => ['125' => '0.1']], '14' => '42']],
            ['op' => 'set_values', 'record' => '503', 'values' => ['13' => ['0' => ['125' => '0.5']], '14' => '42']],
            ['op' => 'set_values', 'record' => '900', 'values' => ['108' => ['0' => ['125' => '12.3457']]]],
            ['op' => 'set_values', 'record' => '901', 'values' => ['108' => ['neu' => ['125' => '12.3457', '126' => '208']]]],
        ], $changes);
    }

    public function testAPartWithoutPriceIsNotWritten(): void
    {
        $changes = CostRecalculation::changes(self::structure(), [['record' => 501, 'price' => 0]], [self::PARTS[0]], [], 0.0);

        self::assertSame([], $changes);
    }

    public function testThePricesComeFromTheRuleBuildPricesUses(): void
    {
        // The build took 2 boards from lot 43386 (now with a value) and 8 slots from two lots, one priced by its last purchase.
        $rows  = [['lot' => 43386, 'place' => 5, 'quantity' => -2.0], ['lot' => 20, 'place' => 5, 'quantity' => -6.0], ['lot' => 21, 'place' => 5, 'quantity' => -2.0]];
        $taken = BuildPrices::of($rows, [43386 => 7, 20 => 8, 21 => 8], [43386 => 3.2, 20 => 0.1], [8 => 0.3]);
        $parts = CostRecalculation::parts(self::PARTS, $taken);

        self::assertSame([3.2, 0.15, 0.5], array_column($parts, 'unit_price'));
        self::assertSame(['lot', 'last_purchase', 'lot'], array_column($parts, 'source'));
    }

    public function testTheBuildIsTheOneConsumptionOfTheDaySinceThePreviousReceipt(): void
    {
        $build = [['lot' => 20, 'place' => 5, 'quantity' => -6.0]];
        $order = [
            ['deal' => 100, 'receipt' => false, 'date' => '2026-11-17', 'rows' => [['lot' => 19, 'place' => 5, 'quantity' => -1.0]]],
            ['deal' => 110, 'receipt' => true, 'date' => '2026-11-17', 'rows' => []],
            // A cut for the order: pieces come in.
            ['deal' => 115, 'receipt' => false, 'date' => '2026-11-17', 'rows' => [['lot' => 30, 'place' => 5, 'quantity' => -1.0], ['lot' => 31, 'place' => 5, 'quantity' => 4.0]]],
            ['deal' => 120, 'receipt' => false, 'date' => '2026-11-17', 'rows' => $build],
            ['deal' => 130, 'receipt' => true, 'date' => '2026-11-17', 'rows' => []],
        ];

        self::assertSame($build, CostRecalculation::buildOf($order, 130, '2026-11-17', 9));
    }

    public function testNoBuildOrAnotherDayIsRefused(): void
    {
        $this->expectException(StockError::class);
        $this->expectExceptionMessage('no_build_found');

        CostRecalculation::buildOf([['deal' => 120, 'receipt' => false, 'date' => '2026-11-16', 'rows' => [['lot' => 20, 'place' => 5, 'quantity' => -6.0]]]], 130, '2026-11-17', 9);
    }

    public function testTwoCandidatesAreRefusedNotGuessed(): void
    {
        $this->expectException(StockError::class);
        $this->expectExceptionMessage('build_ambiguous');

        $take = [['lot' => 20, 'place' => 5, 'quantity' => -6.0]];
        CostRecalculation::buildOf([
            ['deal' => 120, 'receipt' => false, 'date' => '2026-11-17', 'rows' => $take],
            ['deal' => 125, 'receipt' => false, 'date' => '2026-11-17', 'rows' => $take],
        ], 130, '2026-11-17', 9);
    }

    public function testTheTestTimeIsSetFilledOrClearedAtTheCalculation(): void
    {
        $s = Fixture::with(['fields' => ['calc_test_minutes' => 15], 'values' => ['unit_second' => 44]]);

        self::assertSame([['op' => 'set_values', 'record' => '70', 'values' => ['15' => ['neu' => ['125' => '600', '126' => '44']]]]],
            CostRecalculation::testChanges($s, ['calc' => 70, 'test' => 0], TestTime::perBoard(10.0)));
        self::assertSame([['op' => 'set_values', 'record' => '70', 'values' => ['15' => ['0' => ['125' => '300']]]]],
            CostRecalculation::testChanges($s, ['calc' => 70, 'test' => 71], TestTime::perBoard(5.0)));
        self::assertSame([['op' => 'remove_record', 'record' => '71']], CostRecalculation::testChanges($s, ['calc' => 70, 'test' => 71], TestTime::cleared()));
        self::assertSame([], CostRecalculation::testChanges($s, ['calc' => 70, 'test' => 0], TestTime::cleared()));
        self::assertSame([], CostRecalculation::testChanges($s, ['calc' => 70, 'test' => 71], null));
    }

    public function testWithoutTheFieldATestTimeIsRefused(): void
    {
        $this->expectException(StockError::class);

        CostRecalculation::testChanges(self::structure(), ['calc' => 70, 'test' => 0], TestTime::perBoard(10.0));
    }

    public function testTheTestTimeAddsToTheTotalOnItsOwnLine(): void
    {
        $b = Calculation::fromCost([
            'parts' => [['thing' => 7, 'quantity' => 1, 'unit_price' => 3.2, 'source' => 'lot']],
            'setup' => ['hours' => 0.5, 'wage' => 20, 'divisor' => 1],
            'work'  => ['minutes' => 30, 'wage' => 20],
            'test'  => ['minutes' => 6],
        ])->breakdown();

        self::assertSame(['minutes' => 6.0, 'wage' => 20.0, 'amount' => 2.0], $b['test']);
        self::assertSame(25.2, $b['total']);
        self::assertNull(Calculation::fromCost(['setup' => ['hours' => 0, 'wage' => 20, 'divisor' => 1], 'parts' => []])->breakdown()['test']['minutes']);
    }

    private static function structure(): Structure
    {
        // Fixture: money amount 125, unit 126, lot value 108, currency 208.
        return Fixture::with(['fields' => ['calc_part_price' => 13, 'calc_part_source' => 14], 'values' => ['price_source_lot' => 42, 'price_source_last_purchase' => 43]]);
    }

    /**
     * D-1652: a refill after the completion counts for this board's revision only, shared out over the boards of its material
     * that had arrived before it; one before the completion, one of another revision, and the receipt itself do not count.
     */
    public function testARefillIsSharedOutOverTheBoardsArrivedBeforeIt(): void
    {
        $thingOf = static fn (int $lot): int => [500 => 90, 501 => 90, 502 => 91, 600 => 7, 601 => 7, 602 => 8][$lot] ?? 0;
        $ofOrder = [
            ['deal' => 10, 'receipt' => false, 'refill' => [['lot' => 602, 'place' => 3, 'quantity' => -1.0, 'position' => 40]], 'arrived' => []],
            ['deal' => 20, 'receipt' => true, 'refill' => [], 'arrived' => [['lot' => 500, 'place' => 3, 'quantity' => 1.0], ['lot' => 501, 'place' => 3, 'quantity' => 1.0], ['lot' => 502, 'place' => 3, 'quantity' => 1.0]]],
            ['deal' => 30, 'receipt' => false, 'refill' => [['lot' => 600, 'place' => 3, 'quantity' => -2.0, 'position' => 41], ['lot' => 602, 'place' => 3, 'quantity' => -1.0, 'position' => 99]], 'arrived' => []],
        ];

        $refills = CostRecalculation::refillsOf($ofOrder, 20, [40, 41], $thingOf, 90);

        self::assertSame([7 => 1.0], $refills['per_board']);
        self::assertSame([['lot' => 600, 'place' => 3, 'quantity' => -2.0]], $refills['taken']);
        self::assertSame(['taken' => [], 'per_board' => []], CostRecalculation::refillsOf($ofOrder, 30, [40, 41], $thingOf, 90));
    }

    /** D-1652: priced once — after the recalculation the refilled pieces stand in the frozen parts and nothing is missing. */
    public function testARefillIsMissingUntilThePriceHoldsIt(): void
    {
        $frozen = [['thing' => 7, 'quantity' => 3.0], ['thing' => 8, 'quantity' => 1.0]];

        self::assertSame([7 => 1.0], CostRecalculation::refillMissing($frozen, [7 => 3.0, 8 => 1.0], [7 => 1.0]));
        self::assertSame([], CostRecalculation::refillMissing([...$frozen, ['thing' => 7, 'quantity' => 1.0]], [7 => 3.0, 8 => 1.0], [7 => 1.0]));
    }
}
