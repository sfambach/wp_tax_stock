<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Etappe 1.2 Weg A, the data step: the values a set's lots should hold — the head 0, every piece of its sub-lots the purchase's
 * total over all pieces of the set (D-1381, Stefan 03.12.). Found 22.12.: the purchase's Einstandspreis per «1 St» (one set)
 * reached every piece, ≈ 8 900 € too much. Pure: the caller reads the lots and writes the changes as one act.
 *
 * ```mermaid
 * flowchart LR
 *   K["Kauf: Gesamt"] --> H["Kopf: 0"]
 *   K --> U["Unter-Posten: Gesamt ÷ alle Stück"]
 * ```
 */
final class SetValueRepair
{
    /**
     * @param array<int, array{purchase: int, entered: ?float}> $heads head lot → its purchase and «Wert eingegeben»
     * @param array<int, array{head: int, pieces: float, entered: ?float}> $parts sub-lot → its head, the pieces it came in with, «Wert eingegeben»
     * @param array<int, float> $totals purchase → what the set cost in all
     * @return list<array{lot: int, head: int, role: string, old: ?float, new: float}> only the lots whose value changes
     */
    public static function changes(array $heads, array $parts, array $totals): array
    {
        $pieces = [];

        foreach ($parts as $part) {
            if (isset($heads[$part['head']])) {
                $pieces[$part['head']] = ($pieces[$part['head']] ?? 0.0) + max(0.0, $part['pieces']);
            }
        }

        $out = [];

        foreach ($heads as $head => $row) {
            if (! isset($pieces[$head])) {
                continue;
            }

            if (! self::same($row['entered'], 0.0)) {
                $out[] = ['lot' => $head, 'head' => $head, 'role' => 'head', 'old' => $row['entered'], 'new' => 0.0];
            }

            if (! isset($totals[$row['purchase']])) {
                continue;
            }

            $each = round(SetReceipt::piecePrice($totals[$row['purchase']], $pieces[$head]), 6);

            foreach ($parts as $lot => $part) {
                if ($part['head'] === $head && ! self::same($part['entered'], $each)) {
                    $out[] = ['lot' => $lot, 'head' => $head, 'role' => 'part', 'old' => $part['entered'], 'new' => $each];
                }
            }
        }

        return $out;
    }

    private static function same(?float $old, float $new): bool
    {
        return $old !== null && abs($old - $new) < 0.0000005;
    }
}
