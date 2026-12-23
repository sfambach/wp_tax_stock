<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Ai\Budget;

final class AiBudgetTest extends TestCase
{
    public function test_a_new_month_starts_at_nothing(): void
    {
        $budget = new Budget(5.0, ['month' => '2026-11', 'euro' => 9.0], '2026-12');

        self::assertSame(0.0, $budget->spent());
        self::assertTrue($budget->allows());
    }

    public function test_the_limit_stops_further_calls_and_no_limit_means_off(): void
    {
        self::assertFalse((new Budget(5.0, ['month' => '2026-12', 'euro' => 5.0], '2026-12'))->allows());
        self::assertFalse((new Budget(0.0, [], '2026-12'))->allows());
    }

    public function test_cost_and_usage_after_a_call(): void
    {
        $cost = Budget::cost(2000, 500, 3.0, 15.0);

        self::assertEqualsWithDelta(0.0135, $cost, 1e-9);
        self::assertSame(['month' => '2026-12', 'euro' => 1.0135], (new Budget(5.0, ['month' => '2026-12', 'euro' => 1.0], '2026-12'))->after($cost));
    }
}
