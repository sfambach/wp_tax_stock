<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\OfferComparison;

final class OfferMatchTest extends TestCase
{
    #[Test]
    public function a_quantity_matches_by_its_value_whatever_prefix_the_shop_writes(): void
    {
        self::assertContains('0.5|A', OfferComparison::terms('500 mA'));
        self::assertContains('0.5|A', OfferComparison::terms('Resettable Fuses - PPTC 1812 0.5A 15V'));
        self::assertContains('10000|OHM', OfferComparison::terms('10 kΩ'));
        self::assertSame(['PTC'], OfferComparison::terms('Rückstellsicherung (PTC)'));
    }

    #[Test]
    public function the_rows_naming_more_of_the_materials_values_come_first_in_their_order(): void
    {
        $rows = [
            ['number' => 'a', 'description' => 'PPTC 1206 1.1A'],
            ['number' => 'b', 'description' => 'PPTC 1812 0.75A'],
            ['number' => 'c', 'description' => 'Resettable Fuses - PPTC 1812 0.5A 15V'],
            ['number' => 'd', 'description' => 'PTC 500mA 0805'],
        ];

        $sorted = OfferComparison::matchFirst($rows, explode('·', 'Rückstellsicherung (PTC) · 500 mA · 1812'));

        self::assertSame(['c', 'd', 'b', 'a'], array_column($sorted, 'number'));
    }
}
