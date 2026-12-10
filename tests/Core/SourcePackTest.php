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
}
