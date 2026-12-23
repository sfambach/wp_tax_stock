<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\OfferMatrix;

final class OfferMatrixTest extends TestCase
{
    #[Test]
    public function each_row_starts_with_the_cheapest_shop_that_has_it_in_stock(): void
    {
        $m = OfferMatrix::build([
            ['purchase' => 1, 'quantity' => 2.0, 'offers' => [
                ['merchant' => 'Mouser', 'number' => 'M1', 'price' => '1.04', 'stock' => 5400],
                ['merchant' => 'LCSC', 'number' => 'C1', 'price' => '0.62', 'stock' => 12000],
            ]],
            ['purchase' => 2, 'quantity' => 1.0, 'offers' => [
                ['merchant' => 'LCSC', 'number' => 'C2', 'price' => '0.48', 'stock' => 0],
                ['merchant' => 'Conrad', 'number' => 'K2', 'price' => '1.29'],
            ]],
            ['purchase' => 3, 'quantity' => 1.0, 'offers' => []],
        ]);

        self::assertSame(['Conrad', 'LCSC', 'Mouser'], $m['shops']);
        self::assertSame([1 => 'LCSC', 2 => 'Conrad'], $m['pick']);
        self::assertTrue($m['rows'][2]['LCSC']['short']);
        self::assertEqualsWithDelta(1.24, $m['sums']['LCSC']['total'], 1e-9);
        self::assertSame([], $m['rows'][3]);
    }

    /** Stage 1.3, Frage 3 (provisional): the shipping is weighed — a lone cheap line goes where the rest is. */
    #[Test]
    public function with_shipping_known_a_lone_line_goes_to_the_shop_the_rest_is_bought_at(): void
    {
        $lines = [
            ['purchase' => 1, 'quantity' => 1.0, 'offers' => [['merchant' => 'LCSC', 'price' => '5.00'], ['merchant' => 'Mouser', 'price' => '4.00']]],
            ['purchase' => 2, 'quantity' => 1.0, 'offers' => [['merchant' => 'LCSC', 'price' => '1.00'], ['merchant' => 'Mouser', 'price' => '1.20']]],
            ['purchase' => 3, 'quantity' => 1.0, 'offers' => [['merchant' => 'LCSC', 'price' => '2.00']]],
        ];

        self::assertSame([1 => 'Mouser', 2 => 'LCSC', 3 => 'LCSC'], OfferMatrix::build($lines)['pick']);

        $m = OfferMatrix::build($lines, ['Mouser' => ['cost' => 20.0, 'free_from' => 50.0], 'LCSC' => ['cost' => 3.0]]);
        self::assertSame([1 => 'LCSC', 2 => 'LCSC', 3 => 'LCSC'], $m['pick']);
        self::assertEqualsWithDelta(8.0, $m['sums']['LCSC']['total'], 1e-9);
        self::assertEqualsWithDelta(3.0, $m['sums']['LCSC']['shipping'], 1e-9);

        // Free shipping from a goods value keeps the line where it is cheapest.
        self::assertSame('Mouser', OfferMatrix::build($lines, ['Mouser' => ['cost' => 20.0, 'free_from' => 1.0], 'LCSC' => ['cost' => 3.0]])['pick'][1]);
    }

    #[Test]
    public function a_cell_keeps_the_shops_page_of_its_offer(): void
    {
        $m = OfferMatrix::build([['purchase' => 1, 'quantity' => 1.0, 'offers' => [
            ['merchant' => 'AliExpress', 'number' => '1005006804400237', 'price' => '2.39', 'url' => 'https://de.aliexpress.com/item/1005006804400237.html'],
            ['merchant' => 'Mouser', 'number' => 'M1', 'price' => '3.10', 'url' => 'javascript:alert(1)'],
        ]]]);

        self::assertSame('https://de.aliexpress.com/item/1005006804400237.html', $m['rows'][1]['AliExpress']['url']);
        self::assertArrayNotHasKey('url', $m['rows'][1]['Mouser']);
    }
}
