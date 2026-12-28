<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\SearchFirst;

final class SearchFirstTest extends TestCase
{
    private static function contains(string $text, string $word): bool
    {
        return mb_stripos($text, $word) !== false;
    }

    public function testEveryWordMustMatchOwnTextsOrAPlace(): void
    {
        $texts  = [1 => ['1', 'AP2112K · SOT-23-5'], 2 => ['2', 'BSS138 · SOT-23'], 3 => ['3', 'NE555 · DIP-8']];
        $places = [10 => 'Projekte › BT2PS2', 11 => 'Lager › Regal A'];
        $at     = static fn (array $places): array => in_array(10, $places, true) ? [1, 2] : [3];

        self::assertSame([1, 2], SearchFirst::candidates(['bt2ps2'], $texts, $places, $at, self::contains(...)));
        self::assertSame([2], SearchFirst::candidates(['bt2ps2', 'bss'], $texts, $places, $at, self::contains(...)));
        self::assertSame([3], SearchFirst::candidates(['555'], $texts, $places, $at, self::contains(...)));
        self::assertSame([], SearchFirst::candidates(['zzz'], $texts, $places, $at, self::contains(...)));
    }

    public function testAPlaceIsOnlyAskedWhenItsPathMatches(): void
    {
        $asked = [];
        $at    = static function (array $places) use (&$asked): array {
            $asked[] = $places;

            return [];
        };

        SearchFirst::candidates(['sot'], [1 => ['SOT-23']], [10 => 'Lager'], $at, self::contains(...));
        self::assertSame([], $asked);
    }

    public function testParentAndVariantsStayTogether(): void
    {
        $texts = [1 => ['Widerstand'], 2 => ['10k'], 3 => ['22k']];

        self::assertSame([1, 2, 3], SearchFirst::candidates(['widerstand'], $texts, [], static fn (): array => [], self::contains(...), [2 => 1, 3 => 1]));
        self::assertSame([1, 2], SearchFirst::candidates(['10k'], $texts, [], static fn (): array => [], self::contains(...), [2 => 1]));
    }
}
