<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

/** D-1182: the one way a firm is chosen in this module — the modeller's tree chooser. */
final class FirmChoice
{
    /**
     * D-1182: a firm chosen in the modeller's tree chooser — more than one level, and «New here …» creates one right there.
     *
     * Prüftor D-1850 (28.12.): an archived firm (`retired`) is left out, unless it is the one already chosen.
     *
     * @param list<array{depth: int, name: string, records: array<int, string>, node: int, retired?: array<int, true>}> $tree
     */
    public static function field(string $name, array $tree, ?int $chosen): string
    {
        foreach ($tree as $i => $row) {
            $gone = $row['retired'] ?? [];
            unset($gone[(int) $chosen], $tree[$i]['retired']);
            $tree[$i]['records'] = array_diff_key($row['records'], $gone);
        }

        return \Taxmod\WordPress\Admin\RecordPick::field($name, $tree, $chosen);
    }
}
