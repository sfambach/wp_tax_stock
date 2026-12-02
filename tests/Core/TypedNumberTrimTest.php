<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Quantity;

/** Stefan 2026-12-02 «leerzeichen waren das problem beim preis also immer trim vorsehen bei solchen werten». */
final class TypedNumberTrimTest extends TestCase
{
    #[Test]
    public function spaces_around_a_price_or_a_quantity_are_ignored(): void
    {
        self::assertSame('0.141', Quantity::amount(' 0,141 '));
        self::assertSame('10', Quantity::positive("10\u{00A0}"));
    }

    #[Test]
    public function the_lager_reads_a_number_as_the_modeller_does_and_keeps_its_own_rules(): void
    {
        self::assertSame('1234.5', Quantity::positive("1.234,5\u{202F}"));
        self::assertSame('4.50', Quantity::amount('4,50'));
        self::assertSame('0', Quantity::amount('0'));
    }

    #[Test]
    public function no_number_and_a_wrong_sign_are_refused(): void
    {
        foreach (['', ' ', 'abc', '-1', '0'] as $given) {
            try {
                Quantity::positive($given);
                self::fail('positive accepted ' . json_encode($given));
            } catch (\TaxmodStock\Core\StockError) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(\TaxmodStock\Core\StockError::class);
        Quantity::amount('-0,5');
    }
}
