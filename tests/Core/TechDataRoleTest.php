<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;

/** B19/N18 (Stefan 19.12.): the role of a material's «Technische Daten» is optional — the tab shows only once the model has it. */
final class TechDataRoleTest extends TestCase
{
    public function testWithoutTheRoleTheStructureStillLoads(): void
    {
        self::assertFalse(Fixture::structure()->hasField('thing_tech_data'));
    }

    public function testTheRoleIsReadWhereTheModelHasIt(): void
    {
        $s = Fixture::with(['fields' => ['thing_tech_data' => 9001]]);

        self::assertTrue($s->hasField('thing_tech_data'));
        self::assertSame(9001, $s->field('thing_tech_data'));
    }
}
