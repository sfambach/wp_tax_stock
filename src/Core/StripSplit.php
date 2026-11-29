<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * D-1596: one strip split by hand along its length into the pieces the user marked, in his order; what is left behind
 * the last piece is a piece of its own length when it reaches the minimum rest, else scrap. Rows stay (2×12 → 2×6).
 *
 * ```mermaid
 * flowchart LR
 *   L["1×40, Schwund 1"] -- "12 · ✂ · 12 · ✂" --> P["2 × 1×12"]
 *   L --> R["Rest 1×14"]
 *   L --> S["Schwund 2 Spalten"]
 * ```
 */
final class StripSplit
{
    /**
     * @param array<int, int> $pieces columns of a piece → how many one strip gives, the rest among them
     * @param int             $rest   columns left behind the last cut that go back as a piece, 0 if none
     * @param int             $scrap  columns lost per strip: one loss per cut plus a rest below the minimum
     */
    private function __construct(public readonly array $pieces, public readonly int $rest, public readonly int $scrap, public readonly int $cuts)
    {
    }

    /**
     * @param int       $columns    the strip's columns (Polzahl ÷ Reihen)
     * @param list<int> $pattern    the pieces in the order they are cut, in columns
     * @param int       $lossPerCut columns lost per cut (D-1178); a cut on the strip's end costs nothing
     * @param int       $minRest    the shortest rest that goes back (columns); a shorter one is scrap
     */
    public static function of(int $columns, array $pattern, int $lossPerCut = 0, int $minRest = 1): self
    {
        $loss = max(0, $lossPerCut);
        $min  = max(1, $minRest);

        if ($columns < 2 || $pattern === []) {
            throw StockError::cutNotPossible(0, $columns);
        }

        $used = 0;

        foreach ($pattern as $piece) {
            if ($piece < 1) {
                throw StockError::cutNotPossible($piece, $columns);
            }

            $used += $piece;
        }

        $cuts = count($pattern);
        $left = $columns - $used - $cuts * $loss;

        // The last piece reaches the strip's end: no cut behind it, so no loss there.
        if ($left <= 0 && $left + $loss === 0) {
            $cuts--;
            $left = 0;
        }

        // Longer than the strip, or one piece the whole strip long (no split at all).
        if ($left < 0 || $cuts === 0) {
            throw StockError::cutNotPossible($used, $columns);
        }

        $pieces = [];

        foreach ($pattern as $piece) {
            $pieces[$piece] = ($pieces[$piece] ?? 0) + 1;
        }

        $rest  = $left >= $min ? $left : 0;
        $scrap = $cuts * $loss + ($left - $rest);

        if ($rest > 0) {
            $pieces[$rest] = ($pieces[$rest] ?? 0) + 1;
        }

        krsort($pieces);

        return new self($pieces, $rest, $scrap, $cuts);
    }
}
