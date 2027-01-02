<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 02.01.2027 «warum denn eine Revision? Wie können wir denn ein Material an Revision zuweisen?»: a board revision is a
 * plan, not a material. Stock is kept at the bare board («für Revision») or at the finished material («Revision»), each of
 * which points at the revision (replaces D-1388 «Platinen als Revision lagern»). Pure: which revisions a write would make the
 * material of a lot, a stock record or a booking line. Moving an old case away, or booking out of it, names no revision and
 * passes.
 */
final class RevisionAsMaterial
{
    /**
     * @param list<array<string, mixed>> $changes the modeller write
     * @param list<int>                  $fields  relation ids naming a material (lot, stock record, booking line)
     * @param array<int, true>           $revisions every board revision
     * @param bool                       $any     only whether a watched field is written at all (the revisions are not read
     *                                            then, so a booking that names no material costs no query)
     * @return list<int> the revisions named there, ascending; empty: the write may go; with $any [0] for «a field is written»
     */
    public static function named(array $changes, array $fields, array $revisions, bool $any = false): array
    {
        if ($fields === [] || $revisions === []) {
            return [];
        }

        $watched = array_fill_keys(array_map('strval', $fields), true);
        $found   = [];

        foreach ($changes as $change) {
            if (($change['op'] ?? '') !== 'set_values' || ! is_array($change['values'] ?? null)) {
                continue;
            }

            foreach ($change['values'] as $relation => $value) {
                if (! isset($watched[(string) $relation])) {
                    continue;
                }

                if ($any) {
                    return [0];
                }

                $values = is_array($value) ? (array) ($value['values'] ?? $value) : [$value];

                foreach ($values as $one) {
                    $id = is_scalar($one) ? (int) $one : 0;

                    if ($id > 0 && isset($revisions[$id])) {
                        $found[$id] = $id;
                    }
                }
            }
        }

        sort($found);

        return array_values($found);
    }
}
