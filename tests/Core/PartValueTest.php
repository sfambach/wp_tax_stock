<?php

declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\PartValue;

final class PartValueTest extends TestCase
{
    /** Stefan 28.12.: for 2,7 Ω Mouser answered «270K OHM» — another value, told apart. */
    #[Test]
    public function a_hit_of_another_value_is_told_apart(): void
    {
        $other = PartValue::other('2,7 Ω · 0207', 'Metallschichtwiderstände - Durchgangsloch 270K OHM 1/6W 1%');

        self::assertNotNull($other);
        self::assertSame('270 kΩ', PartValue::format($other));
        self::assertNull(PartValue::other('2,7 Ω · 0207', 'Metal Film Resistors 2.7 Ohm 1% 1/4W'));
        self::assertNull(PartValue::other('10 kΩ · ±1 % · 0207', 'Metallschichtwiderstände - 10K OHM 1/4W 1%'));
        self::assertNull(PartValue::other('10 kΩ · ±1 % · 0207', 'Auswahl 28.12.2026'));
        self::assertNull(PartValue::other('BC547 · TO-92', '270K OHM'));
    }

    #[Test]
    public function capacitances_compare_across_prefixes(): void
    {
        self::assertNull(PartValue::other('100 nF · 50 V · Keramik', 'MLCC 0.1uF 50V X7R'));
        self::assertSame('1 µF', PartValue::format(PartValue::other('100 nF · 50 V · Keramik', 'MLCC 1uF 50V') ?? []));
    }

    /** Stefan 28.12. «2.7 erwartet»: shops are asked with a point and the unit as a word. */
    #[Test]
    public function the_value_query_uses_a_point_and_the_unit_word(): void
    {
        self::assertSame('2.7 Ohm', PartValue::query('2,7 Ω · 0207'));
        self::assertSame('10k Ohm 1%', PartValue::query('10 kΩ · ±1 % · 0207'));
        self::assertSame('100nF 10%', PartValue::query('100 nF · 50 V · Keramik · ±10 % · 1206'));
        self::assertNull(PartValue::query('BC547 · TO-92'));
    }

    /** Stefan 28.12.: «2R7» finds at Mouser, Farnell and TME; words for AliExpress. */
    #[Test]
    public function a_resistor_is_asked_by_its_code_and_by_its_value(): void
    {
        self::assertSame(['2R7', '2.7 ohm resistor'], PartValue::queries('2,7 Ω · 0207'));
        self::assertSame(['10K', '10k ohm resistor'], PartValue::queries('10 kΩ · ±1 % · 0207'));
        self::assertSame(['100nF', '100nF capacitor'], PartValue::queries('100 nF · 50 V · Keramik · ±10 % · 1206'));
        self::assertSame('4K7', PartValue::code(4700.0));
        self::assertSame('470R', PartValue::code(470.0));
        self::assertSame('1M', PartValue::code(1e6));
        self::assertSame('0R22', PartValue::code(0.22));
        self::assertSame([], PartValue::queries('BC547 · TO-92'));
    }

    /** Stefan 28.12. (TME «1/4W27R» found for 2,7 Ω): the description counts first; without a value there, the number's code. */
    #[Test]
    public function the_number_code_counts_only_where_the_description_names_no_value(): void
    {
        self::assertSame('27 Ω', PartValue::format(PartValue::other('2,7 Ω · 0207', '', '1/4W27R') ?? []));
        self::assertNull(PartValue::other('2,7 Ω · 0207', '', 'CF1/4W-2R7'));
        self::assertNull(PartValue::other('2,7 Ω · 0207', '', '1/4W2.7R'));
        self::assertNull(PartValue::other('2,7 Ω · 0207', 'Widerstand: Kohle; 2,7Ω; THT', '1/4W27R'));
        self::assertSame('270 kΩ', PartValue::format(PartValue::other('2,7 Ω · 0207', '', '603-MFR-12FTF52-270K') ?? []));
        self::assertSame(4700.0, PartValue::ofCode('4K7')['value'] ?? null);
        self::assertNull(PartValue::ofCode('MFR0W4F270KA50'));
        self::assertNull(PartValue::other('100 nF · 50 V', '', '100R'));
    }
}
