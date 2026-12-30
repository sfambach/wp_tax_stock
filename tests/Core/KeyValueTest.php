<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\KeyValue;

final class KeyValueTest extends TestCase
{
    public function testPrefixesOrderBySize(): void
    {
        self::assertLessThan(KeyValue::size('4,7 µF'), KeyValue::size('100 nF'));
        self::assertLessThan(KeyValue::size('1 kΩ'), KeyValue::size('1 Ω'));
        self::assertEqualsWithDelta(0.005, KeyValue::size('5 mm'), 1e-12);
        self::assertEqualsWithDelta(5.0, KeyValue::size('5 m'), 1e-12);
        self::assertEqualsWithDelta(10000.0, KeyValue::size('10 k'), 1e-9);
    }

    public function testTextHasNoSize(): void
    {
        self::assertNull(KeyValue::size('THT'));
        self::assertSame(['number' => '16', 'unit' => 'V'], KeyValue::split('16 V'));
    }

    public function testColumnIsNumericWhenMostValuesAre(): void
    {
        self::assertTrue(KeyValue::numeric(['100 nF', '1 µF', '', 'n. a.']));
        self::assertFalse(KeyValue::numeric(['THT', 'SMD 0805', '']));
    }

    public function testNamesOrderByTheirLeadingValue(): void
    {
        $names = ['4,7 µF · 1206', 'Buzzer', '100 nF · 0805', '1 kΩ · 0207', '1 Ω · 0207', '220 Ω · 0207', '10 kΩ · 0207', '2,2 kΩ · 0207'];
        usort($names, static fn (string $a, string $b): int => strnatcmp(KeyValue::orderKey($a), KeyValue::orderKey($b)));

        self::assertSame(['100 nF · 0805', '4,7 µF · 1206', '1 Ω · 0207', '220 Ω · 0207', '1 kΩ · 0207', '2,2 kΩ · 0207', '10 kΩ · 0207', 'Buzzer'], $names);
    }

    /** F1 (code review 2026-12-30): every small value read «p» because a float array key became 0. */
    public function testSizeGetsThePrefixThatReadsBest(): void
    {
        $cases = [[1.0E-7, 100.0, 'n'], [4.7E-6, 4.7, 'µ'], [0.001, 1.0, 'm'], [2.2E-11, 22.0, 'p'], [4700.0, 4.7, 'k'], [16.0, 16.0, ''], [2.0E6, 2.0, 'M'], [3.0E9, 3.0, 'G'], [-1.0E-7, -100.0, 'n'], [0.0, 0.0, ''], [1.0E-15, 0.001, 'p']];

        foreach ($cases as [$base, $number, $prefix]) {
            [$shown, $got] = KeyValue::prefixed($base);
            self::assertSame($prefix, $got, (string) $base);
            self::assertEqualsWithDelta($number, $shown, 1e-9, (string) $base);
        }
    }
}
