<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\SourceRow;
use TaxmodStock\Core\SupplierNumber;

final class SupplierNumberTest extends TestCase
{
    private const MOUSER = 35197;
    private const LCSC   = 45968;

    /** @return list<SourceRow> */
    private static function sources(): array
    {
        return [new SourceRow(1, self::MOUSER, '595-SN74LVC245ANSR'), new SourceRow(2, self::LCSC, 'C15908')];
    }

    #[Test]
    public function a_number_of_another_firm_is_stale_and_the_suppliers_own_takes_its_place(): void
    {
        $at = SupplierNumber::at('595-SN74LVC245ANSR', self::LCSC, self::sources());

        self::assertSame('C15908', $at->number);
        self::assertSame('595-SN74LVC245ANSR', $at->stale);
    }

    #[Test]
    public function switched_back_the_old_number_counts_again(): void
    {
        $at = SupplierNumber::at('595-SN74LVC245ANSR', self::MOUSER, self::sources());

        self::assertSame('595-SN74LVC245ANSR', $at->number);
        self::assertSame('', $at->stale);
    }

    #[Test]
    public function a_stale_number_without_a_source_of_the_supplier_leaves_the_position_without_number(): void
    {
        $at = SupplierNumber::at('595-SN74LVC245ANSR', 999, self::sources());

        self::assertSame('', $at->number);
        self::assertSame('595-SN74LVC245ANSR', $at->stale);
    }

    #[Test]
    public function a_number_no_source_knows_stays_and_an_empty_one_takes_the_suppliers(): void
    {
        self::assertSame('XYZ-1', SupplierNumber::at('XYZ-1', self::LCSC, self::sources())->number);
        self::assertSame('C15908', SupplierNumber::at('', self::LCSC, self::sources())->number);
        self::assertSame('', SupplierNumber::at('', self::LCSC, self::sources())->stale);
    }

    #[Test]
    public function without_a_firm_of_the_register_the_number_stays_as_it_is(): void
    {
        self::assertSame('595-SN74LVC245ANSR', SupplierNumber::at(' 595-SN74LVC245ANSR ', null, self::sources())->number);
    }
}
