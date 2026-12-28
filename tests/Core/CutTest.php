<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\CutPlan;
use TaxmodStock\Core\CutSources;
use TaxmodStock\Core\StockError;

/** D-1328 (D9): a missing strip is cut from a longer one of the same kind; loss per cut after D-1178. */
final class CutTest extends TestCase
{
    #[Test]
    public function only_longer_strips_of_the_same_kind_are_proposed_shortest_first(): void
    {
        $kind  = CutSources::kindOf(5, null, 'p254', 'gerade', 'pm');
        $kinds = [8 => $kind, 40 => $kind, 20 => $kind, 41 => CutSources::kindOf(5, null, 'p254', 'gerade', 'stapelbar'), 42 => CutSources::kindOf(5, null, 'p254', 'abgewinkelt', 'pm'), 6 => $kind];
        $poles = [8 => 8, 40 => 40, 20 => 20, 41 => 40, 42 => 40, 6 => 6];
        $stock = [40 => [100 => [7 => 3.0]], 20 => [101 => [7 => 1.0, 9 => 2.0]], 41 => [102 => [7 => 5.0]], 42 => [103 => [7 => 5.0]], 6 => [104 => [7 => 9.0]]];

        $out = (new CutSources($kinds, $poles))->for([8 => 2.0], $stock, 9);

        self::assertSame([20, 40], array_column($out[8], 'thing'), 'shortest first; other Bauform, orientation and shorter strips never');
        self::assertSame(7, $out[8][0]['place'], 'nothing from the box it goes into');
    }

    #[Test]
    public function a_strip_without_pitch_or_orientation_gets_no_proposal(): void
    {
        self::assertNull(CutSources::kindOf(5, null, null, 'gerade', null));
        self::assertNull(CutSources::kindOf(5, null, 'p254', '', null));
        self::assertSame(CutSources::kindOf(5, null, 'p', 'o', null), CutSources::kindOf(5, '1', 'p', 'o', null), 'no rows counts as one row');
    }

    #[Test]
    public function cutting_strips_counts_loss_per_cut_and_leaves_rests(): void
    {
        $plan = CutPlan::of(3, 8, 40, 1);
        self::assertSame(1, $plan->strips);
        self::assertSame([13 => 1], $plan->rests, '40 − 3 × (8 + 1) = 13');

        $plan = CutPlan::of(5, 8, 40, 0);
        self::assertSame(1, $plan->strips);
        self::assertSame([], $plan->rests, 'five pieces use the whole strip');

        $plan = CutPlan::of(6, 10, 40, 1);
        self::assertSame(2, $plan->strips, 'three pieces fit one strip: (40 + 1) over 11');
        self::assertSame([7 => 2], $plan->rests, 'each strip leaves 40 − 3 × 11');
    }


    #[Test]
    public function a_strip_not_longer_than_the_piece_is_refused(): void
    {
        $this->expectException(StockError::class);
        CutPlan::of(1, 40, 40, 0);
    }

    #[Test]
    public function a_strip_of_another_contact_is_never_cut(): void
    {
        $kind  = CutSources::kindOf(5, null, 'p254', 'gerade', 'pm');
        $kinds = [12 => $kind, 40 => $kind, 41 => $kind];
        $poles = [12 => 12, 40 => 40, 41 => 40];
        $stock = [40 => [100 => [7 => 2.0]], 41 => [101 => [7 => 2.0]]];

        $out = (new CutSources($kinds, $poles, [12 => 'vierkant', 40 => 'rund', 41 => 'vierkant']))->for([12 => 1.0], $stock);

        self::assertSame([41], array_column($out[12], 'thing'), 'D-1724 e2e: no Vierkantstift piece from a Rundkontakt strip');
    }

