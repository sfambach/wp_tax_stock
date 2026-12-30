<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\CartOffers;

final class CartOffersTest extends TestCase
{
    #[Test]
    public function a_read_cart_answers_by_shop_or_maker_number_until_it_runs_out(): void
    {
        $kept = CartOffers::remember([], 'Conrad', [
            ['number' => '7654321-62', 'quantity' => '3', 'maker' => '6N138', 'price' => 1.29, 'stock' => 40],
            ['number' => 'OHNE-PREIS', 'quantity' => '1', 'price' => null],
        ], '10.12.2026', 1000);

        self::assertCount(1, $kept);
        $found = CartOffers::find($kept, '6n138', 1001);
        self::assertSame('Conrad', $found[0]['merchant']);
        self::assertSame('1.29', $found[0]['price']);
        self::assertSame(40, $found[0]['stock']);
        self::assertArrayNotHasKey('until', $found[0]);
        self::assertSame($found, CartOffers::find($kept, ' 7654321-62 ', 1001));
        self::assertSame([], CartOffers::find($kept, '6N138', 1000 + CartOffers::DAYS * 86400));
        self::assertSame([], CartOffers::remember($kept, 'Mouser', [], 'x', 1000 + CartOffers::DAYS * 86400));
    }

    #[Test]
    public function an_assigned_offer_keeps_its_page_on_the_shop(): void
    {
        $kept = CartOffers::remember([], 'AliExpress', [['number' => '1005006804400237', 'quantity' => '1', 'price' => 2.39, 'url' => 'https://de.aliexpress.com/item/1005006804400237.html']], 'd', 0, 'Auswahl');
        $kept = CartOffers::remember($kept, 'Mouser', [['number' => 'M1', 'quantity' => '1', 'price' => 1.0, 'url' => 'ftp://x']], 'd', 0);

        self::assertSame('https://de.aliexpress.com/item/1005006804400237.html', CartOffers::find($kept, '1005006804400237', 1)[0]['url']);
        self::assertArrayNotHasKey('url', CartOffers::find($kept, 'M1', 1)[0]);
    }

    #[Test]
    public function the_same_shop_and_number_replaces_the_older_price(): void
    {
        $kept = CartOffers::remember([], 'Mouser', [['number' => 'A1', 'quantity' => '1', 'price' => 2.0]], 'd1', 0);
        $kept = CartOffers::remember($kept, 'Mouser', [['number' => 'a1', 'quantity' => '1', 'price' => 1.5]], 'd2', 0);

        self::assertSame(['1.5'], array_column(CartOffers::find($kept, 'A1', 1), 'price'));
    }

    #[Test]
    public function a_shop_taken_off_forgets_its_prices_and_keeps_the_others(): void
    {
        $kept = CartOffers::remember([], 'Mouser', [['number' => 'A1', 'quantity' => '1', 'price' => 1.5]], '10.12.2026', 1000);
        $kept = CartOffers::remember($kept, 'LCSC', [['number' => 'A1', 'quantity' => '1', 'price' => 0.5]], '10.12.2026', 1000);
        $left = CartOffers::forget($kept, 'mouser', ['a1']);

        self::assertSame(['LCSC'], array_column(CartOffers::find($left, 'A1', 1000), 'merchant'));
    }

    #[Test]
    public function a_resistor_of_the_same_value_is_kept_for_its_material_only(): void
    {
        $kept = CartOffers::remember([], 'TME', [['number' => 'CF1/4W-15K', 'quantity' => '100', 'price' => 0.0092, 'thing' => 48151, 'value' => true, 'open' => ['power']]], '30.12.2026', 1000, 'Gleicher Wert');

        $mine = CartOffers::ofThing($kept, 48151, 1000);
        self::assertCount(1, $mine);
        self::assertTrue($mine[0]['value']);
        self::assertSame(['power'], $mine[0]['open']);
        self::assertSame([], CartOffers::ofThing($kept, 48139, 1000));
        // Found by its number it is that number's offer, no proposal.
        self::assertArrayNotHasKey('value', CartOffers::find($kept, 'CF1/4W-15K', 1000)[0]);
    }
}
