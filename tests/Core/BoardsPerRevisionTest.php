<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\BoardsPerRevision;

/** Stefan 29.12.2026: one bare board material per revision; two are a finding. */
final class BoardsPerRevisionTest extends TestCase
{
    #[Test]
    public function one_board_per_revision_is_clean(): void
    {
        self::assertSame([], BoardsPerRevision::twice([88051 => 43522, 88212 => 139512]));
    }

    #[Test]
    public function two_boards_of_one_revision_are_named(): void
    {
        self::assertSame(
            [['revision' => 139512, 'boards' => [88150, 88212], 'variant' => false]],
            BoardsPerRevision::twice([88212 => 139512, 88051 => 43522, 88150 => 139512], [88212 => ['Leiterplatte greaseweazle_4_1'], 88150 => ['Leiterplatte greaseweazle_4_1']]),
        );
    }

    #[Test]
    public function a_board_without_revision_is_no_double(): void
    {
        self::assertSame([], BoardsPerRevision::twice([88147 => 0, 88148 => 0]));
    }

    #[Test]
    public function other_names_of_one_revision_ask_for_an_own_variant(): void
    {
        self::assertSame(
            [['revision' => 43522, 'boards' => [88051, 88149], 'variant' => true]],
            BoardsPerRevision::twice([88051 => 43522, 88149 => 43522], [88051 => ['Leiterplatte nwX287_2'], 88149 => ['Leiterplatte nwX287 y BOM_PCBWay Com']]),
        );
    }

    #[Test]
    public function a_board_without_names_stays_a_suspected_double(): void
    {
        self::assertSame(
            [['revision' => 43522, 'boards' => [1, 2], 'variant' => false]],
            BoardsPerRevision::twice([1 => 43522, 2 => 43522], [1 => ['A']]),
        );
    }
}
