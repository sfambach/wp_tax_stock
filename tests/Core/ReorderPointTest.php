<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\ReorderPoint;

final class ReorderPointTest extends TestCase
{
    public function testLeadTimeRaisesThePoint(): void
    {
        self::assertSame(15.0, ReorderPoint::point(10.0, 0.5, 9));
        self::assertSame(10.0, ReorderPoint::point(10.0, 0.0, 9));
        self::assertSame(0.0, ReorderPoint::point(0.0, 2.0, 9));
    }

    public function testMinimumOrderQuantityWins(): void
    {
        self::assertSame(100, ReorderPoint::quantity(15.0, 3.0, 0.0, 100.0));
        self::assertSame(12, ReorderPoint::quantity(15.0, 3.0, 0.0, 10.0));
        self::assertSame(1, ReorderPoint::quantity(15.0, 20.0, 0.0));
    }

    public function testShortestNamedLeadTimeCounts(): void
    {
        self::assertSame(['lead' => 3, 'moq' => 50.0], ReorderPoint::terms([['lead' => 0, 'moq' => 1.0], ['lead' => 14, 'moq' => 0.0], ['lead' => 3, 'moq' => 50.0]]));
        self::assertSame(['lead' => 0, 'moq' => 5.0], ReorderPoint::terms([['lead' => 0, 'moq' => 5.0]]));
        self::assertSame(['lead' => 0, 'moq' => 0.0], ReorderPoint::terms([]));
    }
}
