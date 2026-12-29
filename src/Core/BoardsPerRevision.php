<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 29.12.2026: one bare board material per revision, whichever fab it was ordered from. Two board materials naming the
 * same revision are a finding of the stock check, never merged silently — a variant of a board is a revision of its own.
 * When the boards came under other names (the Gerber file of the order, e.g. «nwX287» and «nwX287_2»), it is rather a variant
 * of its own that lacks its revision: that is said as «own variant?», not as a double. Pure: it groups board → revision.
 */
final class BoardsPerRevision
{
    /**
     * @param array<int, int> $revisionOf board material id → revision id (0: none)
     * @param array<int, list<string>> $namesOf board material id → the names it was bought under (its stock records)
     * @return list<array{revision: int, boards: list<int>, variant: bool}> each revision with more than one board, boards
     *         ascending; variant: the boards were bought under different names
     */
    public static function twice(array $revisionOf, array $namesOf = []): array
    {
        $boards = [];

        foreach ($revisionOf as $board => $revision) {
            if ($revision > 0) {
                $boards[$revision][] = (int) $board;
            }
        }

        ksort($boards);
        $out = [];

        foreach ($boards as $revision => $list) {
            if (count($list) > 1) {
                sort($list);
                $out[] = ['revision' => (int) $revision, 'boards' => $list, 'variant' => self::namedApart($list, $namesOf)];
            }
        }

        return $out;
    }

    /**
     * Whether no name is shared between the boards: each board's names (trimmed, any case) against the others'.
     *
     * @param list<int> $boards
     * @param array<int, list<string>> $namesOf
     */
    private static function namedApart(array $boards, array $namesOf): bool
    {
        $seen = [];

        foreach ($boards as $board) {
            $names = array_unique(array_filter(array_map(static fn (string $n): string => mb_strtolower(trim($n)), $namesOf[$board] ?? []), static fn (string $n): bool => $n !== ''));

            if ($names === []) {
                return false;
            }

            if (array_intersect($names, $seen) !== []) {
                return false;
            }

            $seen = array_merge($seen, $names);
        }

        return true;
    }
}
