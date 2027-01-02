<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The work of ordering bare boards (Stefan 02.01.2027, card «0,5 h je Bestellung»): once per purchase order, hours × hourly wage,
 * spread over the order's bare-board purchases by their quantity. Each purchase holds its part as «Arbeit anteilig», which the model
 * adds to the landed price like the shares of shipping and fees (D-1022), so the lot's value and the offer price carry it.
 *
 * ```mermaid
 * flowchart LR
 *   E["Wareneingang mit Leerplatine"] --> Q{"Bestellung hat schon Arbeit?"}
 *   Q -->|nein| V["Stunden × Lohn, nach Stückzahl auf die Platinen-Positionen"]
 *   V --> L["Arbeit anteilig → Einstandspreis"]
 * ```
 */
final class BoardLabor
{
    /** `apply_filters(BoardLabor::FILTER, null)` → {wage, hours} from the manufacturing module; none: nothing is added. */
    public const FILTER = 'taxmod_manufacturing_board_labor';

    /**
     * The cents of the whole work on each purchase: by quantity, the first takes what rounding leaves over, so the sum stays.
     *
     * @param array<int, float> $boards purchase → quantity bought
     * @return array<int, int> purchase → cents (none below one cent)
     */
    public static function shares(array $boards, float $wage, float $hours): array
    {
        $cents = (int) round(max(0.0, $wage) * max(0.0, $hours) * 100);
        $total = array_sum(array_map(static fn (float $q): float => max(0.0, $q), $boards));

        if ($cents === 0 || $boards === []) {
            return [];
        }

        $weights = $total > 0.0 ? array_map(static fn (float $q): float => max(0.0, $q) / $total, $boards) : array_fill_keys(array_keys($boards), 1 / count($boards));
        $out     = array_map(static fn (float $w): int => (int) floor($cents * $w), $weights);
        $out[(int) array_key_first($out)] += $cents - array_sum($out);

        return array_filter($out, static fn (int $c): bool => $c > 0);
    }

    /**
     * Euros in the purchase's currency: × the frozen ECB quote (1 EUR = quote units, D-966) where the purchase is in another one;
     * null where it is and no quote is known — then nothing is written rather than a sum the model cannot add.
     */
    public static function inCurrency(int $cents, bool $euro, ?string $quote): ?string
    {
        if ($euro) {
            return number_format($cents / 100, 2, '.', '');
        }

        if (! is_numeric($quote) || (float) $quote <= 0.0) {
            return null;
        }

        return number_format($cents / 100 * (float) $quote, 4, '.', '');
    }
}
