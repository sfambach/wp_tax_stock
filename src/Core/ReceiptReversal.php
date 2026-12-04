<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * «Eingebucht» → «Angekommen»: takes an order's goods receipt back out of stock — as a Storno, never by deleting (D-1036,
 * which replaced D-1009; Idealbild P0 «Korrektur heißt Storno per Gegenbuchung, nie Löschen»).
 *
 * Per lot one line «−Menge» naming the receipt line it cancels («Storno von»), at every place the lot lies now — a lot only
 * moved goes back out where it lies, its Umbuchungen stay in the book. The lot stays at zero; the order loses its status, so
 * it stands under «Angekommen» again ({@see Ledger::receivedPurchases()} leaves a lot taken back out).
 *
 * A lot with any other Folgebuchung keeps its receipt, and the Folgebuchungen are named in the order to cancel them
 * ({@see FollowUpBookings}).
 *
 * ```mermaid
 * flowchart LR
 *   O["order"] -->|lines| P["purchases"] -->|lot_purchase| L["lots"]
 *   L -->|"receipt line +n"| R["Storno line −n per place, «Storno von»"]
 *   L -. "only Umbuchungen, net 0" .-> R
 *   L -. "any other Folgebuchung" .-> X["refused, chain named"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/cockpit-wareneingang.md WC11
 */
final class ReceiptReversal
{
    /** Below this a quantity counts as nothing. */
    private const NOTHING = 0.0000001;

    public function __construct(private readonly Structure $structure)
    {
    }

    /**
     * Architecture 16.11. (Stefan «alle rückgängig»): every purchase whose lots are still untouched goes back; one whose
     * lot was used is skipped and named, the others go on. All skipped is refused, with the Folgebuchungen of the first.
     *
     * His word 2026-11-29 «bitte lass doch mal die konsistenz des ganzen we prüfen»: with `$only` just those purchases go back, the
     * order's other booked purchases stay booked (the order stays «teilweise»).
     *
     * @param list<int> $only the purchases to take back; empty means every one of the order
     * @return array{rows: list<array{lot: int, place: int|null, quantity: string, reverses: int}>, status: array<string, mixed>, skipped: array<int, int>, done: list<int>, blocking: array<int, list<int>>}
     *         rows: the Storno lines; status: the order's new status; skipped: purchase → its used lot; blocking: lot → its Folgebuchungen
     */
    public function reverseFree(int $order, Table $orders, Table $lots, Table $lines, Table $transactions, array $only = []): array
    {
        $s         = $this->structure;
        $storno    = new Storno($s);
        $back      = $storno->takenBackLots($lines);
        $paired    = $storno->pairedLines($lines);
        $purchases = array_map('intval', $orders->all($order, $s->field('order_lines')));
        $mine      = array_values(array_filter($lots->ids(), static fn (int $lot): bool => ! isset($back[$lot])
            && in_array((int) $lots->first($lot, $s->field('lot_purchase')), $purchases, true)));

        if ($mine === []) {
            throw StockError::nothingToUnbook();
        }

        // The receipt line of each lot: a line of a receipt Vorgang of this order that no Storno paired off.
        $receiptOf = [];
        $twice     = [];

        foreach ($transactions->ids() as $deal) {
            if ((int) $transactions->first($deal, $s->field('transaction_order')) !== $order || (int) $transactions->first($deal, $s->field('transaction_kind')) !== $s->value('kind_receipt')) {
                continue;
            }

            foreach (array_map('intval', $transactions->all($deal, $s->field('transaction_lines'))) as $line) {
                $lot = (int) $lines->first($line, $s->field('line_lot'));

                if (isset($paired[$line]) || ! in_array($lot, $mine, true)) {
                    continue;
                }

                if (isset($receiptOf[$lot])) {
                    $twice[$lot] = true;
                }

                $receiptOf[$lot] = $line;
            }
        }

        $moves = array_values(array_filter([
            $s->hasValue('kind_transfer') ? $s->value('kind_transfer') : null,
            $s->hasValue('kind_relocation') ? $s->value('kind_relocation') : null,
        ]));
        $follow     = new FollowUpBookings($s, $transactions, $lines);
        [$rest, $at] = $this->stockOf($mine, $lots, $lines);
        $purchaseOf = [];
        $blocking   = [];

        foreach ($mine as $lot) {
            $purchaseOf[$lot] = (int) $lots->first($lot, $s->field('lot_purchase'));
            $line             = $receiptOf[$lot] ?? 0;
            $all              = $line > 0 ? $follow->ofLines([$line]) : [];
            // His report 2026-11-05: a lot only moved does not keep its receipt — unless the moves do not leave its quantity as it was.
            $stands           = $line > 0 && ! isset($twice[$lot]) && abs($rest[$lot] - (float) $lines->first($line, $s->field('line_quantity'))) < self::NOTHING;
            $chain            = $stands ? FollowUpBookings::blocking($all, $moves) : $all;

            if ($line <= 0 || isset($twice[$lot]) || $chain !== [] || ! $stands) {
                $blocking[$lot] = FollowUpBookings::deals($chain);
            }
        }

        $asked   = static fn (int $lot): bool => $only === [] || in_array($purchaseOf[$lot], $only, true);
        $skipped = [];

        foreach (array_keys($blocking) as $lot) {
            if ($asked($lot)) {
                $skipped[$purchaseOf[$lot]] ??= $lot;
            }
        }

        $others = array_values(array_filter($mine, static fn (int $lot): bool => ! $asked($lot)));
        $free   = array_values(array_filter($mine, static fn (int $lot): bool => $asked($lot) && ! isset($skipped[$purchaseOf[$lot]])));

        if ($free === []) {
            if ($skipped === []) {
                throw StockError::nothingToUnbook();
            }

            $lot = (int) array_values($skipped)[0];

            throw ($blocking[$lot] ?? []) === [] ? StockError::lotAlreadyUsed($lot) : StockError::followUpBookings($lot, $blocking[$lot]);
        }

        $rows = [];

        foreach ($free as $lot) {
            foreach ($at[$lot] as $place => $quantity) {
                if (abs($quantity) >= self::NOTHING) {
                    $rows[] = ['lot' => $lot, 'place' => $place > 0 ? $place : null, 'quantity' => self::written(-$quantity), 'reverses' => $receiptOf[$lot]];
                }
            }
        }

        $whole  = $skipped === [] && $others === [];
        $status = ['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_status') => $whole || ! $s->hasValue('status_partial') ? '' : (string) $s->value('status_partial')]];

        return [
            'rows'     => $rows,
            'status'   => $status,
            'skipped'  => $skipped,
            'done'     => array_values(array_unique(array_map(static fn (int $lot): int => $purchaseOf[$lot], $free))),
            'blocking' => array_intersect_key($blocking, array_flip(array_values($skipped))),
        ];
    }

    /**
     * Per lot what it holds in all and at each place — as the {@see Ledger} counts it: a line without a place lies where its
     * lot came in.
     *
     * @param list<int> $mine
     * @return array{0: array<int, float>, 1: array<int, array<int, float>>}
     */
    private function stockOf(array $mine, Table $lots, Table $lines): array
    {
        $s     = $this->structure;
        $want  = array_flip($mine);
        $where = $s->hasField('line_location') ? $s->field('line_location') : null;
        $rest  = array_fill_keys($mine, 0.0);
        $at    = array_fill_keys($mine, []);

        foreach ($lines->ids() as $line) {
            $lot = (int) $lines->first($line, $s->field('line_lot'));

            if (! isset($want[$lot])) {
                continue;
            }

            $quantity = (float) $lines->first($line, $s->field('line_quantity'));
            $place    = $where === null ? 0 : (int) $lines->first($line, $where);
            $place    = $place > 0 ? $place : (int) $lots->first($lot, $s->field('lot_location'));
            $rest[$lot]         += $quantity;
            $at[$lot][$place]    = ($at[$lot][$place] ?? 0.0) + $quantity;
        }

        return [$rest, $at];
    }

    /** A quantity as a line holds it: no float noise, no trailing zeros. */
    private static function written(float $quantity): string
    {
        $text = rtrim(rtrim(sprintf('%.6F', $quantity), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
