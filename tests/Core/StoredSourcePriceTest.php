<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\OfferMatrix;
use TaxmodStock\Core\StoredSourcePrice;

/** Stefan 16.12.: the latest price at a «Bezugsquelle» — written on a shop's answer and a receipt, shown in the demand. */
final class StoredSourcePriceTest extends TestCase
{
    private const PRICE = ['fields' => ['source_price' => 900, 'source_price_quantity' => 901, 'source_price_date' => 902]];

    #[Test]
    public function a_price_goes_into_a_new_money_part_with_the_sites_currency_its_quantity_and_day(): void
    {
        $change = StoredSourcePrice::change(Fixture::with(self::PRICE), 55, '0.1234', false, '10', '2026-12-16');

        self::assertSame(['op' => 'set_values', 'record' => '55', 'values' => [
            '900' => ['neu' => ['125' => '0.1234', '126' => '208']],
            '901' => '10',
            '902' => '2026-12-16',
        ]], $change);
    }

    #[Test]
    public function a_held_price_is_overwritten_in_its_part(): void
    {
        $change = StoredSourcePrice::change(Fixture::with(self::PRICE), 55, '0.2', true, ['0' => ['7' => '25']], '2026-12-16');

        self::assertSame(['0' => ['125' => '0.2', '126' => '208']], $change['values']['900']);
        self::assertSame(['0' => ['7' => '25']], $change['values']['901']);
    }

    #[Test]
    public function a_newer_price_is_never_hidden_by_an_older_one_and_an_equal_one_is_not_written_again(): void
    {
        $held = ['price' => 0.5, 'quantity' => 10.0, 'date' => '2026-12-16'];

        self::assertTrue(StoredSourcePrice::changes(null, 0.5, 10.0, '2026-12-16'));
        self::assertFalse(StoredSourcePrice::changes($held, 0.5, 10.0, '2026-12-16'));
        self::assertTrue(StoredSourcePrice::changes($held, 0.4, 10.0, '2026-12-16'));
        self::assertTrue(StoredSourcePrice::changes($held, 0.5, 10.0, '2026-12-17'));
        self::assertFalse(StoredSourcePrice::changes($held, 0.3, 10.0, '2026-11-01'));
    }

    #[Test]
    public function a_stored_price_stands_only_where_its_shop_has_not_answered_and_the_newest_wins(): void
    {
        $offers = StoredSourcePrice::offers([['merchant' => 'Mouser', 'number' => 'M-1', 'price' => '0.3']], [
            ['merchant' => 'mouser', 'number' => 'M-1', 'price' => 0.9, 'quantity' => 1.0, 'date' => '2026-12-01'],
            ['merchant' => 'DigiKey', 'number' => 'D-1', 'price' => 0.4, 'quantity' => 1.0, 'date' => '2026-11-01'],
            ['merchant' => 'DigiKey', 'number' => 'D-2', 'price' => 0.5, 'quantity' => 100.0, 'date' => '2026-12-10'],
        ]);

        self::assertCount(2, $offers);
        self::assertSame(['merchant' => 'DigiKey', 'number' => 'D-2', 'price' => '0.5', 'currency' => 'EUR', 'min' => 100, 'description' => 'Gespeichert 10.12.2026', 'date' => '2026-12-10', 'stored' => true], $offers[1]);
        self::assertTrue(StoredSourcePrice::isStored($offers[1]));
        self::assertFalse(StoredSourcePrice::isStored($offers[0]));
    }

    #[Test]
    public function the_comparison_marks_a_stored_price_with_its_day(): void
    {
        $matrix = OfferMatrix::build([['purchase' => 1, 'quantity' => 2.0, 'offers' => StoredSourcePrice::offers([], [
            ['merchant' => 'TME', 'number' => 'T-1', 'price' => 0.25, 'quantity' => null, 'date' => '2026-12-16'],
        ])]]);

        self::assertTrue($matrix['rows'][1]['TME']['stored']);
        self::assertSame('Gespeichert 16.12.2026', $matrix['rows'][1]['TME']['note']);
        self::assertSame(0.5, $matrix['rows'][1]['TME']['total']);
    }
}
