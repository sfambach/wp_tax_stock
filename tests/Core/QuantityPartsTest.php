<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\QuantityParts;
use TaxmodStock\Core\Table;

/** D-1656: one reader and one writer for the quantities, plain numbers before the act and parts after it. */
final class QuantityPartsTest extends TestCase
{
    private const QUANTITY = 10;
    private const NUMBER   = 4234;
    private const UNIT     = 4236;
    private const PREFIX   = 4235;
    private const PIECE    = 4062;
    private const LITER    = 4038;
    private const MILLI    = 4014;

    private function parts(): QuantityParts
    {
        return new QuantityParts([self::QUANTITY => true], self::NUMBER, self::UNIT, self::PREFIX, self::PIECE,
            static fn (int $thing): array => $thing === 7 ? ['unit' => self::LITER, 'prefix' => self::MILLI] : ['unit' => 0, 'prefix' => 0],
            static fn (int $lot): ?int => $lot === 70 ? 7 : null);
    }

    #[Test]
    public function a_plain_field_takes_the_number_as_it_is(): void
    {
        self::assertSame('5', QuantityParts::plain()->written(self::QUANTITY, '5', 7));
        self::assertSame('5', $this->parts()->written(11, '5', 7));
    }

    #[Test]
    public function a_unit_value_field_takes_a_part_with_the_material_unit_and_prefix(): void
    {
        self::assertSame(['0' => ['4234' => '500', '4236' => (string) self::LITER, '4235' => (string) self::MILLI]], $this->parts()->written(self::QUANTITY, '500', 7));
        self::assertSame(['0' => ['4234' => '500', '4236' => (string) self::LITER, '4235' => (string) self::MILLI]], $this->parts()->written(self::QUANTITY, '500', null, 70));
    }

    #[Test]
    public function a_material_without_lager_unit_counts_in_pieces(): void
    {
        self::assertSame(['0' => ['4234' => '-3', '4236' => (string) self::PIECE, '4235' => '']], $this->parts()->written(self::QUANTITY, '-3', 8));
        self::assertSame(['0' => ['4234' => '2', '4236' => (string) self::PIECE, '4235' => '']], $this->parts()->written(self::QUANTITY, '2', null));
    }

    #[Test]
    public function a_part_is_read_as_its_number_in_the_material_unit(): void
    {
        $table = new Table([1 => [self::QUANTITY => ['901']], 2 => [self::QUANTITY => ['902']], 3 => [self::QUANTITY => ['903']], 4 => [self::QUANTITY => ['904']]]);
        $held  = [
            901 => ['number' => '40', 'prefix' => 0, 'unit' => self::PIECE],
            902 => ['number' => '500', 'prefix' => self::MILLI, 'unit' => self::LITER],
            903 => ['number' => '2', 'prefix' => 4020, 'unit' => self::LITER],
        ];
        $parts = $this->parts();

        self::assertSame([901, 902, 903, 904], $parts->partsIn($table, [self::QUANTITY]));

        $read = $parts->folded($table, [self::QUANTITY], $held, static fn (int $record, int $field): ?int => 7, static fn (array $prefixes): array => [self::MILLI => 0.001, 4020 => 100.0]);

        self::assertSame('40', $read->first(1, self::QUANTITY));
        self::assertSame('500', $read->first(2, self::QUANTITY), 'a part in the material prefix reads as it stands');
        self::assertSame('200000', $read->first(3, self::QUANTITY), 'another prefix folds into the material prefix');
        self::assertSame('', $read->first(4, self::QUANTITY), 'a part without a number counts nothing, never its id');
    }

    #[Test]
    public function plain_numbers_are_left_alone(): void
    {
        $table = new Table([1 => [self::QUANTITY => ['5']]]);

        self::assertSame([], QuantityParts::plain()->partsIn($table, [self::QUANTITY]));
    }

    #[Test]
    public function a_held_quantity_is_refilled_and_keeps_its_unit(): void
    {
        self::assertSame(['0' => ['4234' => '2.5']], $this->parts()->rewritten(self::QUANTITY, '2.5'));
        self::assertSame('2.5', QuantityParts::plain()->rewritten(self::QUANTITY, '2.5'));
        self::assertSame('2.5', $this->parts()->rewritten(11, '2.5'));
    }

    #[Test]
    public function the_purchase_and_parts_list_quantities_are_read_by_the_one_reader(): void
    {
        self::assertContains('purchase_quantity', QuantityParts::KEYS);
        self::assertContains('position_count', QuantityParts::KEYS);
    }
}
