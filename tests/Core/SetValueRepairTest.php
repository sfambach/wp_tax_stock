<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\SetValueRepair;

/** Etappe 1.2 Weg A: a set's head is worth 0, each piece the purchase's total over all pieces. */
final class SetValueRepairTest extends TestCase
{
    #[Test]
    public function one_set_bought_as_one_piece_spreads_its_price_over_all_pieces(): void
    {
        // JST-XH 22.12.: 1 St à 7,99 € = 460 pieces in two kinds; each piece had 7,99 €.
        $changes = SetValueRepair::changes(
            [10 => ['purchase' => 5, 'entered' => 7.99]],
            [11 => ['head' => 10, 'pieces' => 300.0, 'entered' => 7.99], 12 => ['head' => 10, 'pieces' => 160.0, 'entered' => null]],
            [5 => 7.99]
        );

        self::assertSame(['lot' => 10, 'head' => 10, 'role' => 'head', 'old' => 7.99, 'new' => 0.0], $changes[0]);
        self::assertSame([11, 12], array_column(array_slice($changes, 1), 'lot'));
        self::assertSame([0.017370, 0.017370], array_column(array_slice($changes, 1), 'new'));
    }

    #[Test]
    public function right_values_stay_and_a_head_without_parts_or_price_is_left_alone(): void
    {
        $right = SetValueRepair::changes(
            [10 => ['purchase' => 5, 'entered' => 0.0]],
            [11 => ['head' => 10, 'pieces' => 20.0, 'entered' => 0.5295]],
            [5 => 10.59]
        );
        $alone = SetValueRepair::changes([20 => ['purchase' => 6, 'entered' => 3.0]], [], [6 => 3.0]);
        $price = SetValueRepair::changes([30 => ['purchase' => 7, 'entered' => 0.0]], [31 => ['head' => 30, 'pieces' => 5.0, 'entered' => 1.0]], []);

        self::assertSame([], $right, 'Drehgeber 10 sets à 2 pieces: 10,59 € ÷ 20 already right');
        self::assertSame([], $alone, 'a lot no part names is no set head');
        self::assertSame([], $price, 'without the purchase total a part keeps its value');
    }
}
