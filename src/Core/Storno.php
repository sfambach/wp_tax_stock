<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Taking a booking back means a Storno, never deleting it (D-1036): a new Vorgang whose lines cancel the old lines, each
 * pointing at the line it cancels («Storno von»). Both stay; lists leave the pair out.
 *
 * ```mermaid
 * flowchart LR
 *   U["Umbuchung: −A, +B"] -.-> S["Storno: −B (von +B), +A (von −A)"]
 *   V["Verbrauch: −n an A"] -.-> T["Storno: +n an A (von −n)"]
 *   I["Inventur: +n Posten P"] -.-> J["Storno: −n Posten P (von +n)"]
 * ```
 */
final class Storno
{
    public function __construct(private readonly Structure $structure)
    {
    }

    /**
     * The lines that cancel another and the lines cancelled, both left out of lists.
     *
     * @return array<int, true>
     */
    public function pairedLines(Table $lines): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses')) {
            return [];
        }

        $out = [];

        foreach ($lines->ids() as $line) {
            $cancelled = (int) $lines->first($line, $s->field('line_reverses'));

            if ($cancelled > 0) {
                $out[$line]      = true;
                $out[$cancelled] = true;
            }
        }

        return $out;
    }

    /**
     * The lots a Storno took back whole: the line that brought the lot in — its first — is cancelled (W1-01, D-1036 instead
     * of D-1009). Such a lot stays in the book at zero, but it no longer stands for a receipt.
     *
     * @return array<int, true>
     */
    public function takenBackLots(Table $lines): array
    {
        $s      = $this->structure;
        $paired = $this->pairedLines($lines);
        $first  = [];

        foreach ($lines->ids() as $line) {
            $lot = (int) $lines->first($line, $s->field('line_lot'));

            if ($lot > 0 && (! isset($first[$lot]) || $line < $first[$lot])) {
                $first[$lot] = $line;
            }
        }

        return array_fill_keys(array_keys(array_filter($first, static fn (int $line): bool => isset($paired[$line]))), true);
    }

    /**
     * The rows of the Storno of an Umbuchung: every pair «− old place, + new place» goes back. Only whole: a pair half
     * cancelled would change the lot's quantity.
     *
     * @return list<TransferRow>
     */
    public function transferRows(int $deal, Table $transactions, Table $lines, Ledger $ledger): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses')) {
            throw StockError::notConfigured('fields.line_reverses');
        }

        if (! $transactions->has($deal) || ! $s->hasValue('kind_transfer') || (int) $transactions->first($deal, $s->field('transaction_kind')) !== $s->value('kind_transfer')) {
            throw StockError::notCancellable($deal);
        }

        $paired = $this->pairedLines($lines);
        $mine   = array_map('intval', $transactions->all($deal, $s->field('transaction_lines')));

        if ($mine === [] || count($mine) % 2 !== 0) {
            throw StockError::notCancellable($deal);
        }

        $rows = [];

        foreach (array_chunk($mine, 2) as [$out, $in]) {
            if (isset($paired[$out]) || isset($paired[$in])) {
                throw StockError::alreadyCancelled($deal);
            }

            $lot      = (int) $lines->first($out, $s->field('line_lot'));
            $quantity = (float) $lines->first($in, $s->field('line_quantity'));

            if ($lot !== (int) $lines->first($in, $s->field('line_lot')) || $quantity <= 0.0 || abs((float) $lines->first($out, $s->field('line_quantity')) + $quantity) > 0.0000001) {
                throw StockError::notCancellable($deal);
            }

            $rows[] = new TransferRow($lot, $this->placeOf($in, $lot, $lines, $ledger), $this->placeOf($out, $lot, $lines, $ledger), (string) $lines->first($in, $s->field('line_quantity')), $in, $out);
        }

        return $rows;
    }

    /**
     * The rows of the Storno of a consumption (D-1036): every line «−Menge» comes back «+Menge» at its place. Only whole.
     *
     * @return list<array{lot: int, place: int|null, quantity: string, reverses: int}>
     */
    public function consumptionRows(int $deal, Table $transactions, Table $lines): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses')) {
            throw StockError::notConfigured('fields.line_reverses');
        }

        // 2.0 item 36: a «Demontage» goes back the same way — the device returns, the parts won leave again.
        $kinds = [...$s->consumptionKinds(), ...($s->hasValue('kind_dismantle') ? [$s->value('kind_dismantle')] : [])];

        if (! $transactions->has($deal) || ! in_array((int) $transactions->first($deal, $s->field('transaction_kind')), $kinds, true)) {
            throw StockError::notCancellable($deal);
        }

        $paired = $this->pairedLines($lines);
        $where  = $s->hasField('line_location') ? $s->field('line_location') : null;
        $rows   = [];

        $taken  = false;

        foreach (array_map('intval', $transactions->all($deal, $s->field('transaction_lines'))) as $line) {
            if (isset($paired[$line])) {
                throw StockError::alreadyCancelled($deal);
            }

            $lot      = (int) $lines->first($line, $s->field('line_lot'));
            $quantity = trim((string) $lines->first($line, $s->field('line_quantity')));
            $place    = $where === null ? 0 : (int) $lines->first($line, $where);
            $out      = str_starts_with($quantity, '-') && (float) $quantity < 0.0;

            if ($lot <= 0 || (! $out && (float) $quantity <= 0.0)) {
                throw StockError::notCancellable($deal);
            }

            $taken  = $taken || $out;
            // E38 (e2e 12.12.): an «Ablängen» takes the strip and brings in the pieces and the rest — its Storno takes them out again.
            $rows[] = ['lot' => $lot, 'place' => $place > 0 ? $place : null, 'quantity' => $out ? substr($quantity, 1) : '-' . ltrim($quantity, '+'), 'reverses' => $line];
        }

        // A Vorgang that only brought in (a give-back the old way) is no consumption to take back.
        return $rows === [] || ! $taken ? throw StockError::notCancellable($deal) : $rows;
    }

    /**
     * Prüftor 04.12. (D-1701 «Buchungen nur per Storno»): the consumption Vorgänge of a build that «Zurück in Bau» takes back —
     * every Vorgang of `$kind` naming `$reference`, not yet cancelled, without a parts-list position (a refill, D-1652, has its own
     * Storno). One line given back already the old way (a «+» build line) refuses the whole: the caller books back as before.
     *
     * @return list<int>
     */
    public function buildDeals(int $reference, int $kind, Table $transactions, Table $lines): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses') || ! $s->hasField('transaction_reference')) {
            throw StockError::notConfigured('fields.line_reverses');
        }

        $paired   = $this->pairedLines($lines);
        $position = $s->hasField('line_position') ? $s->field('line_position') : null;
        $out      = [];

        foreach ($transactions->ids() as $deal) {
            if ((int) $transactions->first($deal, $s->field('transaction_reference')) !== $reference || (int) $transactions->first($deal, $s->field('transaction_kind')) !== $kind) {
                continue;
            }

            $own  = array_map('intval', $transactions->all($deal, $s->field('transaction_lines')));
            $open = array_values(array_filter($own, static fn (int $line): bool => ! isset($paired[$line])));

            if ($open === [] || ($position !== null && (int) $lines->first($open[0], $position) > 0)) {
                continue;
            }

            foreach ($open as $line) {
                if ((float) $lines->first($line, $s->field('line_quantity')) >= 0.0 || count($open) !== count($own)) {
                    throw StockError::notCancellable($deal);
                }
            }

            $out[] = $deal;
        }

        sort($out);

        return $out;
    }

    /**
     * The rows of the Storno of a count (D-1036): every line «+Menge» of the Inventur — or only `$line` — goes out again.
     * A lot with any booking since the count that is not itself cancelled keeps its count: that booking is taken back first.
     *
     * His report 2026-11-20 22:47 («Stornieren» on «Inventur · … · −30» did nothing): a correction (D-1382) also books «−Menge»
     * on a lot that came in long before. Such a line comes back as «+Menge» at its place — taking back a removal needs nothing
     * to be left. And «since the count» means lines booked after it, not the lot's receipt before it.
     *
     * @return list<array{lot: int, place: int|null, quantity: string, reverses: int}>
     */
    public function countRows(int $deal, ?int $line, Table $transactions, Table $lines): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses')) {
            throw StockError::notConfigured('fields.line_reverses');
        }

        if (! $transactions->has($deal) || (int) $transactions->first($deal, $s->field('transaction_kind')) !== $s->value('kind_count')) {
            throw StockError::notCancellable($deal);
        }

        $paired = $this->pairedLines($lines);
        $mine   = array_map('intval', $transactions->all($deal, $s->field('transaction_lines')));
        $mine   = array_values(array_filter($mine, static fn (int $id): bool => ! isset($paired[$id])));

        if ($line !== null) {
            if (! in_array($line, array_map('intval', $transactions->all($deal, $s->field('transaction_lines'))), true)) {
                throw StockError::notCancellable($deal);
            }

            $mine = in_array($line, $mine, true) ? [$line] : throw StockError::alreadyCancelled($deal);
        }

        if ($mine === []) {
            throw StockError::alreadyCancelled($deal);
        }

        $own   = array_flip($mine);
        $first = min($mine);
        $later = [];

        foreach ($lines->ids() as $other) {
            if ($other > $first && ! isset($own[$other]) && ! isset($paired[$other])) {
                $later[(int) $lines->first($other, $s->field('line_lot'))] = true;
            }
        }

        $where = $s->hasField('line_location') ? $s->field('line_location') : null;
        $rows  = [];

        foreach ($mine as $id) {
            $lot      = (int) $lines->first($id, $s->field('line_lot'));
            $quantity = trim((string) $lines->first($id, $s->field('line_quantity')));
            $place    = $where === null ? 0 : (int) $lines->first($id, $where);

            $out = ! str_starts_with($quantity, '-');
            $abs = ltrim($quantity, '-');

            if ($lot <= 0 || (float) $abs <= 0.0) {
                throw StockError::notCancellable($deal);
            }

            if ($out && isset($later[$lot])) {
                // Idealbild P0: the refusal names the Folgebuchungen, in the order to cancel them.
                $chain = FollowUpBookings::deals((new FollowUpBookings($s, $transactions, $lines))->ofLines([$id], [$deal]));

                throw $chain === [] ? StockError::lotBookedSinceCount($lot) : StockError::followUpBookings($lot, $chain);
            }

            $rows[] = ['lot' => $lot, 'place' => $place > 0 ? $place : null, 'quantity' => ($out ? '-' : '') . $abs, 'reverses' => $id];
        }

        return $rows;
    }

    /**
     * D-1611 (Stefan 08.12., Rückweg von «Test: Defekt/Teilweise OK»): per lot the newest Umbuchung «Testplatz → Klärung»
     * that no Storno took back, as the Storno rows of just that lot — the result's move undone lot by lot, while the other
     * lots of the same Vorgang stay where they went (D-1503 booked them all in one). A lot that moved on from «Klärung» since
     * gets none: its later move is booked, its way back is that move's Storno first.
     *
     * @param list<int> $lots
     * @return array<int, TransferRow> lot → its Storno row
     */
    public function testRouteRows(array $lots, Table $transactions, Table $lines, Ledger $ledger, PlaceFunctions $functions): array
    {
        $s = $this->structure;

        if ($lots === [] || ! $s->hasField('line_reverses') || ! $s->hasValue('kind_transfer')) {
            return [];
        }

        $wanted = array_fill_keys(array_map('intval', $lots), true);
        $paired = $this->pairedLines($lines);
        $deals  = $transactions->ids();
        $out    = [];

        rsort($deals);

        foreach ($deals as $deal) {
            if ((int) $transactions->first($deal, $s->field('transaction_kind')) !== $s->value('kind_transfer')) {
                continue;
            }

            $mine = array_map('intval', $transactions->all($deal, $s->field('transaction_lines')));

            if (count($mine) % 2 !== 0) {
                continue;
            }

            foreach (array_chunk($mine, 2) as [$from, $into]) {
                $lot = (int) $lines->first($from, $s->field('line_lot'));

                if (! isset($wanted[$lot]) || array_key_exists($lot, $out) || isset($paired[$from]) || isset($paired[$into]) || $lot !== (int) $lines->first($into, $s->field('line_lot'))) {
                    continue;
                }

                $test    = $this->placeOf($from, $lot, $lines, $ledger);
                $clarify = $this->placeOf($into, $lot, $lines, $ledger);
                $amount  = (float) $lines->first($into, $s->field('line_quantity'));

                if (! $functions->is($test, PlaceFunctions::TEST) || ! $functions->is($clarify, PlaceFunctions::CLARIFY) || $amount <= 0.0) {
                    continue;
                }

                // The newest such move of the lot decides, also when it can no longer go back.
                $out[$lot] = ($ledger->placesOf($lot)[$clarify] ?? 0.0) + 0.0000001 >= $amount
                    ? new TransferRow($lot, $clarify, $test, (string) $lines->first($into, $s->field('line_quantity')), $into, $from)
                    : null;
            }
        }

        return array_filter($out);
    }

    /**
     * RW1 (D-1611, Stefan 22.12. «Ja, vor 1.0 bauen»): per lot the newest Umbuchung «Einlagern nach Test» — from a test place
     * in goods in to a place that is neither a test place nor «Klärung» — that no Storno took back and whose goods still lie
     * where it put them, as the Storno row of just that lot. Only moves of the Vorgänge on or after `$since` (YYYY-MM-DD).
     * A lot that moved on since gets none: its later move is booked, its way back is that move's Storno first.
     *
     * @return array<int, array{row: TransferRow, deal: int, date: string}> lot → its Storno row and the Vorgang it cancels
     */
    public function putAwayRows(string $since, Table $transactions, Table $lines, Ledger $ledger, PlaceFunctions $functions): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses') || ! $s->hasValue('kind_transfer')) {
            return [];
        }

        $inbound = array_flip(array_intersect($functions->with(PlaceFunctions::TEST), $functions->with(PlaceFunctions::INBOUND)));

        if ($inbound === []) {
            return [];
        }

        $paired = $this->pairedLines($lines);
        $deals  = $transactions->ids();
        $seen   = [];
        $out    = [];

        rsort($deals);

        foreach ($deals as $deal) {
            if ((int) $transactions->first($deal, $s->field('transaction_kind')) !== $s->value('kind_transfer')) {
                continue;
            }

            $date = substr((string) $transactions->first($deal, $s->field('transaction_date')), 0, 10);
            $mine = array_map('intval', $transactions->all($deal, $s->field('transaction_lines')));

            if ($date < $since || count($mine) % 2 !== 0) {
                continue;
            }

            foreach (array_chunk($mine, 2) as [$from, $into]) {
                $lot = (int) $lines->first($from, $s->field('line_lot'));

                if ($lot === 0 || isset($seen[$lot]) || isset($paired[$from]) || isset($paired[$into]) || $lot !== (int) $lines->first($into, $s->field('line_lot'))) {
                    continue;
                }

                $test   = $this->placeOf($from, $lot, $lines, $ledger);
                $stored = $this->placeOf($into, $lot, $lines, $ledger);
                $amount = (float) $lines->first($into, $s->field('line_quantity'));

                if (! isset($inbound[$test]) || $functions->is($stored, PlaceFunctions::TEST) || $functions->is($stored, PlaceFunctions::CLARIFY) || $amount <= 0.0) {
                    continue;
                }

                // The newest such move of the lot decides, also when it can no longer go back.
                $seen[$lot] = true;

                if (($ledger->placesOf($lot)[$stored] ?? 0.0) + 0.0000001 >= $amount) {
                    $out[$lot] = ['row' => new TransferRow($lot, $stored, $test, (string) $lines->first($into, $s->field('line_quantity')), $into, $from), 'deal' => (int) $deal, 'date' => $date];
                }
            }
        }

        return $out;
    }

    private function placeOf(int $line, int $lot, Table $lines, Ledger $ledger): int
    {
        $place = (int) $lines->first($line, $this->structure->field('line_location'));

        return $place > 0 ? $place : $ledger->homeOf($lot);
    }
}
