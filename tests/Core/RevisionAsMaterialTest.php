<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\RevisionAsMaterial;

/** Stefan 02.01.2027: a revision is no material — no new lot, stock record or line at it; old cases may move away. */
final class RevisionAsMaterialTest extends TestCase
{
    private const LOT = 149000110118;
    private const REVISIONS = [139512 => true, 94225 => true];

    #[Test]
    public function a_new_lot_at_a_revision_is_named(): void
    {
        $changes = [
            ['op' => 'create_record', 'ref' => 'l1', 'node' => 149000110148],
            ['op' => 'set_values', 'record' => '@l1', 'values' => [(string) self::LOT => '139512', '149000103839' => 'Leiterplatte']],
        ];

        self::assertSame([139512], RevisionAsMaterial::named($changes, [self::LOT], self::REVISIONS));
    }

    #[Test]
    public function a_lot_at_a_material_passes(): void
    {
        $changes = [['op' => 'set_values', 'record' => '@l1', 'values' => [(string) self::LOT => '88212']]];

        self::assertSame([], RevisionAsMaterial::named($changes, [self::LOT], self::REVISIONS));
    }

    #[Test]
    public function moving_an_old_lot_away_passes(): void
    {
        $changes = [['op' => 'set_values', 'record' => '43433', 'values' => [(string) self::LOT => '150001']]];

        self::assertSame([], RevisionAsMaterial::named($changes, [self::LOT], self::REVISIONS));
    }

    #[Test]
    public function other_fields_naming_a_revision_pass(): void
    {
        $changes = [['op' => 'set_values', 'record' => '88212', 'values' => ['149000110605' => '139512']]];

        self::assertSame([], RevisionAsMaterial::named($changes, [self::LOT], self::REVISIONS));
    }

    #[Test]
    public function a_list_value_is_read(): void
    {
        $changes = [['op' => 'set_values', 'record' => '1', 'values' => [(string) self::LOT => ['values' => ['94225']]]]];

        self::assertSame([94225], RevisionAsMaterial::named($changes, [self::LOT], self::REVISIONS));
    }

    #[Test]
    public function a_write_without_material_fields_is_told_apart_without_revisions(): void
    {
        self::assertSame([], RevisionAsMaterial::named([['op' => 'set_values', 'record' => '1', 'values' => ['149000110121' => '2']]], [self::LOT], [0 => true], true));
        self::assertSame([0], RevisionAsMaterial::named([['op' => 'set_values', 'record' => '1', 'values' => [(string) self::LOT => '5']]], [self::LOT], [0 => true], true));
    }
}
