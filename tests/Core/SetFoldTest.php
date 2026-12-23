<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\SetFold;

final class SetFoldTest extends TestCase
{
    #[Test]
    public function a_set_and_its_parts_are_one_block(): void
    {
        $rows   = [[1, 10, 1.0], [1, 20, 1.0], [1, 21, 5.0], [1, 22, 5.0], [1, 30, 2.0]];
        $blocks = SetFold::blocks($rows, [21 => 20, 22 => 20]);

        self::assertSame([[[1, 10, 1.0]], [[1, 20, 1.0], [1, 21, 5.0], [1, 22, 5.0]], [[1, 30, 2.0]]], $blocks);
    }

    #[Test]
    public function a_page_never_ends_between_head_and_parts(): void
    {
        $rows   = [];
        $partOf = [];

        for ($lot = 1; $lot <= 49; $lot++) {
            $rows[] = [1, $lot, 1.0];
        }
        $rows[] = [1, 100, 1.0];
        for ($part = 101; $part <= 111; $part++) {
            $rows[]          = [1, $part, 5.0];
            $partOf[$part] = 100;
        }

        $blocks = SetFold::blocks($rows, $partOf);
        $first  = array_merge([], ...array_slice($blocks, 0, 50));

        self::assertCount(50, $blocks);
        self::assertCount(61, $first);
        self::assertSame(111, $first[60][1]);
    }

    #[Test]
    public function without_sets_each_row_is_its_own_block(): void
    {
        self::assertSame([[[1, 1, 1.0]], [[2, 2, 1.0]]], SetFold::blocks([[1, 1, 1.0], [2, 2, 1.0]], []));
    }
}
