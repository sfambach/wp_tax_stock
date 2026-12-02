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
}
