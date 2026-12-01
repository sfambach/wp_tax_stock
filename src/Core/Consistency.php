<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * What in the stock's bookings does not add up — read only, nothing is put right here (his word 2026-11-30 19:16 «Das darf nicht passieren»).
 *
 * Stock is never stored, it is the sum of the lines (D-956), so a sum cannot disagree with itself. What can go wrong is the lines:
 * a booking that ran twice, an Umbuchung whose «−» and «+» do not meet, a lot below nothing at a place, a line that belongs to no
 * Vorgang or to no lot. Corrections go as a card through the WP upload, never from here.
 *
 * ```mermaid
 * flowchart LR
 *   V["Vorgänge · Positionen · Posten"] --> N["below nothing at a place"]
 *   V --> U["Umbuchung ≠ 0"]
 *   V --> D["same kind · day · reference · lines → suspected double"]
 *   V --> O["line without lot / without Vorgang"]
 * ```
 */
final class Consistency
{
    private const NOTHING = 0.0000001;

    public function __construct(
        private readonly Structure $s,
        private readonly Table $lots,
        private readonly Table $lines,
        private readonly Table $transactions,
    ) {
    }

    /**
     * @param string $since Y-m-d: Vorgänge of this day and later are compared; the stock below nothing is always the whole of it
     * @return array{negative: list<array{lot: int, place: int, quantity: float}>, unbalanced: list<array{deal: int, date: string, lot: int, sum: float}>, doubles: list<array{deals: list<int>, kind: int, date: string, reference: int, lines: int}>, orphans: list<array{line: int, reason: string}>}
     */
    public function findings(string $since): array
    {
        return [
            'negative'   => $this->negative(),
            'unbalanced' => $this->unbalanced($since),
            'doubles'    => $this->doubles($since),
            'orphans'    => $this->orphans(),
        ];
    }

    /** @return list<array{lot: int, place: int, quantity: float}> */
    private function negative(): array
    {
        $ledger = new Ledger($this->s, $this->lots, $this->lines, $this->transactions);
        $out    = [];

        foreach ($ledger->misplaced() as $lot) {
            foreach ($ledger->placesOf($lot) as $place => $quantity) {
                if ($quantity < -self::NOTHING) {
                    $out[] = ['lot' => $lot, 'place' => (int) $place, 'quantity' => round($quantity, 6)];
                }
            }
        }

        return $out;
    }

    /**
     * An Umbuchung takes at one place what it puts at another: per lot its lines add up to nothing.
     *
     * @return list<array{deal: int, date: string, lot: int, sum: float}>
     */
    private function unbalanced(string $since): array
    {
        $kinds = array_filter([
            $this->s->hasValue('kind_transfer') ? $this->s->value('kind_transfer') : 0,
            $this->s->hasValue('kind_relocation') ? $this->s->value('kind_relocation') : 0,
        ]);
        $out = [];

        foreach ($this->dealsSince($since) as $deal => $date) {
            if (! in_array($this->kindOf($deal), $kinds, true)) {
                continue;
            }

            $sums  = [];
            $first = [];

            // Per material, not per lot: lots of one material put together («P-1 → P-2 (zusammengelegt)», 14.11.) move nothing away.
            foreach ($this->linesOf($deal) as $line) {
                $lot = (int) $this->lines->first($line, $this->s->field('line_lot'));

                if ($lot <= 0) {
                    continue;
                }

                $thing          = (int) $this->lots->first($lot, $this->s->field('lot_thing'));
                $sums[$thing]   = ($sums[$thing] ?? 0.0) + (float) $this->lines->first($line, $this->s->field('line_quantity'));
                $first[$thing] ??= $lot;
            }

            foreach ($sums as $thing => $sum) {
                if (abs($sum) > self::NOTHING) {
                    $out[] = ['deal' => $deal, 'date' => $date, 'lot' => $first[$thing], 'sum' => round($sum, 6)];
                }
            }
        }

        return $out;
    }

