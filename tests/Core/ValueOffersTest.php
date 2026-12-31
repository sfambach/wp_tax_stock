<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\ValueOffers;

final class ValueOffersTest extends TestCase
{
    private static function euro(): \Closure
    {
        return static fn (string $currency): ?float => $currency === 'EUR' ? 1.0 : null;
    }

    /** @return array<string, mixed> */
    private static function tme(string $number, string $description, string $price, int $min = 100): array
    {
        return ['merchant' => 'TME', 'number' => $number, 'description' => $description, 'currency' => 'EUR', 'stock' => 5000, 'min' => $min, 'mult' => $min, 'breaks' => [[$min, $price]]];
    }

    #[Test]
    public function only_resistors_are_asked_by_their_value(): void
    {
        self::assertSame('15K', ValueOffers::query('15 kΩ · 0207'));
        self::assertSame('2R7', ValueOffers::query('2,7 Ω · ±1 % · 0207'));
        self::assertNull(ValueOffers::query('100 nF · 50 V · 0805'));
        self::assertNull(ValueOffers::query('NE555 · DIP-8'));
    }

    #[Test]
    public function the_cheapest_resistor_of_the_same_value_and_bauform_is_proposed(): void
    {
        $offers = [
            self::tme('MF0W4FF1502A50', 'Resistor: metal film; THT; 15kΩ; 0.25W; ±1%; Ø2.3x6mm; axial', '0.0120'),
            self::tme('CF1/4W-15K', 'Resistor: carbon film; 15kΩ; THT; 0.25W; ±5%; 250V; axial', '0.0092'),
            self::tme('SMD0805-15K', 'Resistor: thick film; SMD; 0805; 15kΩ; 0.125W; ±1%', '0.0010'),
            self::tme('CF1/4W-150K', 'Resistor: carbon film; 150kΩ; THT; 0.25W; ±5%; axial', '0.0050'),
            ['merchant' => 'Mouser', 'number' => '603-X', 'description' => '15 kOhms 1% axial', 'breaks' => [[1, '0.001']], 'currency' => 'EUR'],
        ];

        $row = ValueOffers::best($offers, 'TME Germany', '15 kΩ · 0207', '0207', 50, self::euro());

        self::assertSame('CF1/4W-15K', $row['number'] ?? null);
        self::assertSame('100', $row['quantity']);
        self::assertTrue($row['value']);
        self::assertContains(ValueOffers::OPEN_TOLERANCE, $row['open']);
        self::assertContains(ValueOffers::OPEN_POWER, $row['open']);
    }

    #[Test]
    public function a_lower_power_never_fits_a_looser_tolerance_is_named(): void
    {
        $label = '10 kΩ · ±1 % · 0,6 W · 0207';

        self::assertNull(ValueOffers::fits($label, '0207', ['description' => 'Resistor: carbon film; 10kΩ; THT; 0.25W; ±1%; axial']));
        self::assertSame([ValueOffers::LOOSER], ValueOffers::fits($label, '0207', ['description' => 'Resistor: carbon film; 10kΩ; THT; 1W; ±5%; axial']));
        self::assertSame([], ValueOffers::fits($label, '0207', ['description' => 'Resistor: metal film; 10kΩ; THT; 0.6W; ±1%; axial']));
    }

    #[Test]
    public function powers_and_tolerances_are_read_as_shops_write_them(): void
    {
        self::assertSame(0.25, ValueOffers::power('CF 1/4W 10K 5%'));
        self::assertSame(0.6, ValueOffers::power('0,6 W'));
        self::assertSame(0.25, ValueOffers::power('250 mW'));
        self::assertSame(5.0, ValueOffers::tolerance('10 Kohm, 5%'));
        self::assertSame(1.0, ValueOffers::tolerance('10 kΩ · ±1 % · 0207'));
    }

    /** Design-Nachtcheck 31.12.: the numbers go through the one quantity reader (KeyValue), no own conversion here. */
    #[Test]
    public function the_numbers_are_read_by_the_one_quantity_reader(): void
    {
        self::assertSame(0.5, ValueOffers::power('500mW'));
        self::assertSame(0.25, ValueOffers::power('0,25 W'));
        self::assertSame(0.5, ValueOffers::tolerance('± 0,5 %'));
        self::assertNull(ValueOffers::power('ohne Angabe'));

        $code = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Core/ValueOffers.php');
        self::assertStringNotContainsString("str_replace(',', '.'", $code);
        self::assertSame(2, substr_count($code, 'KeyValue::size('));
    }

    #[Test]
    public function an_smd_part_is_no_0207_and_an_unknown_form_is_open(): void
    {
        self::assertNull(ValueOffers::fits('15 kΩ · 0207', '0207', ['description' => 'Resistor: thick film; SMD; 0805; 15kΩ']));
        self::assertContains(ValueOffers::OPEN_FORM, ValueOffers::fits('15 kΩ', '', ['description' => '15kΩ resistor']) ?? []);
        self::assertNull(ValueOffers::fits('15 kΩ · 0207', '0207', ['description' => '1.5kΩ THT axial']));
    }
}
