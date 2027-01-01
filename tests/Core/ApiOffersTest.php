<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\ApiOffers;

final class ApiOffersTest extends TestCase
{
    private static function euro(): \Closure
    {
        return static fn (string $currency): ?float => $currency === 'USD' ? 1.1 : null;
    }

    #[Test]
    public function the_part_in_stock_beats_a_cheaper_one_the_shop_cannot_deliver(): void
    {
        $offers = [
            ['merchant' => 'Mouser', 'number' => '512-BC547BTA', 'maker_number' => 'BC547BTA', 'stock' => 0, 'currency' => 'EUR', 'breaks' => [[1, '0.05']]],
            ['merchant' => 'Mouser', 'number' => '637-BC547BTA', 'maker_number' => 'BC547BTA', 'stock' => 900, 'currency' => 'EUR', 'breaks' => [[1, '0.12'], [10, '0.08']]],
            ['merchant' => 'Farnell', 'number' => '123', 'maker_number' => 'BC547BTA', 'stock' => 5, 'currency' => 'EUR', 'breaks' => [[1, '0.01']]],
        ];

        $row = ApiOffers::best($offers, 'Mouser Electronics', 'bc547bta', 10, self::euro());

        self::assertSame('637-BC547BTA', $row['number'] ?? null);
        self::assertSame(0.08, $row['price']);
        self::assertSame(900, $row['stock']);
        self::assertSame('10', $row['quantity']);
    }

    #[Test]
    public function only_the_exact_number_counts_and_a_read_cart_is_no_answer(): void
    {
        $offers = [
            ['merchant' => 'Mouser', 'number' => '512-BC547C', 'maker_number' => 'BC547C', 'stock' => 10, 'breaks' => [[1, '0.10']]],
            ['merchant' => 'Mouser', 'number' => 'X1', 'maker_number' => 'BC547B', 'stock' => 10, 'price' => '0.01'],
        ];

        self::assertNull(ApiOffers::best($offers, 'Mouser', 'BC547B', 1, self::euro()));
    }

    /** Prüftor 28.12.: the shop module's `net` goes along with the row, so the price is kept with tax; without it nothing is said. */
    #[Test]
    public function the_modules_net_goes_along(): void
    {
        $offer = ['merchant' => 'TME', 'number' => 'T', 'maker_number' => 'M', 'stock' => 3, 'currency' => 'EUR', 'breaks' => [[1, '1']]];

        self::assertTrue(ApiOffers::best([$offer + ['net' => true]], 'TME', 'M', 1, self::euro())['net'] ?? null);
        self::assertArrayNotHasKey('net', (array) ApiOffers::best([$offer], 'TME', 'M', 1, self::euro()));
        self::assertFalse(\TaxmodStock\Core\CartOffers::remember([], 'TME', [['number' => 'T', 'price' => '1', 'net' => false]], '28.12.2026', 0)['tme|' . \TaxmodStock\Core\SourcePack::key('T')]['net'] ?? null);
    }

    #[Test]
    public function a_foreign_currency_is_kept_in_euro(): void
    {
        $offers = [['merchant' => 'Mouser', 'number' => 'N', 'maker_number' => 'M', 'stock' => 3, 'currency' => 'USD', 'breaks' => [[1, '1.10']]]];

        self::assertSame(1.0, ApiOffers::best($offers, 'Mouser', 'M', 1, self::euro())['price'] ?? null);
        self::assertNull(ApiOffers::best([['merchant' => 'Mouser', 'number' => 'N', 'maker_number' => 'M', 'currency' => 'GBP', 'breaks' => [[1, '1']]]], 'Mouser', 'M', 1, self::euro()));
    }

    #[Test]
    public function a_firm_name_that_begins_with_the_merchant_is_that_shop(): void
    {
        self::assertTrue(ApiOffers::sameShop('Mouser Electronics', 'Mouser'));
        self::assertTrue(ApiOffers::sameShop('TME', 'tme'));
        self::assertFalse(ApiOffers::sameShop('Mousertronic', 'Mouser'));
        self::assertFalse(ApiOffers::sameShop('Mouser', ''));
        // Prüftor 30.12.: the live firms' names.
        self::assertTrue(ApiOffers::sameShop('Digi-Key Electronics', 'DigiKey'));
        self::assertTrue(ApiOffers::sameShop('Farnell (element14)', 'Farnell'));
        self::assertTrue(ApiOffers::sameShop('TME Germany', 'TME'));
        self::assertTrue(ApiOffers::sameShop('LCSC Electronics', 'LCSC'));
        self::assertFalse(ApiOffers::sameShop('TME Germany', 'Mouser'));
    }

