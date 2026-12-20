<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\OfferComparison;

final class OfferFormFirstTest extends TestCase
{
    public function testFittingBauformComesFirstThenTheOrderStays(): void
    {
        $rows = [
            ['number' => '771-HC30PW118', 'description' => 'Logische Gatter 74HC30PW/SOT402/TSSOP14'],
            ['number' => '771-74HC30D-T', 'description' => 'Logische Gatter 74HC30D/SOT108/SO14'],
            ['number' => '595-SN74HC30N', 'description' => 'Logic Gates 8-Input NAND PDIP-14'],
        ];

        self::assertSame(['595-SN74HC30N', '771-HC30PW118', '771-74HC30D-T'], array_column(OfferComparison::formFirst($rows, 'DIP-14'), 'number'));
        self::assertSame(['771-74HC30D-T', '771-HC30PW118', '595-SN74HC30N'], array_column(OfferComparison::formFirst($rows, 'SOIC-14'), 'number'));
        self::assertSame($rows, OfferComparison::formFirst($rows, ''));
    }
}
