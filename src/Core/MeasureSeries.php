<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * N6 (2.0, Idealbild «Messreihen»): the measured values of a material's pieces side by side — a column per measured step
 * (instruction and unit), a row per lot with the value of its latest test, and per column the smallest, largest and mean value.
 * Steps without a number (ok/not ok, firmware) stay out. Pure.
 */
final class MeasureSeries
{
    /**
     * @param array<int, list<array{date: string, steps: list<array{instruction: string, value: ?float, unit: int}>}>> $protocols lot → protocols, oldest first
     * @return array{columns: list<array{instruction: string, unit: int, min: float, max: float, mean: float, count: int}>, rows: array<int, array<int, array{value: float, date: string, tests: int}>>}
     */
    public static function of(array $protocols): array
    {
        $columns = [];
        $rows    = [];

        foreach ($protocols as $lot => $list) {
            foreach ($list as $protocol) {
                foreach ($protocol['steps'] as $step) {
                    if ($step['value'] === null) {
                        continue;
                    }

                    $key = $step['instruction'] . "\0" . $step['unit'];
                    $col = $columns[$key] ??= count($columns);
                    $old = $rows[$lot][$col] ?? null;
                    // The latest test wins; the count says how many tests measured it.
                    $rows[$lot][$col] = ['value' => (float) $step['value'], 'date' => $protocol['date'], 'tests' => ($old['tests'] ?? 0) + 1];
                }
            }
        }

        $out = [];

        foreach ($columns as $key => $col) {
            [$instruction, $unit] = explode("\0", $key);
            $values = array_values(array_filter(array_map(static fn (array $row): ?float => $row[$col]['value'] ?? null, $rows), static fn (?float $v): bool => $v !== null));
            $out[]  = ['instruction' => $instruction, 'unit' => (int) $unit, 'min' => min($values), 'max' => max($values), 'mean' => array_sum($values) / count($values), 'count' => count($values)];
        }

        return ['columns' => $out, 'rows' => $rows];
    }
}
