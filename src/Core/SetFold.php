<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Plan 1.1 P1 (Earth 23.12.: the set lay on page 3 of a place of 132 lots): a set's head and its folded parts are one block,
 * so a page never ends between them — parts on a page without their head could never be opened.
 */
final class SetFold
{
    /**
     * @param list<array{0: int, 1: int, 2: float}> $rows   rows in order, parts right after their head
     * @param array<int, int>                         $partOf part lot → head lot
     * @return list<list<array{0: int, 1: int, 2: float}>> one block per visible row: the row and the parts that follow it
     */
    public static function blocks(array $rows, array $partOf): array
    {
        $blocks = [];

        foreach ($rows as $row) {
            $head = $partOf[(int) $row[1]] ?? 0;

            if ($head > 0 && $blocks !== [] && (int) $blocks[array_key_last($blocks)][0][1] === $head) {
                $blocks[array_key_last($blocks)][] = $row;
                continue;
            }

            $blocks[] = [$row];
        }

        return $blocks;
    }
}
