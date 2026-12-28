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
        self::assertSame(['10,C1234,Widerstand 10k', '2,,Ohne Nummer', '3,"SL 2X32G 2,00","Stiftleiste, 2×32"'], CartFile::build('', '{menge},{nr},{bezeichnung}', self::ROWS)->lines);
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

        self::assertSame([['number' => 'RASP PI PICO W', 'quantity' => '12', 'ref' => null, 'maker' => '', 'price' => null, 'stock' => null], ['number' => 'METALL 10,0K', 'quantity' => '100', 'ref' => null, 'maker' => '', 'price' => null, 'stock' => null]], $read['rows']);
        self::assertSame([], $read['unread']);
    }

    #[Test]
    public function a_head_line_is_left_out_and_a_broken_line_named(): void
    {
        $read = CartFile::parse('LCSC Part Number,Quantity', '{nr},{menge}', "LCSC Part Number,Quantity\r\nC1234,10\r\nC99,x\r\n");

        self::assertSame([['number' => 'C1234', 'quantity' => '10', 'ref' => null, 'maker' => '', 'price' => null, 'stock' => null]], $read['rows']);
        self::assertSame(['C99,x'], $read['unread']);
        self::assertSame([['number' => 'C1', 'quantity' => '3', 'ref' => null, 'maker' => '', 'price' => null, 'stock' => null]], CartFile::parse('', '{nr},{menge}', "Part,Qty\nC1,3")['rows']);
    }

    #[Test]
    public function a_quoted_pattern_writes_what_the_shop_exports(): void
    {
        self::assertSame(['"C1234";"10";""', '"SL 2X32G 2,00";"3";""'], CartFile::build('', '"{nr}";"{menge}";""', self::ROWS)->lines);
    }

    #[Test]
    public function without_the_suppliers_number_the_makers_number_stands_in(): void
    {
        $rows = [
            ['number' => '291-10K-RC', 'quantity' => 50.0, 'label' => '10 kΩ', 'maker' => 'MFR-25FBF52-10K'],
            ['number' => '', 'quantity' => 1.0, 'label' => 'MCP23009', 'maker' => 'MCP23009-E/SO'],
            ['number' => '', 'quantity' => 1.0, 'label' => 'Ohne alles', 'maker' => ''],
        ];

        $own = CartFile::build('Mouser Part Number,Manufacturer Part Number,Quantity', '{nr},{hnr},{menge}', $rows);
        self::assertSame(['Mouser Part Number,Manufacturer Part Number,Quantity', '291-10K-RC,MFR-25FBF52-10K,50', ',MCP23009-E/SO,1'], $own->lines);
        self::assertSame(['Ohne alles'], $own->missing);
        self::assertSame([], $own->byMaker);

        $inPlace = CartFile::build('LCSC Part Number,Quantity', '{nr},{menge}', $rows);
        self::assertSame(['LCSC Part Number,Quantity', '291-10K-RC,50', 'MCP23009-E/SO,1'], $inPlace->lines);
        self::assertSame(['Ohne alles'], $inPlace->missing);
        self::assertSame(['MCP23009'], $inPlace->byMaker);
    }

    #[Test]
    public function with_a_description_column_a_position_without_number_goes_in_by_its_label(): void
    {
        $cart = CartFile::build('Quantity,LCSC Part Number,Manufacturer Part Number,Description', '{menge},{nr},{hnr},{bezeichnung}', self::ROWS);

        self::assertSame(['Quantity,LCSC Part Number,Manufacturer Part Number,Description', '10,C1234,,Widerstand 10k', '2,,,Ohne Nummer', '3,"SL 2X32G 2,00",,"Stiftleiste, 2×32"'], $cart->lines);
        self::assertSame([], $cart->missing);
    }

    #[Test]
    public function described_only_every_position_goes_in_by_its_label_and_no_number(): void
    {
        $cart = CartFile::build('', '{menge},{nr},{hnr},{bezeichnung}', [['number' => 'C1234', 'quantity' => 1.0, 'label' => 'Elko 47 µF radial RM 5', 'maker' => 'UVR1H470MED']], true);

        self::assertSame(['1,,,Elko 47 µF radial RM 5'], $cart->lines);
        self::assertTrue(CartFile::describes('{menge},{bezeichnung}'));
        self::assertFalse(CartFile::describes('{nr},{menge}'));
    }

    #[Test]
    public function without_a_description_column_a_position_without_number_still_stays_out(): void
    {
        self::assertSame(['Ohne Nummer'], CartFile::build('', '{nr},{menge}', self::ROWS)->missing);
        self::assertSame('warenkorb-lcsc-electronics-typ-20261209.csv', CartFile::fileName('LCSC Electronics', '2026-12-09', 'typ'));
    }

    #[Test]
    public function the_materials_mark_goes_out_and_comes_back_with_the_shops_price(): void
    {
        $head    = '"Quantity","Conrad Article-Nr.","Product Note","Description","Unit Price","Total Price"';
        $pattern = '"{menge}","{nr}","{ref}","{bezeichnung}","{preis}",""';
        $cart    = CartFile::build($head, $pattern, [['number' => '1234567-62', 'quantity' => 3.0, 'label' => '6N138', 'ref' => 'M-131446']]);

        self::assertSame([$head, '"3","1234567-62","M-131446","6N138","",""'], $cart->lines);

        $back = CartFile::parse($head, $pattern, $head . "\r\n" . '"3","7654321-62","Notiz M-131446","Optokoppler 6N138","1.29","3.87"' . "\r\n");
        self::assertSame([['number' => '7654321-62', 'quantity' => '3', 'ref' => 131446, 'maker' => '', 'price' => 1.29, 'stock' => null]], $back['rows']);
        self::assertSame(1200, CartFile::parse('', '{nr},{menge},{lager}', "C1,1,1.200 St.")['rows'][0]['stock']);
        self::assertNull(CartFile::parse('', '{nr},{menge},{ref}', 'C1,1,XM-12')['rows'][0]['ref']);
        self::assertSame(77, CartFile::parse('', '{nr},{menge},{ref}', 'C1,1,77')['rows'][0]['ref']);
        // Review 10.12.: the first digits of a description are no mark.
        self::assertNull(CartFile::parse('', '{nr},{menge},{ref}', 'C1,1,10k 0805 Widerstand')['rows'][0]['ref']);
        self::assertNull(CartFile::parse('', '{nr},{menge},{ref}', 'C1,1,74HC245 SOIC')['rows'][0]['ref']);
    }

    /** Live 28.12. (TME Quick Buy found none of the maker numbers): «{nr!}» takes the supplier's own numbers alone. */
    #[Test]
    public function a_shop_reading_only_its_own_numbers_gets_no_other(): void
    {
        $cart = CartFile::build('', '{nr!};{menge}', [
            ['number' => 'CF1/4W-2R7', 'quantity' => 100.0, 'label' => '2,7 Ω', 'own' => true],
            ['number' => 'MFR-25FTE52-10K', 'quantity' => 50.0, 'label' => '10 kΩ', 'own' => false],
            ['number' => '', 'quantity' => 50.0, 'label' => '4 Ω', 'maker' => 'RX24-4R'],
        ]);

        self::assertSame(['CF1/4W-2R7;100'], $cart->lines);
        self::assertSame(['10 kΩ', '4 Ω'], $cart->foreign);
        self::assertSame([], $cart->byMaker);
        self::assertSame('CF1/4W-2R7', CartFile::parse('', '{nr!};{menge}', "CF1/4W-2R7;100")['rows'][0]['number'] ?? null);
    }
}
