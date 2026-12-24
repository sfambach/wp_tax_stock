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
}
