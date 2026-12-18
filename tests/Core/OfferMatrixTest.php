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
