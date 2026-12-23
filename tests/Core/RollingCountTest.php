<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\RollingCount;

final class RollingCountTest extends TestCase
{
    public function testNeverCountedFirstThenOldest(): void
    {
        $due = RollingCount::due([5 => '2026-01-10', 7 => null, 9 => '2026-12-01', 3 => '2025-06-01 10:00:00'], '2026-12-23', 300);

        self::assertSame([7, 3, 5], $due);
    }

    public function testNothingDueWithinTheCycle(): void
    {
        self::assertSame([], RollingCount::due([1 => '2026-12-22'], '2026-12-23', 365));
    }

    public function testPlaceBookedEmptyIsPendingUntilCounted(): void
    {
        $first = RollingCount::emptied([1, 2, 3], [1, 3], [], [2 => '2026-11-01'], '2026-12-23');
        self::assertSame([2 => '2026-12-23'], $first);

        self::assertSame([2 => '2026-12-23'], RollingCount::emptied([1, 3], [1, 3], $first, [2 => '2026-11-01'], '2026-12-24'));
        self::assertSame([], RollingCount::emptied([1, 3], [1, 3], $first, [2 => '2026-12-24'], '2026-12-24'));
    }

    public function testPlaceFilledAgainDropsOut(): void
    {
        self::assertSame([], RollingCount::emptied([1], [1, 2], [2 => '2026-12-20'], [], '2026-12-23'));
    }
}
