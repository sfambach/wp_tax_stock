<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\TextValues;

final class TextValuesTest extends TestCase
{
    private const UNITS    = ['F' => 1, 'V' => 2, '%' => 3, 'A' => 4, 'Hz' => 5, 'H' => 6, 'Ω' => 7];
    private const PREFIXES = ['n' => 10, 'm' => 11, 'k' => 12, 'µ' => 13, 'u' => 13, 'p' => 14, 'M' => 15];
    private const TAKES    = ['F', 'V', 'A', 'Hz', 'H', 'Ω'];

    public function test_a_capacitor_text_gives_capacitance_voltage_and_tolerance(): void
    {
        $found = TextValues::of('Capacitor: ceramic; MLCC; 47nF; 50V; X7R; ±10%; SMD; 1206', self::UNITS, self::PREFIXES, self::TAKES);

        self::assertSame([
            ['amount' => '47', 'prefix' => 10, 'unit' => 1, 'text' => '47nF'],
            ['amount' => '50', 'prefix' => 0, 'unit' => 2, 'text' => '50V'],
            ['amount' => '10', 'prefix' => 0, 'unit' => 3, 'text' => '±10%'],
        ], $found);
    }

    public function test_decimals_take_a_comma_and_spaces_are_allowed(): void
    {
        $found = TextValues::of('Resistor 4.7 kΩ 0,25 W', self::UNITS, self::PREFIXES, self::TAKES);

        self::assertSame('4,7', $found[0]['amount']);
        self::assertSame(12, $found[0]['prefix']);
        self::assertSame(7, $found[0]['unit']);
    }

    public function test_longer_symbols_win_and_numbers_inside_words_are_no_values(): void
    {
        $found = TextValues::of('Crystal 16MHz HC49 X7R 1206', self::UNITS, self::PREFIXES, self::TAKES);

        self::assertCount(1, $found);
        self::assertSame(['amount' => '16', 'prefix' => 15, 'unit' => 5, 'text' => '16MHz'], $found[0]);
    }

    public function test_a_prefix_before_a_unit_without_prefixes_is_no_value(): void
    {
        self::assertSame([], TextValues::of('10m%', self::UNITS, self::PREFIXES, self::TAKES));
        self::assertSame([], TextValues::of('47nF', [], self::PREFIXES, self::TAKES));
    }

    public function test_a_type_part_takes_the_maker_number_and_no_other(): void
    {
        foreach (['Typ', 'typ', 'Type', '__pa Typ', 'Herstellernummer', 'Part number'] as $name) {
            self::assertTrue(TextValues::takesMakerNumber($name), $name);
        }

        foreach (['Hersteller', 'Typenschild', 'Bauform', 'Wert', 'Logiktyp'] as $name) {
            self::assertFalse(TextValues::takesMakerNumber($name), $name);
        }
    }
}
