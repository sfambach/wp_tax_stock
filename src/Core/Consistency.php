<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * What in the stock's bookings does not add up — read only, nothing is put right here (his word 2026-11-30 19:16 «Das darf nicht passieren»).
 *
 * Stock is never stored, it is the sum of the lines (D-956), so a sum cannot disagree with itself. What can go wrong is the lines:
 * a booking that ran twice, an Umbuchung whose «−» and «+» do not meet, a lot below nothing at a place, a line that belongs to no
 * Vorgang or to no lot. Since W1-06 also the three patterns of the double-booking review of 02.12.: a purchase that came in more
 * often than it was bought, goods still on a Wareneingang place that were stored again as another lot, and the same purchase
 * entered twice. Corrections are booked by a person from the findings list (a Korrektur or a Storno), never from here.
 *
 * ```mermaid
 * flowchart LR
 *   V["Vorgänge · Positionen · Posten"] --> N["below nothing at a place"]
 *   V --> U["Umbuchung ≠ 0"]
 *   V --> D["same kind · day · reference · lines → suspected double"]
 *   V --> O["line without lot / without Vorgang"]
 *   K["Käufe · Bestellungen"] --> B["received more than bought"]
 *   K --> I["on a Wareneingang place and stored again"]
 *   K --> S["same material · day · quantity twice"]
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
        private readonly ?Table $purchases = null,
        private readonly ?Table $orders = null,
        /** @var list<int> the places with the function «Wareneingang», those inside them included */
        private readonly array $inboundPlaces = [],
    ) {
    }

    /** Every kind of finding, in the order the findings list shows them. */
    public const KINDS = ['negative', 'unbalanced', 'doubles', 'orphans', 'overbooked', 'import_and_stored', 'same_purchase'];

    /**
     * @param string $since Y-m-d: Vorgänge of this day and later are compared; the stock below nothing is always the whole of it
     * @return array{negative: list<array{lot: int, place: int, quantity: float}>, unbalanced: list<array{deal: int, date: string, lot: int, sum: float}>, doubles: list<array{deals: list<int>, kind: int, date: string, reference: int, lines: int}>, orphans: list<array{line: int, reason: string}>, overbooked: list<array{purchase: int, thing: int, bought: float, received: float, lots: list<int>}>, import_and_stored: list<array{thing: int, lot: int, place: int, quantity: float, purchase: int, stored: list<int>}>, same_purchase: list<array{purchases: list<int>, thing: int, date: string, quantity: float}>}
     */
    public function findings(string $since): array
    {
        $ledger = new Ledger($this->s, $this->lots, $this->lines, $this->transactions);

        return [
            'negative'          => $this->negative($ledger),
            'unbalanced'        => $this->unbalanced($since),
            'doubles'           => $this->doubles($since),
            'orphans'           => $this->orphans(),
            'overbooked'        => $this->overbooked(),
            'import_and_stored' => $this->importAndStored($ledger),
            'same_purchase'     => $this->samePurchase(),
        ];
    }

    /** @return list<array{lot: int, place: int, quantity: float}> */
    private function negative(Ledger $ledger): array
    {
        $out = [];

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
        // Prüftor 04.12. (D-1701): a Vorgang a Storno took back whole, and that Storno, stand for nothing — «Zurück in Bau» and a
        // second «Bestücken und abschließen» is one consumption, not two.
        $paired  = (new Storno($this->s))->pairedLines($this->lines);

        foreach ($this->dealsSince($since) as $deal => $date) {
            $signature = $this->signatureOf($deal);
            $own       = $this->linesOf($deal);

            if ($signature === [] || ($own !== [] && array_diff_key(array_flip($own), $paired) === [])) {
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

    /**
     * What came in on the lots of a purchase — receipts and counts that name it as origin, a Storno and what it cancels left
     * out — against what was bought: the purchase's quantity, in pieces since D-1646 counts a pack bought in pieces before the
     * receipt reads it. More is the third cause of the review of 02.12.: stored as a new lot instead of moving the import lot.
     *
     * @return list<array{purchase: int, thing: int, bought: float, received: float, lots: list<int>}>
     */
    private function overbooked(): array
    {
        if ($this->purchases === null || ! $this->s->hasField('purchase_quantity')) {
            return [];
        }

        $intakeKinds = [$this->s->value('kind_receipt'), $this->s->value('kind_count')];
        $cancelled   = (new Storno($this->s))->pairedLines($this->lines);
        $received    = [];
        $lotsOf      = [];

        $count       = $this->s->value('kind_count');
        // Beta 1.0.1 (S08, overbooked 11 → 12): a set's head holds the sets, its sub-lots the pieces the purchase counts (D-1381) —
        // the head brought nothing in on top.
        $heads       = [];
        if ($this->s->hasField('lot_from_set')) {
            foreach ($this->lots->ids() as $id) {
                $from = (int) ($this->lots->first($id, $this->s->field('lot_from_set')) ?? 0);
                if ($from > 0) {
                    $heads[$from] = true;
                }
            }
        }

        foreach ($this->transactions->ids() as $deal) {
            $kind = $this->kindOf($deal);

            if (! in_array($kind, $intakeKinds, true)) {
                continue;
            }

            foreach ($this->linesOf($deal) as $line) {
                $lot      = (int) $this->lines->first($line, $this->s->field('line_lot'));
                $quantity = (float) $this->lines->first($line, $this->s->field('line_quantity'));
                $purchase = $lot > 0 && $this->lots->has($lot) ? $this->purchaseOf($lot) : 0;

                if (isset($cancelled[$line]) || $purchase <= 0 || isset($heads[$lot])) {
                    continue;
                }

                // Ü1 (Bestellposition 137323, 18.12.): a count that takes pieces of the purchase off one lot and books them onto a
                // lot of the right material, both naming the purchase, moved them — it brought nothing in. A count's minus counts
                // against the purchase; a receipt's own minus stays out, as before.
                if ($quantity < -self::NOTHING && $kind === $count) {
                    $received[$purchase] = ($received[$purchase] ?? 0.0) + $quantity;

                    continue;
                }

                if ($quantity <= self::NOTHING) {
                    continue;
                }

                $received[$purchase]     = ($received[$purchase] ?? 0.0) + $quantity;
                $lotsOf[$purchase][$lot] = true;
            }
        }

        $out = [];
        ksort($received);

        foreach ($received as $purchase => $quantity) {
            if (! isset($lotsOf[$purchase])) {
                continue;
            }

            $bought = (float) $this->purchases->first($purchase, $this->s->field('purchase_quantity'));
            $lots   = array_keys($lotsOf[$purchase]);
            sort($lots);
            $thing  = $this->thingOfLot($lots[0]);

            // A purchase without a quantity says nothing about how much came in.
            if ($bought > self::NOTHING && $quantity > $bought + self::NOTHING) {
                $out[] = ['purchase' => $purchase, 'thing' => $thing, 'bought' => round($bought, 6), 'received' => round($quantity, 6), 'lots' => $lots];
            }
        }

        return $out;
    }

    /**
     * A lot that still lies on a Wareneingang place while the same material lies stored as another lot of the same purchase, or
     * as a lot of no purchase counted on or after the day the import lot came in: the goods stored again instead of moved.
     * Part of a lot stored and the rest still on the inbound place is one lot, no finding (03.12.: «Teil-eingelagert ist kein
     * Doppel»); an older lot of another purchase is stock of its own.
     *
     * @return list<array{thing: int, lot: int, place: int, quantity: float, purchase: int, stored: list<int>}>
     */
    private function importAndStored(Ledger $ledger): array
    {
        if ($this->inboundPlaces === []) {
            return [];
        }

        $inbound  = array_flip($this->inboundPlaces);
        $imported = [];
        $stored   = [];

        foreach ($ledger->stockByPlace() as $lot => $places) {
            $thing = $this->thingOfLot($lot);

            foreach ($places as $place => $quantity) {
                if (isset($inbound[$place])) {
                    if ($this->purchaseOf($lot) > 0) {
                        $imported[$thing][] = [$lot, $place, $quantity];
                    }
                } else {
                    $stored[$thing][$lot] = true;
                }
            }
        }

        ksort($imported);
        $out = [];

        foreach ($imported as $thing => $rows) {
            foreach ($rows as [$lot, $place, $quantity]) {
                $purchase = $this->purchaseOf($lot);
                $since    = $this->dateOfLot($lot);
                $again    = array_values(array_filter(array_keys($stored[$thing] ?? []), fn (int $other): bool => $other !== $lot
                    && ($this->purchaseOf($other) === $purchase || ($this->purchaseOf($other) === 0 && strcmp($this->dateOfLot($other), $since) >= 0))));

                if ($again !== []) {
                    sort($again);
                    $out[] = ['thing' => $thing, 'lot' => $lot, 'place' => (int) $place, 'quantity' => round($quantity, 6), 'purchase' => $purchase, 'stored' => $again];
                }
            }
        }

        return $out;
    }

    /**
     * Two received purchases of the same material, the same day and the same quantity, in different orders or without one: the
     * same purchase entered twice (by hand and from an export, or a cancelled order taken over). A suspicion — the same thing can
     * be bought twice on one day.
     *
     * @return list<array{purchases: list<int>, thing: int, date: string, quantity: float}>
     */
    private function samePurchase(): array
    {
        if ($this->purchases === null || ! $this->s->hasField('purchase_quantity')) {
            return [];
        }

        $firstLot = [];

        foreach ($this->lots->ids() as $lot) {
            $purchase = $this->purchaseOf($lot);

            if ($purchase > 0 && (! isset($firstLot[$purchase]) || $lot < $firstLot[$purchase])) {
                $firstLot[$purchase] = $lot;
            }
        }

        $orderOf = [];
        $dateOf  = [];

        if ($this->orders !== null) {
            foreach ($this->orders->ids() as $order) {
                $date = $this->s->hasField('order_date') ? substr((string) $this->orders->first($order, $this->s->field('order_date')), 0, 10) : '';

                foreach ($this->orders->all($order, $this->s->field('order_lines')) as $purchase) {
                    $orderOf[(int) $purchase] = $order;
                    $dateOf[(int) $purchase]  = $date;
                }
            }
        }

        $groups = [];
        ksort($firstLot);

        foreach ($firstLot as $purchase => $lot) {
            $quantity = (float) $this->purchases->first($purchase, $this->s->field('purchase_quantity'));
            $date     = ($dateOf[$purchase] ?? '') !== '' ? $dateOf[$purchase] : substr($this->dateOfLot($lot), 0, 10);

            if ($quantity <= self::NOTHING || $date === '') {
                continue;
            }

            $thing = $this->thingOfLot($lot);
            $groups[implode('|', [$thing, $date, round($quantity, 6)])][] = $purchase;
        }

        $out = [];

        foreach ($groups as $key => $purchases) {
            // Two lines of one order are one purchase told apart («Aufteilen»), not one entered twice; each purchase without an
            // order stands for itself.
            // e2e 07.12. (96036/96052): one demand's position split between suppliers («Bestellen bei …» with part of it, D-1727)
            // lands in two orders — still one purchase told apart, named by the demand both point back to.
            $demandOf = fn (int $p): int => $this->s->hasField('purchase_demand') ? (int) ($this->purchases->first($p, $this->s->field('purchase_demand')) ?? 0) : 0;
            $orders   = array_unique(array_map(static fn (int $p): string => $demandOf($p) > 0 ? 'demand-' . $demandOf($p) : (isset($orderOf[$p]) ? (string) $orderOf[$p] : 'none-' . $p), $purchases));

            if (count($orders) > 1) {
                [$thing, $date, $quantity] = explode('|', (string) $key);
                $out[]                     = ['purchases' => $purchases, 'thing' => (int) $thing, 'date' => $date, 'quantity' => (float) $quantity];
            }
        }

        return $out;
    }

    private function purchaseOf(int $lot): int
    {
        return (int) $this->lots->first($lot, $this->s->field('lot_purchase'));
    }

    private function thingOfLot(int $lot): int
    {
        return (int) $this->lots->first($lot, $this->s->field('lot_thing'));
    }

    private function dateOfLot(int $lot): string
    {
        return (string) $this->lots->first($lot, $this->s->field('lot_date'));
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
