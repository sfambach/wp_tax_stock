<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\OfferComparison;

final class OfferComparisonTest extends TestCase
{
    public function testCheapestTotalFirstWithMinimumStepsAndDollarsConverted(): void
    {
        $offers = [
            ['merchant' => 'Mouser', 'price' => '0.129', 'currency' => 'EUR', 'min' => 1, 'mult' => 1, 'stock' => 100],
            ['merchant' => 'TME', 'price' => '0.0458', 'currency' => 'EUR', 'min' => 10, 'mult' => 10, 'stock' => 100],
            ['merchant' => 'LCSC', 'price' => '0.05', 'currency' => 'USD', 'min' => 1, 'mult' => 1, 'stock' => 100],
            ['merchant' => 'Farnell', 'price' => '', 'currency' => '', 'stock' => 5],
            ['merchant' => 'Odd', 'price' => '0.01', 'currency' => 'XYZ'],
        ];
        $ranked = OfferComparison::rank($offers, 3, static fn (string $c): ?float => $c === 'USD' ? 1.25 : null);

        self::assertSame(['LCSC', 'Mouser', 'TME', 'Farnell', 'Odd'], array_column($ranked, 'merchant'));
        self::assertSame([3, 3, 10], array_column(array_slice($ranked, 0, 3), 'buy'));
        self::assertEqualsWithDelta(0.04, $ranked[0]['each_ref'], 1e-9);
        self::assertEqualsWithDelta(0.12, $ranked[0]['total_ref'], 1e-9);
        self::assertEqualsWithDelta(0.458, $ranked[2]['total_ref'], 1e-9);
        self::assertNull($ranked[3]['total_ref']);
        self::assertNull($ranked[4]['total_ref']);
    }

    public function testAnOfferThatCannotDeliverGoesBelowDearerOnesInStock(): void
    {
        $ranked = OfferComparison::rank([
            ['merchant' => 'Cheap', 'price' => '0.10', 'currency' => 'EUR', 'stock' => 0],
            ['merchant' => 'Dear', 'price' => '0.50', 'currency' => 'EUR', 'stock' => 100],
            ['merchant' => 'Unknown', 'price' => '0.30', 'currency' => 'EUR'],
            // AliExpress search: the key is there, its value unknown (Earth e2e 18.12.).
            ['merchant' => 'AliExpress', 'price' => '0.40', 'currency' => 'EUR', 'stock' => null],
            ['merchant' => 'Few', 'price' => '0.05', 'currency' => 'EUR', 'stock' => 2],
        ], 5, static fn (): ?float => null);

        self::assertSame(['Unknown', 'AliExpress', 'Dear', 'Few', 'Cheap'], array_column($ranked, 'merchant'));
    }

    public function testOnTheSameTotalAnOfferInStockComesFirst(): void
    {
        $ranked = OfferComparison::rank([
            ['merchant' => 'A', 'price' => '1', 'currency' => 'EUR', 'stock' => 0],
            ['merchant' => 'B', 'price' => '1', 'currency' => 'EUR', 'stock' => 9],
        ], 2, static fn (): ?float => null);

        self::assertSame(['B', 'A'], array_column($ranked, 'merchant'));
        self::assertSame(8, OfferComparison::rank([['price' => '1', 'min' => 5, 'mult' => 4]], 2, static fn (): ?float => null)[0]['buy']);
    }

    public function testABreakIsPickedForTheQuantityReallyBought(): void
    {
        $breaks = [[100, 0.0273], [10, '0.0458'], [1000, '1.7e-2']];

        self::assertSame('0.0458', OfferComparison::pick($breaks, 25));
        self::assertSame('0.0458', OfferComparison::pick($breaks, 3));
        self::assertSame('0.017', OfferComparison::pick($breaks, 5000));
        self::assertNull(OfferComparison::pick([[1, 'n/a']], 5));

        // 95 asked, sold in steps of 10 → 100 bought, which reaches the 100 break.
        $row = OfferComparison::rank([['merchant' => 'TME', 'breaks' => $breaks, 'price' => null, 'currency' => 'EUR', 'mult' => 10]], 95, static fn (): ?float => null)[0];
        self::assertSame([100, '0.0273'], [$row['buy'], $row['price']]);
        self::assertEqualsWithDelta(2.73, $row['total_ref'], 1e-9);
    }
}
