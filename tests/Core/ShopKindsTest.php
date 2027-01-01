<?php

declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\ShopKinds;

final class ShopKindsTest extends TestCase
{
    private const BOARDS   = [50 => true];
    private const STANDARD = [1, 2];
    private const MAKERS   = [9];

    #[Test]
    public function bare_boards_start_with_the_board_makers_parts_with_the_standard_shops(): void
    {
        self::assertSame([9], ShopKinds::shopsFor([50], self::BOARDS, self::STANDARD, self::MAKERS), 'Stefan 01.01.2027');
        self::assertSame([1, 2], ShopKinds::shopsFor([60], self::BOARDS, self::STANDARD, self::MAKERS));
        self::assertSame([1, 2, 9], ShopKinds::shopsFor([50, 60], self::BOARDS, self::STANDARD, self::MAKERS), 'both kinds: both');
        self::assertSame([1, 2], ShopKinds::shopsFor([], self::BOARDS, self::STANDARD, self::MAKERS), 'nothing known: the standard shops');
        self::assertSame([1, 2], ShopKinds::shopsFor([50], self::BOARDS, self::STANDARD, []), 'no board makers: the standard shops');
    }

    #[Test]
    public function a_board_maker_is_not_searched_for_parts_nor_a_shop_for_boards(): void
    {
        self::assertTrue(ShopKinds::asks(9, 50, self::BOARDS, self::STANDARD, self::MAKERS));
        self::assertFalse(ShopKinds::asks(1, 50, self::BOARDS, self::STANDARD, self::MAKERS));
        self::assertFalse(ShopKinds::asks(7, 50, self::BOARDS, self::STANDARD, self::MAKERS), 'a shop added by hand is no board maker');
        self::assertTrue(ShopKinds::asks(1, 60, self::BOARDS, self::STANDARD, self::MAKERS));
        self::assertTrue(ShopKinds::asks(7, 60, self::BOARDS, self::STANDARD, self::MAKERS));
        self::assertFalse(ShopKinds::asks(9, 60, self::BOARDS, self::STANDARD, self::MAKERS));
        self::assertTrue(ShopKinds::asks(9, 60, self::BOARDS, [9], self::MAKERS), 'a board maker that is a standard shop too is asked for parts');
    }

    #[Test]
    public function known_board_makers_are_found_by_name(): void
    {
        $firms = [3 => 'Mouser', 4 => 'JLCPCB', 5 => 'PCBWay', 6 => 'Aisler B.V.', 7 => 'JLC-Fremd', 8 => 'OSH Park'];

        self::assertSame([4, 5, 6, 8], ShopKinds::boardMakersByName($firms, ['jlcpcb', 'pcbway', 'aisler', 'osh park']));
    }
}
