<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\SourcePack;
use TaxmodStock\Core\SourceRow;

/** D-1646: a purchase follows the one source of its material with the order's shop and its article number. */
final class SourcePackTest extends TestCase
{
    #[Test]
    public function the_one_matching_source_gives_its_pack_content(): void
    {
        $pack = SourcePack::find([new SourceRow(1, 46727, 'Bestellung 81 (Shop A)', '10'), new SourceRow(2, 35192, 'Bestellung 81 (Shop A)', '50')], 46727, ' bestellung 81  (shop a) ');

        self::assertTrue($pack->converts());
        self::assertSame(10, $pack->factor);
        self::assertSame('', $pack->missing);
    }

    #[Test]
    public function without_exactly_one_source_with_a_whole_content_nothing_is_converted_and_it_says_why(): void
    {
        $row = static fn (string $number, string $content): SourceRow => new SourceRow(null, 35192, $number, $content);

        foreach ([
            SourcePack::NO_SOURCE       => SourcePack::find([$row('A-1', '10')], 35192, 'B-2'),
            'no firm'                   => SourcePack::find([$row('A-1', '10')], null, 'A-1'),
            SourcePack::SEVERAL_SOURCES => SourcePack::find([$row('A-1', '10'), $row('A-1', '20')], 35192, 'A-1'),
            SourcePack::NO_CONTENT      => SourcePack::find([$row('A-1', '')], 35192, 'A-1'),
            SourcePack::NOT_WHOLE       => SourcePack::find([$row('A-1', '2,5')], 35192, 'A-1'),
        ] as $why => $pack) {
            self::assertFalse($pack->converts(), (string) $why);
            self::assertSame(1, $pack->factor, (string) $why);
            self::assertSame($why === 'no firm' ? SourcePack::NO_SOURCE : $why, $pack->missing);
        }

        self::assertSame('', SourcePack::find([$row('A-1', '1')], 35192, 'A-1')->missing, 'a content of one converts nothing and needs no word');
        self::assertSame('', SourcePack::none()->missing);
    }

    #[Test]
    public function only_the_mark_of_a_converting_receipt_is_read_back(): void
    {
        self::assertSame([2, 10], SourcePack::fromNote(SourcePack::note(2, 10)));

        foreach (['', 'Fach 3', 'D-1646: 2 × 1', 'D-1646: 0 × 10', 'vorher D-1646: 2 × 10'] as $note) {
            self::assertNull(SourcePack::fromNote($note), $note);
        }
    }

    #[Test]
    public function a_content_that_splits_a_strip_is_not_converted_and_says_so(): void
    {
        $row = new SourceRow(57130, 46727, '1005005448414854', '10');

        $split = SourcePack::find([$row], 46727, '1005005448414854')->inWholes(40);
        self::assertFalse($split->converts(), 'Prüftor #15: 10 pins cannot be a pack of 1×40 strips');
        self::assertSame(SourcePack::NOT_WHOLE_UNITS, $split->missing);
        self::assertSame(40, $split->unit);

        $whole = SourcePack::find([new SourceRow(57130, 46727, '1005005448414854', '400')], 46727, '1005005448414854')->inWholes(40);
        self::assertSame(400, $whole->factor, 'ten strips of 40 in the base unit convert as D-1646 says');
        self::assertSame(10, SourcePack::find([$row], 46727, '1005005448414854')->inWholes(1)->factor, 'a material in single pieces keeps its content');
    }