    #[Test]
    public function a_generic_piece_without_contact_takes_strips_of_any_contact(): void
    {
        // Stefan 28.12.: the bill names «Buchsenleiste 1×10» without Kontaktart; Federkontakt and Rundkontakt 1×40 both give it.
        $kind  = CutSources::kindOf(5, null, 'p254', 'gerade', 'pm');
        $kinds = [10 => $kind, 40 => $kind, 41 => $kind, 42 => $kind];
        $poles = [10 => 10, 40 => 40, 41 => 40, 42 => 40];
        $stock = [40 => [100 => [7 => 2.0]], 41 => [101 => [7 => 2.0]], 42 => [102 => [7 => 2.0]]];

        $out = (new CutSources($kinds, $poles, [10 => null, 40 => 'feder', 41 => 'rund']))->for([10 => 1.0], $stock);

        self::assertSame([40, 41, 42], array_column($out[10], 'thing'), 'no Kontaktart asked: every kind gives the piece');

        $back = (new CutSources($kinds, $poles, [10 => 'feder', 40 => 'feder', 42 => null]))->for([10 => 1.0], $stock);

        self::assertSame([40], array_column($back[10], 'thing'), 'only downward: a strip without Kontaktart never gives a Federkontakt piece');
    }

    #[Test]
    public function a_length_is_found_under_its_kind_and_contact(): void
    {
        $kind = CutSources::kindOf(5, null, 'p254', 'gerade', 'pm');

        self::assertNotSame(CutSources::lengthKey($kind, 'feder'), CutSources::lengthKey($kind, 'rund'), 'a Federkontakt rest never becomes a Rundkontakt length');
        self::assertSame(CutSources::lengthKey($kind, null), CutSources::lengthKey($kind, ''));
    }

    #[Test]
    public function a_double_strip_comes_from_two_single_ones(): void
    {
        $loose = CutSources::kindOf(5, null, 'p254', 'gerade', 'pm');
        $kinds = [4 => CutSources::kindOf(5, 'r2', 'p254', 'gerade', 'pm'), 80 => CutSources::kindOf(5, 'r2', 'p254', 'gerade', 'pm'), 40 => $loose, 3 => $loose, 42 => $loose];
        $poles = [4 => 8, 80 => 80, 40 => 40, 3 => 3, 42 => 40];
        $rows  = [4 => 2, 80 => 2, 40 => 1, 3 => 1, 42 => 1];
        $stock = [80 => [100 => [7 => 1.0]], 40 => [101 => [7 => 2.0]], 3 => [102 => [7 => 9.0]], 42 => [103 => [7 => 2.0]]];

        $out = (new CutSources($kinds, $poles, [4 => 'feder', 80 => 'feder', 40 => 'feder', 3 => 'feder', 42 => 'rund'], $rows, [4 => $loose, 80 => $loose, 40 => $loose, 3 => $loose, 42 => $loose]))->for([4 => 2.0], $stock);

        self::assertSame([40, 80], array_column($out[4], 'thing'), '2×4 from 1×40 (2 per piece) or 2×40; never 1×3 nor another contact');
        self::assertSame([2, 0], array_column($out[4], 'single'));

        $kinds[6] = $kinds[4];
        $poles   += [6 => 12, 8 => 8];
        $rows    += [6 => 2, 8 => 1];
        $kinds[8] = $loose;
        $out = (new CutSources($kinds, $poles, [], $rows, [6 => $loose, 8 => $loose]))->for([6 => 1.0], [8 => [104 => [7 => 1.0]]]);
        self::assertArrayNotHasKey(6, $out, 'one 1×8 gives only one 1×6: no 2×6 from it');
    }
    /** E33 (e2e 12.12.): a source says how many pieces it gives — «1×12 aus 1×38 (1 Stück)» gives 3, asked for 4 it took two strips. */
    #[Test]
    public function a_source_says_how_many_pieces_its_strips_give(): void
    {
        $kind  = CutSources::kindOf(5, null, 'p254', 'gerade', 'pm');
        $kinds = [12 => $kind, 38 => $kind, 40 => $kind];
        $poles = [12 => 12, 38 => 38, 40 => 40];
        $stock = [38 => [200 => [7 => 1.0]], 40 => [201 => [7 => 2.0]]];

        $out   = (new CutSources($kinds, $poles))->for([12 => 4.0], $stock, 0, [38 => 1, 40 => 1]);
        $gives = array_column($out[12], 'gives', 'thing');

        self::assertSame(3, $gives[38], '38 + 1 over 12 + 1: three pieces from the one strip');
        self::assertSame(6, $gives[40], 'three pieces from each of two strips');
        self::assertSame(1, CutPlan::of($gives[38], 12, 38, 1)->strips, 'what it gives, bookCut cuts from the one strip');
        self::assertSame(2, CutPlan::of(4, 12, 38, 1)->strips, 'four would take two strips — what was refused');
    }
}
