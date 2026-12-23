<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\Tidy;

final class TidyTest extends TestCase
{
    public function test_names_the_same_but_for_case_and_punctuation_are_doubles(): void
    {
        self::assertSame([[3, 7]], Tidy::doubles([7 => 'NE555 Timer', 3 => 'ne555  timer.', 9 => 'NE556 Timer', 4 => '']));
    }

    public function test_a_material_without_picture_or_lot_is_incomplete(): void
    {
        self::assertSame([2 => [Tidy::NO_PICTURE], 3 => [Tidy::NO_PICTURE, Tidy::NEVER_STOCKED]],
            Tidy::incomplete([1 => 'a', 2 => 'b', 3 => 'c'], [1 => 11, 2 => 0], [1 => true, 2 => true]));
    }
}
