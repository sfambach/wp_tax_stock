<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\ConsumptionByKind;

/** Live-Check 53: the report of all years is kept as plain figures and comes back the same. */
final class ConsumptionByKindFiguresTest extends TestCase
{
    #[Test]
    public function the_figures_give_back_the_same_cells_and_years(): void
    {
        $figures = ['7|2025|value' => 12.5, '7|2025|unvalued' => 1, '7|2026|value' => 3.0, '7|2026|unvalued' => 0, '9|2026|value' => 0.0, '9|2026|unvalued' => 2];
        $report  = ConsumptionByKind::fromFigures($figures);

        self::assertSame([7 => [2025 => ['value' => 12.5, 'unvalued' => 1], 2026 => ['value' => 3.0, 'unvalued' => 0]], 9 => [2026 => ['value' => 0.0, 'unvalued' => 2]]], $report->cells());
        self::assertSame(['2025', '2026'], $report->years());
        self::assertSame($figures, $report->figures());
    }

    #[Test]
    public function a_figure_of_another_shape_is_left_out(): void
    {
        self::assertSame([], ConsumptionByKind::fromFigures(['7|2025' => 1, 'x' => 2, '7|2025|other' => 3])->cells());
    }
}
