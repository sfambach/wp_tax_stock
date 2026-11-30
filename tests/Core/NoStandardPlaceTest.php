<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\StockError;

/** Stefan 30.11.: «An Standard-Lagerort» names every lot whose material has none, so he chooses their target. */
final class NoStandardPlaceTest extends TestCase
{
    public function testNamesEveryLotWithoutAStandardPlace(): void
    {
        $error = StockError::noStandardPlace([86502, 86503]);

        self::assertSame('no_standard_place', $error->reason);
        self::assertSame('#86502, #86503', $error->detail);
    }
}
