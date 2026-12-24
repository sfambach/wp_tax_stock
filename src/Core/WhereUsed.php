<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stage 1.3 «Wo verwendet» (Stefan 22.12., 74ACT00): each parts-list position of a material with its revision, board and
 * project — the chain project › board › revision › position read upwards. Pure: the caller reads the records.
 */
final class WhereUsed
{
    /**
     * @param list<int>               $positions the positions naming the material
     * @param array<int, list<int>>   $revisions revision → its positions
     * @param array<int, list<int>>   $boards    board → its revisions
     * @param array<int, list<int>>   $projects  project → its boards
     * @param array<int, float>       $counts    position → pieces per board
     * @return list<array{project: int, board: int, revision: int, position: int, count: float}>
     */
    public static function rows(array $positions, array $revisions, array $boards, array $projects, array $counts): array
    {
        $owner = static function (array $parents, int $child): int {
            foreach ($parents as $parent => $children) {
                if (in_array($child, $children, true)) {
                    return (int) $parent;
                }
            }

            return 0;
        };
        $out = [];

        foreach ($positions as $position) {
            $revision = $owner($revisions, $position);
            $board    = $revision > 0 ? $owner($boards, $revision) : 0;
            $out[]    = [
                'project'  => $board > 0 ? $owner($projects, $board) : 0,
                'board'    => $board,
                'revision' => $revision,
                'position' => $position,
                'count'    => $counts[$position] ?? 0.0,
            ];
        }

        return $out;
    }
}