    #[Test]
    public function without_a_source_the_purchase_text_names_the_pack(): void
    {
        $title = 'CHANZON Stiftleiste Buchsenleiste Pin Header 40 pin x 10 Stück weiblichennleisten Pins Gerade Einreihig';

        foreach ([
            $title                                       => 10,
            '100Pcs JST XH2.54 2/3/4/5 Pin'              => 100,
            'Widerstand 10k 1/4W 50 Stk.'                => 50,
            'Elko 100uF 25V 20er Pack'                   => 20,
            'Pack of 25 BC547 transistors'               => 25,
            'Kondensatoren Packung mit 30'               => 30,
            '5 x 10 Stück Taster 6x6'                    => 50,
            "LED rot 5mm 100\u{00A0}St\u{00FC}ck"         => 100,
            'LED Energiesparlampe,10 Stück'              => 10,
            'Lampe.10 Stück'                             => 10,
            'Kabel 2,5 Stück'                            => null,
            '1-10pcs D1 MINI ESP32 WiFi+Bl...'           => null,
            'Arduino Nano 1 Stück'                       => null,
            'Buchsenleiste 1x40 2,54 mm'                 => null,
            '10 Stück Sockel, 20 Stück Brücken'          => null,
            // Stefan 22.12.: «insgesamt» / «=» names the whole pack, the parts before it do not compete.
            'HUABAN 11 Typen x 5 Stück, insgesamt 55 Stück 16V Steckbare Sicherung' => 55,
            'Chanzon (5 Farben x 20 Stück = 100 Stück) 1206 SMD LED'               => 100,
            '10x stk 2,54mm Buchse 40 Pin polig Header'                             => 10,
            '50pcs/100pcs SMD Ceramic Capa...'                                      => null,
            '10Pcs Mini USB Type B 5-Pin Female S...'                               => 10,
            '50PCS/Lot XH2.54 Right Angle Pin Hea...'                               => 50,
            '10PCS/LOT SN74HC30N DIP14 HD74HC30P ...'                               => 10,
            '(5piece)100% New 74ACT00SCX 74ACT00 ...'                               => 5,
            // 01.01.2027: a size before the count is no pack of packs; the named count wins.
            'SPAX Universalschrauben 3,5 x 20 mm, 360 Stück - Holzschrauben'        => 360,
            'Schraube M3 x 10 Stück'                                                => 10,
            "SPAX 3,5 x 20 mm, 360 Stu\u{0308}ck (Amazon, combining diaeresis)"      => 360,
            'Zylinderschraube M3 x 10 mm, 100 Stück'                                => 100,
            'Lochrasterplatine 10 x 20 cm'                                          => null,
            'Kabelbinder 2x 50 Stück'                                               => 100,
        ] as $text => $count) {
            self::assertSame($count, SourcePack::countInText((string) $text), (string) $text);
        }

        $pack = SourcePack::find([], 48999, 'Bestellung 028-3857592-1521141')->orFromText($title);
        self::assertTrue($pack->converts());
        self::assertTrue($pack->fromText);
        self::assertSame(10, $pack->factor);
        self::assertSame(400, SourcePack::find([], 48999, 'X')->orFromText($title, 40)->factor, 'a text «Stück» is one bought unit');
        self::assertSame(10, SourcePack::find([new SourceRow(1, 48999, 'X', '')], 48999, 'X')->orFromText($title)->factor, 'a source without content');
        self::assertSame(5, SourcePack::find([new SourceRow(1, 48999, 'X', '5')], 48999, 'X')->orFromText($title)->factor, 'the source wins');
        self::assertFalse(SourcePack::find([new SourceRow(1, 48999, 'X', '10'), new SourceRow(2, 48999, 'X', '20')], 48999, 'X')->orFromText($title)->converts(), 'several sources stay unsaid');
    }

    #[Test]
    public function the_receipt_shows_the_pieces_and_never_converts_a_purchase_counted_in_pieces_twice(): void
    {
        // Stefan 22.12. (Bestellung 3078635632417970): «10 mal 10, das wären 100, aber das ist einmal 10».
        $buzzer = '10PCS Active Buzzer TMB12A0x 12×9,5 mm (Variante 1) Variante laut API nicht benannt (3V/5V/12V/16R) – beim Einbuchen prüfen. 1 × 10 Stück.';
        $inPieces = SourcePack::find([], 46727, 'X')->orFromText($buzzer, 1, 10.0);
        self::assertFalse($inPieces->converts(), 'the text says 1 × 10 and the purchase holds 10: already pieces');
        self::assertSame(SourcePack::IN_PIECES, $inPieces->missing);
        self::assertSame(10.0, $inPieces->drawn(10.0));

        // Bestellung 3078635632387970: one pack each, the field shows the pieces the receipt books.
        foreach ([
            '10Pcs Mini USB Type B 5-Pin Female S...'  => 10.0,
            '50PCS/Lot XH2.54 Right Angle Pin Hea...'  => 50.0,
            '10PCS/LOT SN74HC30N DIP14 HD74HC30P ...'  => 10.0,
            '(5piece)100% New 74ACT00SCX 74ACT00 ...'  => 5.0,
            $buzzer                                    => 10.0,
        ] as $text => $pieces) {
            $pack = SourcePack::find([], 46727, 'X')->orFromText((string) $text, 1, 1.0);
            self::assertSame($pieces, $pack->drawn(1.0), (string) $text);
            self::assertTrue($pack->isDrawn((string) $pieces, 1.0), 'the shown pieces book by the pack: ' . $text);
        }

        $pack = SourcePack::find([], 46727, 'X')->orFromText('10Pcs Mini USB', 1, 2.0);
        self::assertSame(20.0, $pack->drawn(2.0), 'two packs of ten');
        self::assertTrue($pack->isDrawn('20', 2.0));
        self::assertFalse($pack->isDrawn('2', 2.0), 'a number typed over the pieces is pieces, even the packs it held');
        self::assertFalse($pack->isDrawn('', 2.0));
        self::assertSame(3.0, SourcePack::none()->drawn(3.0), 'nothing to convert: the field shows what the purchase holds');
    }

    #[Test]
    public function a_purchase_marked_in_pieces_shows_what_it_holds(): void
    {
        // Schlusslauf 1.0 (3a): a save of 5 at «1 × 3 Stück» writes 5 pieces and the mark; the row shows 5 again.
        self::assertTrue(SourcePack::markedInPieces("Taster 6x6 1 × 3 Stück\n" . SourcePack::PIECES_MARK));
        self::assertFalse(SourcePack::markedInPieces('Taster 6x6 1 × 3 Stück'));
        self::assertSame(5.0, SourcePack::inPieces()->drawn(5.0));
        self::assertTrue(SourcePack::inPieces()->isDrawn('5', 5.0));
        self::assertNull(SourcePack::countInText(SourcePack::PIECES_MARK), 'the mark names no pack');
    }
}
