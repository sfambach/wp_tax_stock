<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stock questions (Stefan 19.12.2026, card «Ja, wie vorgeschlagen»: «alle SMD-ICs in der Bauform SOP – nicht was wir als
 * Bestand haben, sondern in den Projekten»): the materials of a group that meet the conditions on its fields, with what is
 * in stock, what is free, what is wanted or ordered and where the projects' parts lists use them. Nothing is read here;
 * the page reads once and hands it over.
 *
 * ```mermaid
 * flowchart LR
 *   G["group + conditions"] --> Q["modeller: taxmod/query"] --> M["materials"]
 *   M --> S["stock: ledger, reservations, orders"]
 *   M --> U["manufacturing: parts lists of the projects"]
 *   S --> R["one row per material"]
 *   U --> R
 * ```
 */
final class StockQuery
{
    public const SCOPE_STOCK   = 'bestand';
    public const SCOPE_PARTS   = 'stuecklisten';
    public const SCOPE_ORDERED = 'bestellt';

    public const SCOPES = [self::SCOPE_STOCK, self::SCOPE_PARTS, self::SCOPE_ORDERED];

    /** Field types a condition can be set on, and how it compares. */
    private const OPS = ['text' => 'contains', 'int' => 'eq', 'decimal' => 'eq', 'bool' => 'eq'];

    /**
     * The fields of the group a condition can be set on: a choice of a node (matched with what is below and above it, D-1477),
     * a text (contained), a whole or decimal number and a yes/no (equal). Settings and references to records are left out.
     *
     * @param array<int, array{name: string, target: int, type: string|null, kind: string, records: bool}> $fields relation → field
     * @return array<int, array{name: string, target: int, op: string}> relation → field, in the order given
     */
    public static function conditionFields(array $fields): array
    {
        $out = [];

        foreach ($fields as $relation => $field) {
            if ($field['kind'] === 'setting' || $field['records']) {
                continue;
            }

            $op = $field['type'] === 'node_ref' ? 'fits' : (self::OPS[(string) $field['type']] ?? null);

            if ($op !== null) {
                $out[(int) $relation] = ['name' => $field['name'], 'target' => (int) $field['target'], 'op' => $op];
            }
        }

        return $out;
    }

    /**
     * The conditions as the modeller's query takes them; an empty input sets none.
     *
     * @param array<int, array{name: string, target: int, op: string}> $fields from {@see conditionFields()}
     * @param array<int|string, mixed> $input relation → what was entered
     * @return list<array{field: int, op: string, value: int|string}>
     */
    public static function where(array $fields, array $input): array
    {
        $out = [];

        foreach ($fields as $relation => $field) {
            $value = trim((string) (is_scalar($input[$relation] ?? null) ? $input[$relation] : ''));

            if ($value === '') {
                continue;
            }

            if ($field['op'] === 'fits') {
                if (ctype_digit($value) && (int) $value > 0) {
                    $out[] = ['field' => $relation, 'op' => 'fits', 'value' => (int) $value];
                }

                continue;
            }

            $out[] = ['field' => $relation, 'op' => $field['op'], 'value' => $value];
        }

        return $out;
    }

    /**
     * The scopes ticked; none ticked is every material found.
     *
     * @param mixed $input the ticked scope keys
     * @return list<string>
     */
    public static function scopes(mixed $input): array
    {
        return array_values(array_intersect(self::SCOPES, array_map('strval', is_array($input) ? $input : [])));
    }

    /**
     * One row per material that has something in at least one ticked scope, by name.
     *
     * @param array<int, string> $labels material → its name
     * @param array<int, float> $stock material → in stock
     * @param array<int, float> $held material → reserved or blocked
     * @param array<int, float> $ordered material → wanted or ordered, not yet in
     * @param array<int, list<array{project: int, project_label: string, revision: int, revision_label: string, count: float}>> $usage material → where the parts lists use it
     * @param list<string> $scopes
     * @return list<array{thing: int, name: string, stock: float, free: float, ordered: float, needed: float, usage: list<array{project: int, project_label: string, revision: int, revision_label: string, count: float}>}>
     */
    public static function rows(array $labels, array $stock, array $held, array $ordered, array $usage, array $scopes): array
    {
        $out = [];

        foreach ($labels as $thing => $name) {
            $inStock = $stock[$thing] ?? 0.0;
            $uses    = $usage[$thing] ?? [];
            $coming  = $ordered[$thing] ?? 0.0;
            $has     = [self::SCOPE_STOCK => $inStock > 1e-9, self::SCOPE_PARTS => $uses !== [], self::SCOPE_ORDERED => $coming > 1e-9];

            if ($scopes !== [] && array_filter(array_intersect_key($has, array_flip($scopes))) === []) {
                continue;
            }

            $out[] = [
                'thing'   => (int) $thing,
                'name'    => $name,
                'stock'   => $inStock,
                'free'    => max(0.0, $inStock - ($held[$thing] ?? 0.0)),
                'ordered' => $coming,
                'needed'  => array_sum(array_column($uses, 'count')),
                'usage'   => $uses,
            ];
        }

        usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $out;
    }
}
