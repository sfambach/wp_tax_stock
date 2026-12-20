<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\SearchChips;

final class SearchChipsTest extends TestCase
{
    private function chips(): SearchChips
    {
        return new SearchChips(' · ', static fn (string $text): string => (string) preg_replace('/(\d)\s+(?=\D)/u', '$1', mb_strtolower($text)));
    }

    #[Test]
    public function a_computed_name_gives_one_chip_per_part(): void
    {
        self::assertSame(['1 kΩ', '±1 %', '0603'], $this->chips()->of('1 kΩ · ±1 % · 0603'));
        self::assertSame([], $this->chips()->of('ESP32 BT2PS2 (THT)'), 'a name of one part gives no chips');
    }

    #[Test]
    public function a_hit_keeps_a_chip_only_as_a_whole_part(): void
    {
        $chips = ['1 kΩ', '0603'];
        self::assertTrue($this->chips()->keeps('1 kΩ · ±5 % · 0603', $chips));
        self::assertTrue($this->chips()->keeps('1kΩ · ±1 % · 0603', $chips), 'spelled with or without the space');
        self::assertFalse($this->chips()->keeps('10 kΩ · ±1 % · 0603', $chips));
        self::assertFalse($this->chips()->keeps('1 kΩ · ±1 % · 0805', $chips));
        self::assertTrue($this->chips()->keeps('10 kΩ · ±1 % · 0805', []), 'no chip keeps everything');
    }

    #[Test]
    public function the_lookup_words_skip_single_signs(): void
    {
        self::assertSame('kΩ ±1 0603', SearchChips::words(['1 kΩ', '±1 %', '0603'], 5));
    }
    #[Test]
    public function a_size_chip_with_fewer_measures_leaves_the_rest_open(): void
    {
        $chips = ['Taster', '6 × 6 mm', 'THT allgemein'];
        self::assertTrue($this->chips()->keeps('Taster · 6 × 6 × 4,3 mm · gerade · THT allgemein', $chips), 'height left open');
        self::assertTrue($this->chips()->keeps('Taster · 6 × 6 × 13 mm · gerade · THT allgemein', $chips));
        self::assertFalse($this->chips()->keeps('Taster · 6 × 12 × 4,3 mm · THT allgemein', $chips));
        self::assertFalse($this->chips()->keeps('Taster · 6 × 6 × 4,3 cm · THT allgemein', $chips));
        self::assertFalse($this->chips()->keeps('Taster · 6 × 6 × 4,3 mm · SMD allgemein', $chips));
        self::assertFalse($this->chips()->keeps('Taster · 6 × 6 × 4,3 mm', ['6 × 6 × 5 mm']), 'a full size stays exact');
    }
}
