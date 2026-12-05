<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\CartFile;

final class CartFileTest extends TestCase
{
    private const ROWS = [
        ['number' => 'C1234', 'quantity' => 10.0, 'label' => 'Widerstand 10k'],
        ['number' => '', 'quantity' => 2.0, 'label' => 'Ohne Nummer'],
        ['number' => 'SL 2X32G 2,00', 'quantity' => 2.4, 'label' => 'Stiftleiste, 2×32'],
    ];

    #[Test]
    public function without_a_pattern_the_lines_read_number_and_quantity(): void
    {
        $cart = CartFile::build('', '', self::ROWS);

        self::assertSame(['C1234 10', 'SL 2X32G 2,00 3'], $cart->lines);
        self::assertSame(['Ohne Nummer'], $cart->missing);
    }

    #[Test]
    public function the_firms_head_and_pattern_make_the_file(): void
    {
        $cart = CartFile::build('LCSC Part Number,Quantity', '{nr},{menge}', self::ROWS);

        self::assertSame("LCSC Part Number,Quantity\r\nC1234,10\r\n\"SL 2X32G 2,00\",3\r\n", $cart->text());
    }

    #[Test]
    public function a_value_is_quoted_only_where_it_holds_the_separator(): void
    {
        self::assertSame(['C1234;10', 'SL 2X32G 2,00;3'], CartFile::build('', '{nr};{menge}', self::ROWS)->lines);
        self::assertSame(['10,C1234,Widerstand 10k', '3,"SL 2X32G 2,00","Stiftleiste, 2×32"'], CartFile::build('', '{menge},{nr},{bezeichnung}', self::ROWS)->lines);
    }

    #[Test]
    public function a_typed_tab_stands_for_a_tab_and_protected_spaces_are_trimmed(): void
    {
        self::assertSame(["C1234\t10"], CartFile::build("\u{00A0}", '{nr}\t{menge}', [self::ROWS[0]])->lines);
        self::assertSame("\t", CartFile::separator("{nr}\t{menge}"));
        self::assertSame('', CartFile::separator('{nr} {menge}'));
    }

    #[Test]
    public function the_file_name_is_safe(): void
    {
        self::assertSame('warenkorb-lcsc-electronics-20261205.csv', CartFile::fileName('LCSC Electronics', '2026-12-05'));
        self::assertSame('warenkorb-20261205.csv', CartFile::fileName('', '2026-12-05'));
    }

    #[Test]
    public function reichelts_own_export_reads_back_with_its_pattern(): void
    {
        $file = "\u{FEFF}\"RASP PI PICO W\";\"10\";\"\"\n\"METALL 10,0K\";\"100\";\"\"\n\"RASP PI PICO W\";\"2\";\"\"\n\n";
        $read = CartFile::parse('', '"{nr}";"{menge}";""', $file);

        self::assertSame([['number' => 'RASP PI PICO W', 'quantity' => '12'], ['number' => 'METALL 10,0K', 'quantity' => '100']], $read['rows']);
        self::assertSame([], $read['unread']);
    }

    #[Test]
    public function a_head_line_is_left_out_and_a_broken_line_named(): void
    {
        $read = CartFile::parse('LCSC Part Number,Quantity', '{nr},{menge}', "LCSC Part Number,Quantity\r\nC1234,10\r\nC99,x\r\n");

        self::assertSame([['number' => 'C1234', 'quantity' => '10']], $read['rows']);
        self::assertSame(['C99,x'], $read['unread']);
        self::assertSame([['number' => 'C1', 'quantity' => '3']], CartFile::parse('', '{nr},{menge}', "Part,Qty\nC1,3")['rows']);
    }

    #[Test]
    public function a_quoted_pattern_writes_what_the_shop_exports(): void
    {
        self::assertSame(['"C1234";"10";""', '"SL 2X32G 2,00";"3";""'], CartFile::build('', '"{nr}";"{menge}";""', self::ROWS)->lines);
    }
}
