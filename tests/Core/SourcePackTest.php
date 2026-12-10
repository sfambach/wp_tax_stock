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
    public function a_lot_carries_the_sources_its_receipt_created_beside_its_pack_mark(): void
    {
        $note = SourcePack::withMark(SourcePack::note(2, 10), SourcePack::sourceNote(4711));

        self::assertSame([2, 10], SourcePack::fromNote($note), 'Stefan 10.12.: the pack mark still reads with a source mark below it');
        self::assertSame([4711], SourcePack::sourcesFromNote($note));
        self::assertSame([4711, 815], SourcePack::sourcesFromNote(SourcePack::withMark($note, SourcePack::sourceNote(815))));
        self::assertSame(SourcePack::sourceNote(5), SourcePack::withMark('', SourcePack::sourceNote(5)));
        self::assertSame([], SourcePack::sourcesFromNote('Fach 3 Bezugsquelle neu: #12'), 'only a line of its own is a mark');
    }
}
