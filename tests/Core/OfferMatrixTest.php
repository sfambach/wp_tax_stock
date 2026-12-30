<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\OfferMatrix;
use TaxmodStock\Core\StoredSourcePrice;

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

    /** Stefan 28.12.: what everything costs at one shop alone, with shipping and the EU duty per kind of goods. */
    #[Test]
    public function the_whole_demand_at_one_shop_counts_shipping_and_duty_per_kind(): void
    {
        $lines = [
            ['purchase' => 1, 'quantity' => 10.0, 'kind' => 'Widerstände', 'offers' => [['merchant' => 'LCSC', 'price' => '0.01'], ['merchant' => 'Mouser', 'price' => '0.10']]],
            ['purchase' => 2, 'quantity' => 10.0, 'kind' => 'Widerstände', 'offers' => [['merchant' => 'LCSC', 'price' => '0.01'], ['merchant' => 'Mouser', 'price' => '0.10']]],
            ['purchase' => 3, 'quantity' => 1.0, 'kind' => 'Logik-ICs', 'offers' => [['merchant' => 'LCSC', 'price' => '0.50'], ['merchant' => 'Mouser', 'price' => '0.60']]],
            ['purchase' => 4, 'quantity' => 1.0, 'kind' => 'Stecker', 'offers' => [['merchant' => 'Mouser', 'price' => '2.00']]],
            ['purchase' => 5, 'quantity' => 1.0, 'offers' => []],
        ];
        $m = OfferMatrix::build($lines, ['LCSC' => ['cost' => 5.0, 'customs' => 3.0], 'Mouser' => ['cost' => 20.0, 'free_from' => 50.0]]);

        self::assertSame(4, $m['priced']);
        self::assertSame(3, $m['whole']['LCSC']['count']);
        self::assertEqualsWithDelta(0.70, $m['whole']['LCSC']['goods'], 1e-9);
        // Two kinds of goods (resistors, logic): 2 × 3 €.
        self::assertEqualsWithDelta(6.0, $m['whole']['LCSC']['customs'], 1e-9);
        self::assertEqualsWithDelta(11.70, $m['whole']['LCSC']['total'], 1e-9);
        self::assertEqualsWithDelta(24.60, $m['whole']['Mouser']['total'], 1e-9);
        // Only Mouser has every priced position.
        self::assertSame('Mouser', $m['best']);
    }

    #[Test]
    public function the_fixed_duty_stops_above_the_low_value_limit_and_without_a_rule(): void
    {
        self::assertSame(0.0, OfferMatrix::customsOf(['customs' => 3.0], 150.01, 4));
        self::assertSame(12.0, OfferMatrix::customsOf(['customs' => 3.0], 150.0, 4));
        self::assertSame(0.0, OfferMatrix::customsOf(['cost' => 5.0], 20.0, 4));
        self::assertSame(0.0, OfferMatrix::customsOf(null, 20.0, 4));
        self::assertSame(3.0, OfferMatrix::customsOf(['customs' => 3.0], 1.0, 0));
    }

    /** Live 28.12.: a shop with only the duty entered counts the duty and no shipping. */
    #[Test]
    public function a_duty_without_shipping_counts_the_duty_alone(): void
    {
        $m = OfferMatrix::build([
            ['purchase' => 1, 'quantity' => 1.0, 'kind' => 'Widerstände', 'offers' => [['merchant' => 'LCSC', 'price' => '1']]],
        ], ['LCSC' => ['cost' => null, 'free_from' => null, 'customs' => 3.0]]);

        self::assertSame(0.0, $m['whole']['LCSC']['shipping']);
        self::assertEqualsWithDelta(3.0, $m['whole']['LCSC']['customs'], 1e-9);
        self::assertEqualsWithDelta(4.0, $m['whole']['LCSC']['total'], 1e-9);
        self::assertArrayNotHasKey('shipping', $m['sums']['LCSC']);
        self::assertEqualsWithDelta(3.0, $m['sums']['LCSC']['customs'], 1e-9);
    }

    #[Test]
    public function without_any_shop_having_all_there_is_no_best(): void
    {
        $m = OfferMatrix::build([
            ['purchase' => 1, 'quantity' => 1.0, 'offers' => [['merchant' => 'LCSC', 'price' => '1']]],
            ['purchase' => 2, 'quantity' => 1.0, 'offers' => [['merchant' => 'Mouser', 'price' => '1']]],
        ]);

        self::assertNull($m['best']);
        self::assertSame(2, $m['priced']);
    }

    /** Stefan 28.12. «100 bei TME sind billiger als 50 bei Mouser»: the shop's total is that of what it really sells. */
    #[Test]
    public function the_total_is_that_of_the_quantity_the_shop_sells(): void
    {
        $m = OfferMatrix::build([['purchase' => 1, 'quantity' => 50.0, 'offers' => [
            ['merchant' => 'TME', 'number' => 'CF1/4W-2R7', 'price' => '0.0079', 'min' => 100, 'mult' => 100, 'stock' => 15200, 'better' => ['amount' => 1000, 'total' => 1.06]],
            ['merchant' => 'Mouser', 'number' => '603-X', 'price' => '0.10', 'stock' => 900],
        ]]]);

        self::assertSame([100.0, true, 100, 100], [$m['rows'][1]['TME']['buy'], $m['rows'][1]['TME']['more'], $m['rows'][1]['TME']['min'], $m['rows'][1]['TME']['mult']]);
        self::assertEqualsWithDelta(0.79, $m['rows'][1]['TME']['total'], 1e-9);
        self::assertSame(['amount' => 1000, 'total' => 1.06], $m['rows'][1]['TME']['better']);
        self::assertSame([50.0, false], [$m['rows'][1]['Mouser']['buy'], $m['rows'][1]['Mouser']['more']]);
        self::assertSame('TME', $m['pick'][1]);
    }

    /**
     * Koordinator 28.12. (cost price with tax), Prüftor 28.12. (no rule by name): a net offer gets the VAT on top — as the offer
     * says, else as ticked at the shop; a stored price is kept with tax and gets none; a shop name alone decides nothing.
     */
    #[Test]
    public function a_net_price_is_compared_with_its_vat(): void
    {
        $m = OfferMatrix::build([['purchase' => 1, 'quantity' => 10.0, 'offers' => [
            ['merchant' => 'Mouser', 'number' => 'M', 'price' => '0.10', 'stock' => 99, 'net' => true],
            ['merchant' => 'Farnell', 'number' => 'F', 'price' => '0.10', 'stock' => 99, 'net' => false],
            ['merchant' => 'Reichelt', 'number' => 'R', 'price' => '0.10', 'stock' => 99],
            ['merchant' => 'DigiKey', 'number' => 'D', 'price' => '0.10', 'stock' => 99],
            ['merchant' => 'TME', 'number' => 'T', 'price' => '0.10', 'stock' => 99, 'net' => true, StoredSourcePrice::MARK => true],
        ]]], ['Farnell' => ['cost' => null, 'net' => true], 'Reichelt' => ['cost' => null, 'net' => true]], 0.19);

        self::assertEqualsWithDelta(1.19, $m['rows'][1]['Mouser']['total'], 1e-9);
        self::assertEqualsWithDelta(0.119, $m['rows'][1]['Mouser']['price'], 1e-9);
        self::assertEqualsWithDelta(1.00, $m['rows'][1]['Farnell']['total'], 1e-9);
        self::assertEqualsWithDelta(1.19, $m['rows'][1]['Reichelt']['total'], 1e-9);
        self::assertEqualsWithDelta(1.00, $m['rows'][1]['DigiKey']['total'], 1e-9);
        self::assertEqualsWithDelta(1.00, $m['rows'][1]['TME']['total'], 1e-9);
    }

    #[Test]
    public function a_proposal_of_the_same_value_is_shown_but_never_preselected(): void
    {
        $m = OfferMatrix::build([
            ['purchase' => 1, 'quantity' => 50.0, 'offers' => [
                ['merchant' => 'TME', 'number' => 'CF1/4W-15K', 'price' => '0.0092', 'min' => 100, 'mult' => 100, 'value' => true, 'open' => ['power']],
                ['merchant' => 'Mouser', 'number' => '603-MFR', 'price' => '0.05'],
            ]],
            ['purchase' => 2, 'quantity' => 10.0, 'offers' => [
                ['merchant' => 'TME', 'number' => 'CF1/4W-22K', 'price' => '0.0092', 'value' => true],
            ]],
        ]);

        self::assertTrue($m['rows'][1]['TME']['value']);
        self::assertSame(['power'], $m['rows'][1]['TME']['open']);
        self::assertEqualsWithDelta(100.0, $m['rows'][1]['TME']['buy'], 1e-9);
        self::assertSame([1 => 'Mouser'], $m['pick']);
    }
}
