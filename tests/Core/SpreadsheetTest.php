<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\CartFile;
use TaxmodStock\Core\Spreadsheet;

/** Stefan 28.12.: LCSC's BOM export (.xls, also .xlsx) read back into the cart. Fixtures are made-up parts. */
final class SpreadsheetTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        yield 'xls (BIFF8)' => [__DIR__ . '/../fixtures/lcsc-bom-export.xls'];
        yield 'xlsx' => [__DIR__ . '/../fixtures/lcsc-bom-export.xlsx'];
    }

    #[Test]
    public function text_is_no_workbook(): void
    {
        self::assertFalse(Spreadsheet::is("C1234,10\n"));
        self::assertNull(Spreadsheet::rows("C1234,10\n"));
        self::assertNull(Spreadsheet::rows("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 600)));
    }

    #[Test]
    public function the_binary_xls_gives_its_cells_and_numbers(): void
    {
        $rows = Spreadsheet::rows((string) file_get_contents(__DIR__ . '/../fixtures/lcsc-bom-export.xls'));

        self::assertNotNull($rows);
        self::assertSame('LCSC BOM Quotation', $rows[0][6]);
        self::assertSame('Widerstand 1k · 0207', $rows[3][3]);
        self::assertSame(['12.5', '7'], $rows[7]);
    }

    #[Test]
    #[DataProvider('files')]
    public function the_lcsc_sheet_reads_the_matched_side(string $file): void
    {
        $rows = Spreadsheet::rows((string) file_get_contents($file));
        self::assertNotNull($rows);
        $read = CartFile::parseSheet($rows);

        self::assertNotNull($read);
        self::assertSame('USD', $read['currency']);
        self::assertSame('LCSC', $read['shop']);
        self::assertSame(['C100001', 'C100002'], array_column($read['rows'], 'number'));

        [$exact, $partial] = $read['rows'];
        self::assertSame('14', $exact['quantity']);
        self::assertSame(41, $exact['ref']);
        self::assertSame('CFR-25JT-52-1K', $exact['maker']);
        self::assertSame(0.01, $exact['price']);
        self::assertSame(1200, $exact['stock']);
        self::assertFalse($exact['partial']);
        self::assertSame('Widerstand 1k · 0207', $exact['asked']);

        self::assertTrue($partial['partial']);
        self::assertNull($partial['ref']);
        self::assertSame(0.25, $partial['price']);
        self::assertContains('Exot 7 Ω', $read['unread']);
    }

    #[Test]
    public function a_sheet_without_the_shops_columns_is_not_read(): void
    {
        self::assertNull(CartFile::parseSheet([['Part', 'Qty'], ['C1', '2']]));
    }
}
