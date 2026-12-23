<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\WhereUsed;

/** Stage 1.3: a material's parts-list positions named with revision, board and project. */
final class WhereUsedTest extends TestCase
{
    #[Test]
    public function each_position_names_its_revision_board_and_project(): void
    {
        // 74ACT00 22.12.: in two revisions of one board, and once in a board no project names.
        $rows = WhereUsed::rows([31, 32, 33], [21 => [30, 31], 22 => [32], 23 => [33]], [11 => [21, 22], 12 => [23]], [1 => [11]], [31 => 2.0, 32 => 1.0]);

        self::assertSame(['project' => 1, 'board' => 11, 'revision' => 21, 'position' => 31, 'count' => 2.0], $rows[0]);
        self::assertSame([1, 11, 22], [$rows[1]['project'], $rows[1]['board'], $rows[1]['revision']]);
        self::assertSame([0, 12, 23, 0.0], [$rows[2]['project'], $rows[2]['board'], $rows[2]['revision'], $rows[2]['count']], 'a board without project stays, unnamed');
    }

    #[Test]
    public function a_position_no_revision_holds_is_still_listed(): void
    {
        self::assertSame([['project' => 0, 'board' => 0, 'revision' => 0, 'position' => 40, 'count' => 0.0]], WhereUsed::rows([40], [], [], [], []));
    }
}