    /**
     * Two Vorgänge of the same kind, the same day and the same reference whose lines are the same lots, quantities and places:
     * what a second click books. A suspicion, not a verdict — the same booking can be meant twice.
     *
     * @return list<array{deals: list<int>, kind: int, date: string, reference: int, lines: int}>
     */
    private function doubles(string $since): array
    {
        $groups  = [];
        $meta    = [];
        $mirrors = [];

        foreach ($this->dealsSince($since) as $deal => $date) {
            $signature = $this->signatureOf($deal);

            if ($signature === []) {
                continue;
            }

            // The title and the moved box belong to the booking: «74F245» and «74F245 Rest», or two boxes moved alike, are two acts.
            $key            = implode('|', [$this->kindOf($deal), $date, $this->referenceOf($deal), $this->textOf($deal, 'label'), $this->textOf($deal, 'transaction_carrier'), implode(',', $signature)]);
            $groups[$key][] = $deal;
            $mirrors[$key]  = implode('|', [$this->kindOf($deal), $date, $this->referenceOf($deal), $this->textOf($deal, 'label'), $this->textOf($deal, 'transaction_carrier'), implode(',', $this->signatureOf($deal, -1.0))]);
            $meta[$key]     = ['kind' => $this->kindOf($deal), 'date' => $date, 'reference' => $this->referenceOf($deal), 'lines' => count($signature)];
        }

        $out = [];

        foreach ($groups as $key => $deals) {
            // A booking taken back with its mirror (Fertigung «zurück in Bau» 17.11.: −9, +9, −9, +9, −9) stands once: only what is
            // left over the mirrors is a double.
            $mirror = $groups[$mirrors[$key] ?? ''] ?? [];

            if (count($deals) - count($mirror) > 1) {
                sort($deals);
                $out[] = ['deals' => $deals] + $meta[$key];
            }
        }

        return $out;
    }

    /** @return list<array{line: int, reason: string}> reason `no_lot` or `no_deal` */
    private function orphans(): array
    {
        $held = [];

        foreach ($this->transactions->ids() as $deal) {
            foreach ($this->linesOf($deal) as $line) {
                $held[$line] = true;
            }
        }

        $out = [];

        foreach ($this->lines->ids() as $line) {
            $lot = (int) $this->lines->first($line, $this->s->field('line_lot'));

            // A line of a Vorgang that names a material instead of a lot (a reservation of D-1083) is not an orphan.
            if ($lot > 0 && ! $this->lots->has($lot)) {
                $out[] = ['line' => $line, 'reason' => 'no_lot'];
            } elseif (! isset($held[$line])) {
                $out[] = ['line' => $line, 'reason' => 'no_deal'];
            }
        }

        return $out;
    }

    /** @return array<int, string> Vorgang → its day, only those of `$since` and later */
    private function dealsSince(string $since): array
    {
        $out = [];

        foreach ($this->transactions->ids() as $deal) {
            $date = substr((string) $this->transactions->first($deal, $this->s->field('transaction_date')), 0, 10);

            if ($date !== '' && strcmp($date, $since) >= 0) {
                $out[$deal] = $date;
            }
        }

        return $out;
    }

    /** @return list<int> */
    private function linesOf(int $deal): array
    {
        return array_values(array_filter(array_map('intval', $this->transactions->all($deal, $this->s->field('transaction_lines'))), fn (int $line): bool => $this->lines->has($line)));
    }

    private function kindOf(int $deal): int
    {
        return (int) $this->transactions->first($deal, $this->s->field('transaction_kind'));
    }

    private function referenceOf(int $deal): int
    {
        foreach (['transaction_reference', 'transaction_order'] as $field) {
            if ($this->s->hasField($field)) {
                $reference = (int) $this->transactions->first($deal, $this->s->field($field));

                if ($reference > 0) {
                    return $reference;
                }
            }
        }

        return 0;
    }

    private function textOf(int $deal, string $field): string
    {
        return $this->s->hasField($field) ? (string) $this->transactions->first($deal, $this->s->field($field)) : '';
    }

    /** @return list<string> the lines as «lot:quantity:place», sorted — two Vorgänge with the same list booked the same */
    private function signatureOf(int $deal, float $sign = 1.0): array
    {
        $place = $this->s->hasField('line_location') ? $this->s->field('line_location') : null;
        $out   = [];

        foreach ($this->linesOf($deal) as $line) {
            $out[] = implode(':', [
                (int) $this->lines->first($line, $this->s->field('line_lot')),
                $sign * (float) $this->lines->first($line, $this->s->field('line_quantity')),
                $place === null ? 0 : (int) $this->lines->first($line, $place),
            ]);
        }

        sort($out);

        return $out;
    }
}