    public function testShopIsAssignedToItsFirmByAFixedTableNotBySimilarNames(): void
    {
        $firms = [11 => 'Mouser Electronics', 12 => 'LCSC Electronics', 13 => 'Reichelt Elektronik', 14 => 'AliExpress'];

        self::assertSame(11, ApiOffers::firmOf($firms, 'Mouser', ApiOffers::SHOP_FIRMS));
        self::assertSame(12, ApiOffers::firmOf($firms, 'LCSC', ApiOffers::SHOP_FIRMS));
        self::assertSame(13, ApiOffers::firmOf($firms, 'reichelt', ApiOffers::SHOP_FIRMS));
        self::assertSame(14, ApiOffers::firmOf($firms, 'AliExpress', ApiOffers::SHOP_FIRMS), 'the same name needs no assignment');
        self::assertNull(ApiOffers::firmOf($firms, 'Mous', ApiOffers::SHOP_FIRMS), 'no guess by a beginning');
        self::assertNull(ApiOffers::firmOf([12 => 'LCSC Electronics'], 'Mouser', ApiOffers::SHOP_FIRMS), 'an assigned firm not in the register');
        self::assertNull(ApiOffers::firmOf($firms, '', ApiOffers::SHOP_FIRMS));
    }

    /** Stefan 28.12.: TME sells 2R7 in 100s — 100 are bought, and a cheaper higher break is named as a hint. */
    #[Test]
    public function minimum_steps_and_a_cheaper_higher_break_go_along(): void
    {
        $offers = [['merchant' => 'TME', 'number' => 'CF1/4W-2R7', 'stock' => 15200, 'currency' => 'EUR', 'min' => 100, 'mult' => 100,
            'breaks' => [[100, '0.00785'], [500, '0.00539'], [1000, '0.0006']]]];

        $row = ApiOffers::best($offers, 'TME Germany', 'CF1/4W-2R7', 50, self::euro());

        self::assertSame(['100', 100, 100, 0.0079], [$row['quantity'] ?? null, $row['min'] ?? null, $row['mult'] ?? null, $row['price'] ?? null]);
        self::assertSame(['amount' => 1000, 'total' => 0.6], $row['better'] ?? null);
        self::assertArrayNotHasKey('better', ApiOffers::best([['merchant' => 'TME', 'number' => 'X', 'stock' => 9, 'currency' => 'EUR', 'breaks' => [[1, '0.10'], [10, '0.09']]]], 'TME', 'X', 5, self::euro()) ?? []);
    }

    public function test_part_offer_takes_only_the_chosen_shop_and_the_datasheet_of_mouser(): void
    {
        $offers = [
            ['merchant' => 'Farnell', 'number' => 'F-1', 'maker_number' => 'CL31B473KBHNNNE', 'datasheet' => 'https://farnell.example/ds.pdf'],
            ['merchant' => 'TME', 'number' => 'CL31B473KBHNNNE', 'maker_number' => 'CL31B473KBHNNNE', 'datasheet' => ''],
            ['merchant' => 'Mouser', 'number' => '187-CL31B473KBHNNNE', 'maker_number' => 'CL31B473KBHNNNE', 'datasheet' => 'https://mouser.example/ds.pdf', 'image' => 'https://mouser.example/p.jpg'],
        ];

        $offer = ApiOffers::partOffer($offers, 'CL31B473KBHNNNE', 'TME Transfer Multisort Elektronik', ['Mouser Electronics']);

        self::assertSame('TME', $offer['merchant']);
        self::assertSame('https://mouser.example/ds.pdf', $offer['datasheet']);
        self::assertSame('https://mouser.example/p.jpg', $offer['image']);
    }

    public function test_without_a_preferred_shop_the_first_other_offer_gives_the_datasheet(): void
    {
        $offers = [['merchant' => 'TME', 'number' => 'X1', 'maker_number' => 'X1'], ['merchant' => 'Farnell', 'number' => 'F', 'maker_number' => 'X1', 'datasheet' => 'https://f/ds.pdf'],
            ['merchant' => 'Mouser', 'number' => 'M', 'maker_number' => 'X1', 'datasheet' => 'https://m/ds.pdf']];

        self::assertSame('https://f/ds.pdf', ApiOffers::partOffer($offers, 'X1', 'TME')['datasheet']);
    }

    public function test_part_offer_keeps_its_own_datasheet_and_finds_nothing_for_another_shop(): void
    {
        $offers = [['merchant' => 'Mouser', 'number' => 'M-1', 'maker_number' => 'X1', 'datasheet' => 'https://m/ds.pdf'],
            ['merchant' => 'Farnell', 'number' => 'X1', 'maker_number' => 'X1', 'datasheet' => 'https://f/ds.pdf']];

        self::assertSame('https://f/ds.pdf', ApiOffers::partOffer($offers, 'X1', 'Farnell')['datasheet']);
        self::assertNull(ApiOffers::partOffer($offers, 'X1', 'DigiKey'));
    }

    public function test_the_shops_own_number_wins_over_a_maker_number_of_the_same_shop(): void
    {
        $offers = [['merchant' => 'Mouser', 'number' => '709-IRM20-5', 'maker_number' => 'IRM-20-5'], ['merchant' => 'Mouser', 'number' => 'IRM-20-5', 'maker_number' => 'IRM-20-5']];

        self::assertSame('IRM-20-5', ApiOffers::partOffer($offers, 'IRM-20-5', 'Mouser Electronics')['number']);
        self::assertSame('709-IRM20-5', ApiOffers::partOffer($offers, '709-IRM20-5', 'Mouser Electronics')['number']);
    }
}
