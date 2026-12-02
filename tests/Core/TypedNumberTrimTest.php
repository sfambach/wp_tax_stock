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
}
