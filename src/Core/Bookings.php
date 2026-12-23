<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Turns a stock count, a goods receipt, a consumption or an Umbuchung into one change list for the modeller.
 *
 * Every booking is one Vorgang with its Pos lines; a receipt or a count also creates the Bestandsposten the lines
 * name (D-956). A lot belongs to a thing of the tree, which is the material (D-995); a new thing is created in the
 * same list. The list is written in one call, all or nothing — the module never writes half a booking.
 *
 * D-1097: when «Positionen» is a composition in the model, the lines are parts of their Vorgang — written inside its
 * `set_values` under part keys, not created on their own; while it is an aggregation they stay records of their own whose
 * ids the Vorgang lists. The kind is the model's ({@see Structure::composes()}), so both hold until the switch.
 *
 * ```mermaid
 * flowchart LR
 *   F["form"] --> B["Bookings: change list"] --> W["taxmod/write-data, one call"]
 *   B -.- V["(neues Ding) · Bestandsposten · Vorgang mit Pos"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/konzept.md §3.5, §3.5a, §4
 */
final class Bookings
{
    /** @var list<array<string, mixed>> */
    private array $changes = [];

    /** @var list<string> refs of the Pos lines of the booking being built, while «Positionen» is an aggregation */
    private array $lineRefs = [];

    /** @var array<string, array<string, string>> D-1097: the Pos lines as parts of the Vorgang, part key → values, while «Positionen» is a composition */
    private array $lineParts = [];

    private int $counter = 0;

    /** @var array<int, string> D-1264: purchase → the thing it went in as (an id, or the ref of a new one) in the last booking built */
    private array $chosen = [];

    /** @var array<string, int|null> D-1656: the material of each lot this Vorgang creates, so its quantity gets the material's unit. */
    private array $lotThings = [];

    /** @var list<string> D-1724: per row of the last {@see cut()}, the ref of the lot its pieces came into */
    public array $cutLots = [];

    private readonly QuantityParts $quantities;

    public function __construct(private readonly Structure $structure, private readonly string $today, ?QuantityParts $quantities = null)
    {
        $this->quantities = $quantities ?? QuantityParts::plain();
    }

    /**
     * A stock count: per row a lot without purchase and a line «+Menge, Gezählt = Menge» (concept §4, Inventur).
     *
     * @param list<InventoryRow> $rows
     * @return list<array<string, mixed>>
     */
    public function inventory(array $rows, string $title): array
    {
        $this->start();

        foreach ($rows as $row) {
            $quantity = Quantity::positive($row->quantity);
            $thing    = $row->new !== null ? '@' . $this->newThing($row->new) : (string) ($row->thing ?? throw StockError::nothingToBook());
            $value    = $this->countedValue($row, $quantity);
            $lot      = $this->lot($row->name, $thing, null, $value, $row->note);

            $this->line($row->name, $lot, $quantity, $quantity, $this->homeOf($lot));
        }

        return $this->finish($title, 'kind_count', []);
    }

    /**
     * A goods receipt of chosen purchases of one order (D-956: partial receipts are allowed).
     *
     * Each purchase goes in as the thing chosen for it; a choice other than «keep» is also written into the
     * purchase's «Modell», in the same list (D-995). ⚠️ R1: a purchase that is «not yet determined» is refused.
     *
     * @param array<int, ReceiptChoice> $choices  purchase record id → its thing
     * @param array<int, true>          $received purchases some lot already names
     * @param array<int, Pack>          $packs    D-1178: thing → its pack; a purchase of such a thing counts packs
     * @param array<int, string>        $counted  D-1646: purchase → the mark of its conversion ({@see SourcePack::note()}); counted in pieces already, no D-1178 pack on top
     * @return list<array<string, mixed>>
     */
    public function receipt(int $order, array $choices, Table $orders, Table $purchases, Table $money, array $received, string $title, array $packs = [], array $counted = []): array
    {
        $s       = $this->structure;
        $inOrder = array_map('intval', $orders->all($order, $s->field('order_lines')));

        if ($choices === []) {
            throw StockError::nothingToBook();
        }

        $this->start();

        foreach ($choices as $purchase => $choice) {
            if (! in_array($purchase, $inOrder, true)) {
                throw StockError::notInOrder($purchase);
            }

            if (isset($received[$purchase])) {
                throw StockError::alreadyReceived($purchase);
            }

            if ($purchases->first($purchase, $s->field('purchase_undetermined')) === '1') {
                throw StockError::purchaseUndetermined($purchase);
            }

            $name      = (string) $purchases->first($purchase, $s->field('label'));
            $thing    = $this->thingFor($purchase, $choice, $purchases);
            $count    = $purchases->first($purchase, $s->field('purchase_quantity'));
            // D-1667: a purchase counts in its unit — 2,5 m stays 2,5; only a missing or non-positive count books one.
            $quantity = $count === null || (float) $count <= 0.0 ? '1' : QuantityParts::text((float) $count);
            $price    = $this->priceOf($purchase, $purchases, $money);

            // D-1681: a set comes in as its head and one sub-lot per row of content.
            if ($choice->set !== null) {
                $this->receiveSet($name, $thing, $purchase, $quantity, $price, $choice, $counted[$purchase] ?? '');
                continue;
            }

            // D-1178: «Der Wareneingang bucht ganze Leisten» — packs bought, pieces in stock, the price per piece.
            $pack = isset($counted[$purchase]) ? null : $packs[(int) $thing] ?? null;
            // Etappe 1.2 Weg A: where «Wert je Stück» is calculated, a plain receipt writes no «Wert eingegeben» — the value comes from
            // the purchase, so a later price change there still counts. Only a price of its own (per piece of a pack) is written.
            $written = $s->hasField('lot_value_entered') ? null : $price;

            if ($pack !== null && ctype_digit($thing)) {
                $quantity = QuantityParts::text((float) $quantity * $pack->content);
                $part     = $price === null ? null : (array) array_values($price)[0];
                $amount   = $part === null ? null : ($part[(string) $s->field('money_amount')] ?? null);

                if ($part !== null && is_numeric($amount)) {
                    $price   = ['neu' => [(string) $s->field('money_amount') => self::signed((float) $amount / $pack->content)] + $part];
                    $written = $price;
                }
            }

            $lot = $this->lot($name, $thing, (string) $purchase, $written, $counted[$purchase] ?? '', $choice->location);

            $this->line($name, $lot, $quantity, null, $this->homeOf($lot));
        }

        $all    = $inOrder !== [] && array_diff($inOrder, array_keys($choices), array_keys($received)) === [];
        $status = $s->value($all ? 'status_received' : 'status_partial');

        $this->changes[] = ['op' => 'set_values', 'record' => $order, 'values' => [(string) $s->field('order_status') => (string) $status]];

        return $this->finish($title, 'kind_receipt', [(string) $s->field('transaction_order') => (string) $order]);
    }

    /**
     * D-1681 (D-1381): a set received — the head lot holds the sets bought, worth 0; each row of content becomes a sub-lot «aus Set»
     * of the head, every piece worth the purchase's total over all pieces (Stefan 03.12. «Anzahl Teile durch Gesamtpreis»). Asked
     * for, the rows per set become the head's «Set-Inhalt», replacing what it held.
     *
     * ```mermaid
     * flowchart LR
     *   K["Kauf"] --> H["Kopf-Posten: n Sets, Wert 0"]
     *   K --> U["Unter-Posten je Zeile: Wert = Gesamt ÷ Stück"]
     *   U -->|aus Set| H
     *   U -.->|Zeilen je Set| S["Set-Inhalt am Set-Material"]
     * ```
     *
     * @param array<string, array<string, string>>|null $price the purchase's price per set as a money part
     */
    private function receiveSet(string $name, string $thing, int $purchase, string $quantity, ?array $price, ReceiptChoice $choice, string $mark = ''): void
    {
        $s     = $this->structure;
        $set   = $choice->set ?? throw StockError::setWithoutContent();
        $part  = $price === null ? null : (array) array_values($price)[0];
        $unit  = $part === null ? null : ($part[(string) $s->field('money_unit')] ?? null);
        $total = $part === null ? 0.0 : (float) ($part[(string) $s->field('money_amount')] ?? 0) * (float) $quantity;
        // Stefan 22.12.: the head carries the mark of a purchase counted in pieces here, for its way back (D-1646).
        $head  = $this->lot($name, $thing, (string) $purchase, $this->moneyPart('0', $unit), $mark, $choice->location);
        // Stefan 22.12.: the head holds the sets the form names; the purchase's count (often pieces) only prices them.
        $sets  = $set->sets ?? $quantity;

        $this->line($name, $head, $sets, null, $this->homeOf($head));

        $counts = array_map(static fn (SplitRow $row): string => Quantity::positive($row->quantity), $set->rows);
        $each   = $part === null ? null : $this->moneyPart(self::signed(SetReceipt::piecePrice($total, array_sum(array_map('floatval', $counts)))), $unit);
        $from   = $s->hasField('lot_from_set') ? [(string) $s->field('lot_from_set') => $head] : [];
        $wanted = [];

        foreach ($set->rows as $index => $row) {
            $member = $row->new !== null ? '@' . $this->newThing($row->new) : (string) ($row->thing ?? throw StockError::setWithoutContent());
            $label  = trim($row->name) !== '' ? trim($row->name) : $name;
            $sub    = $this->lot($label, $member, (string) $purchase, $each, '', $choice->location, $from);

            $this->line($label, $sub, $counts[$index], null, $this->homeOf($sub));

            $wanted['neu' . $index] = [
                (string) $s->field('set_content_thing')    => $member,
                (string) $s->field('set_content_quantity') => $this->quantities->written(
                    $s->field('set_content_quantity'),
                    self::signed((float) $counts[$index] / max(1.0, (float) $sets)),
                    ctype_digit($member) ? (int) $member : null,
                    null
                ),
            ];
        }

        if (! $set->writeWanted || ! $s->hasField('lager_set_content')) {
            return;
        }

        foreach ($set->oldWanted as $old) {
            $this->changes[] = ['op' => 'remove_record', 'record' => $old];
        }

        if ($set->lagerRecord !== null) {
            $this->changes[] = ['op' => 'set_values', 'record' => $set->lagerRecord, 'values' => [(string) $s->field('lager_set_content') => $wanted]];

            return;
        }

        $ref             = $this->ref('l');
        $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('lager')];
        $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [
            (string) $s->field('lager_thing')       => $thing,
            (string) $s->field('lager_set_content') => $wanted,
        ]];
    }

    /**
     * A lot purchase (Konvolut) told apart (concept R1, R3): the purchase itself becomes the first part, every further
     * part a purchase of its own in the same order. Each part names its material, so each can go into the goods
     * receipt. No booking yet — nothing is in stock until the receipt.
     *
     * ⚠️ Without prices the whole price stays on the first part (INFERRED). The landed price is not written: the model
     * calculates it from the unit price and the shares of shipping and fees (D-1022), so the shares are divided instead —
     * by the value of each part, by its quantity when no part has a price (INFERRED).
     *
     * @param list<SplitRow> $rows
     * @return list<array<string, mixed>>
     */
    public function split(int $order, int $purchase, array $rows, Table $orders, Table $purchases, Table $money): array
    {
        $s       = $this->structure;
        $inOrder = $orders->all($order, $s->field('order_lines'));

        if (! in_array((string) $purchase, $inOrder, true)) {
            throw StockError::notInOrder($purchase);
        }

        if ($rows === [] || $purchases->first($purchase, $s->field('purchase_undetermined')) !== '1') {
            throw StockError::notALot($purchase);
        }

        $this->start();
        $added  = [];
        $shares = $this->sharesOf($purchase, $rows, $purchases, $money);

        foreach ($rows as $index => $row) {
            $quantity = Quantity::positive($row->quantity);
            $thing    = $row->new !== null ? '@' . $this->newThing($row->new) : (string) ($row->thing ?? throw StockError::purchaseWithoutThing($purchase));
            $first    = $index === 0;
            $values   = [
                (string) $s->field('label')                 => trim($row->name),
                (string) $s->field('purchase_model')        => $thing,
                // D-1667: the first row is the purchase itself and refills the part it holds; the others are new purchases.
                (string) $s->field('purchase_quantity')     => $first && $purchases->first($purchase, $s->field('purchase_quantity')) !== null
                    ? $this->quantities->rewritten($s->field('purchase_quantity'), $quantity)
                    : $this->quantities->written($s->field('purchase_quantity'), $quantity, ctype_digit($thing) ? (int) $thing : null),
                (string) $s->field('purchase_undetermined') => '0',
            ];

            if ($row->unitPrice !== null && $row->unitPrice !== '') {
                $amount = Quantity::amount($row->unitPrice);
                $values[(string) $s->field('purchase_unit_price')] = $this->priceFor($first ? $purchases->first($purchase, $s->field('purchase_unit_price')) : null, $amount);
            }

            foreach ($shares as $key => $parts) {
                if ($parts[$index] !== null) {
                    $values[(string) $s->field($key)] = $parts[$index];
                }
            }

            if ($first) {
                $this->changes[] = ['op' => 'set_values', 'record' => $purchase, 'values' => $values];
                continue;
            }

            $ref = $this->ref('k');

            // D-1097: a part of the order when «Positionen» is a composition, else a purchase of its own the order lists.
            if ($s->composes('order_lines')) {
                $added[$ref] = $values;
                continue;
            }

            $added[]         = '@' . $ref;
            $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('purchase')];
            $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values];
        }

        if ($added !== []) {
            $this->changes[] = ['op' => 'set_values', 'record' => $order, 'values' => [(string) $s->field('order_lines') => $s->composes('order_lines') ? $added : ['values' => [...$inOrder, ...$added]]]];
        }

        return $this->changes;
    }

    /**
     * E42, D-1750 (e2e 12.12., Teillieferung): what did not come of some purchases stays open — per purchase a new one of the order with
     * the rest, its material (`$things`: what the receipt chose, e.g. a new material's ref), name, number, Bezug and price per
     * piece; the purchases themselves are counted with what came (their price per piece kept, {@see StockService::receive()}).
     * The purchases booked now (and, where the order counts as arrived, its others) get their day, so the rests wait under
     * «Versendet»/«Bestellt» and not «Angekommen» ({@see PurchaseStatus::of()}).
     *
     * @param array<int, float>  $rests  purchase → the rest
     * @param array<int, string> $things purchase → the material it was received as (id or «@ref»)
     * @return list<array<string, mixed>>
     */
    public function rests(int $order, array $rests, array $things, Table $orders, Table $purchases, Table $money): array
    {
        $s       = $this->structure;
        $inOrder = $orders->all($order, $s->field('order_lines'));
        $this->start();

        if ($rests === []) {
            return [];
        }

        $status = (string) ($orders->first($order, $s->field('order_status')) ?? '');
        $came   = array_filter(['status_partial', 'status_delivered', 'status_received'], static fn (string $v): bool => $s->hasValue($v) && (string) $s->value($v) === $status) !== [];
        $dated  = $came ? $inOrder : array_map('strval', array_keys($things));
        foreach ($s->hasField('purchase_arrived_on') ? $dated : [] as $other) {
            if (trim((string) ($purchases->first((int) $other, $s->field('purchase_arrived_on')) ?? '')) === '') {
                $this->changes[] = ['op' => 'set_values', 'record' => (int) $other, 'values' => [(string) $s->field('purchase_arrived_on') => $this->today]];
            }
        }

        $added = [];
        foreach ($rests as $purchase => $rest) {
            if (! in_array((string) $purchase, $inOrder, true)) {
                throw StockError::notInOrder($purchase);
            }

            $thing  = (string) ($things[$purchase] ?? $purchases->first($purchase, $s->field('purchase_model')) ?? '');
            $values = [
                (string) $s->field('label')             => (string) ($purchases->first($purchase, $s->field('label')) ?? ''),
                (string) $s->field('purchase_quantity') => $this->quantities->written($s->field('purchase_quantity'), QuantityParts::text($rest), ctype_digit($thing) ? (int) $thing : null),
            ];
            if ($thing !== '' && $thing !== '0') {
                $values[(string) $s->field('purchase_model')] = $thing;
            }
            foreach (['purchase_number', 'purchase_demand'] as $key) {
                $all = $s->hasField($key) ? $purchases->all($purchase, $s->field($key)) : [];
                if ($all !== []) {
                    $values[(string) $s->field($key)] = ['values' => array_map('strval', $all)];
                }
            }
            $unit   = $s->hasField('purchase_unit_price') ? $purchases->first($purchase, $s->field('purchase_unit_price')) : null;
            $amount = $unit === null ? null : $money->first((int) $unit, $s->field('money_amount'));
            if (is_numeric($amount)) {
                $values[(string) $s->field('purchase_unit_price')] = $this->moneyPart((string) $amount, $s->hasField('money_unit') ? (($u = $money->first((int) $unit, $s->field('money_unit'))) === null ? null : (string) $u) : null);
            }

            // E42 (e2e 12.12.): the rest takes its share of «Preis gesamt» — 13,99 € for 4, 2 came: 6,995 € each.
            $total = $s->hasField('purchase_total_price') ? $purchases->first($purchase, $s->field('purchase_total_price')) : null;
            $sum   = $total === null ? null : $money->first((int) $total, $s->field('money_amount'));
            $was   = (float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 0);
            if (is_numeric($sum) && $was > 0.0) {
                $values[(string) $s->field('purchase_total_price')] = $this->moneyPart(self::signed((float) $sum * $rest / $was), $s->hasField('money_unit') ? (($u = $money->first((int) $total, $s->field('money_unit'))) === null ? null : (string) $u) : null);
            }

            $ref = $this->ref('k');
            if ($s->composes('order_lines')) {
                $added[$ref] = $values;
                continue;
            }
            $added[]         = '@' . $ref;
            $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('purchase')];
            $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values];
        }

        $this->changes[] = ['op' => 'set_values', 'record' => $order, 'values' => [(string) $s->field('order_lines') => $s->composes('order_lines') ? $added : ['values' => [...$inOrder, ...$added]]]];

        return $this->changes;
    }

    /**
     * The material chosen for some purchases of an order, kept without a receipt — his word 2026-10-28: «zwischenstände
     * speichern also wenn ich was zugeordnet habe will ich das auch speichern können ohne we». Only the purchase's «Modell»
     * changes; nothing is booked.
     *
     * @param array<int, int|NewThing> $things purchase id → the thing it is (0: none any more), or a new one in a group (D-1062)
     * @return list<array<string, mixed>>
     */
    public function assign(int $order, array $things, Table $orders, Table $purchases): array
    {
        $s       = $this->structure;
        $inOrder = array_map('intval', $orders->all($order, $s->field('order_lines')));
        $this->start();

        foreach ($things as $purchase => $thing) {
            if (! in_array($purchase, $inOrder, true)) {
                throw StockError::notInOrder($purchase);
            }

            if ($thing instanceof NewThing) {
                $this->chosen[$purchase] = '@' . $this->newThing($thing);
                $this->changes[] = ['op' => 'set_values', 'record' => $purchase, 'values' => [(string) $s->field('purchase_model') => $this->chosen[$purchase]]];
                continue;
            }

            if ($thing > 0) {
                $this->chosen[$purchase] = (string) $thing;
            }

            // 0 is a material taken away with «Zurücksetzen»: the purchase forgets its «Modell» (his report 2026-11-01).
            if ((int) $purchases->first($purchase, $s->field('purchase_model')) !== $thing) {
                $this->changes[] = ['op' => 'set_values', 'record' => $purchase, 'values' => [(string) $s->field('purchase_model') => $thing === 0 ? '' : (string) $thing]];
            }
        }

        return $this->changes;
    }

    /**
     * The shares of shipping and fees (D-1022) of a lot purchase divided over its parts, as money parts per row: the first
     * part fills the part it holds and takes what rounding leaves over, so the sum stays the lot's.
     *
     * @param list<SplitRow> $rows
     * @return array<string, list<array<string, array<string, string>>|null>>
     */
    private function sharesOf(int $purchase, array $rows, Table $purchases, Table $money): array
    {
        $s       = $this->structure;
        $weights = $this->weightsOf($purchase, $rows, $purchases, $money);
        $total   = array_sum($weights);
        $out     = [];

        foreach (['purchase_shipping_share', 'purchase_fees_share'] as $key) {
            $held   = $s->hasField($key) ? $purchases->first($purchase, $s->field($key)) : null;
            $amount = $held === null ? null : $money->first((int) $held, $s->field('money_amount'));

            if ($amount === null || (float) $amount === 0.0 || count($rows) < 2) {
                continue;
            }

            $unit  = $money->first((int) $held, $s->field('money_unit'));
            $cents = (int) round((float) $amount * 100);
            $parts = array_map(static fn (float $w): int => (int) floor($cents * $w / $total), $weights);
            $parts[0] += $cents - array_sum($parts);
            $out[$key] = [];

            foreach ($parts as $index => $part) {
                $text = number_format($part / 100, 2, '.', ''); // cents as stored money text, two places kept
                $out[$key][] = $index === 0 ? ['0' => $this->moneyPart($text, $unit)['neu']] : ($part === 0 ? null : $this->moneyPart($text, $unit));
            }
        }

        return $out;
    }

    /**
     * What each part is worth: its price times its quantity; a first part without a price keeps the lot's. When no part
     * has a price, each counts by its quantity.
     *
     * @param list<SplitRow> $rows
     * @return list<float>
     */
    private function weightsOf(int $purchase, array $rows, Table $purchases, Table $money): array
    {
        $s       = $this->structure;
        $held    = $purchases->first($purchase, $s->field('purchase_unit_price'));
        $lotUnit = $held === null ? null : $money->first((int) $held, $s->field('money_amount'));
        $values  = [];

        foreach ($rows as $index => $row) {
            $quantity = (float) Quantity::positive($row->quantity);
            $price    = $row->unitPrice !== null && $row->unitPrice !== '' ? Quantity::amount($row->unitPrice) : ($index === 0 ? $lotUnit : null);
            $values[] = $price === null ? 0.0 : (float) $price * $quantity;
        }

        return array_sum($values) > 0.0 ? $values : array_map(static fn (SplitRow $r): float => (float) Quantity::positive($r->quantity), $rows);
    }

    /**
     * A price on a purchase: the money part it already holds is filled (key «0»), else a new one is added.
     *
     * @return array<string, array<string, string>>
     */
    private function priceFor(?string $held, string $amount): array
    {
        $part = $this->moneyPart($amount, null);

        return $held === null ? $part : ['0' => $part['neu']];
    }

    /**
     * A consumption: one line «−Menge» on the lot it is taken from, at the place it is taken from (D-1039) when the
     * lines carry a place. D-1088: the Vorgang names its purpose in its Bezug — before the model has that field, in its
     * project — and its reason («Grund», e.g. «Reparatur») in its description. «Für Produktion» names no record; the
     * place it is taken from says enough.
     *
     * @param list<array{thing: int, quantity: int, name: string, value?: array{amount: string, unit: string|null}|null}> $rests D-1398: rest strips, new lots at the place
     * @return list<array<string, mixed>>
     */
    public function consumption(int $lot, string $quantity, Purpose $purpose, string $title, ?int $place = null, string $reason = '', int $art = 0, array $rests = []): array
    {
        $amount = Quantity::positive($quantity);

        $this->start();
        $this->line($title, (string) $lot, '-' . $amount, null, $place);

        // D-1398: what the opened strips leave comes back where they lay, as lots of the same material.
        foreach ($rests as $rest) {
            $new = $this->lot($rest['name'], (string) $rest['thing'], null, $this->valueOf($rest['value'] ?? null), '', $place);
            $this->line($rest['name'], $new, self::signed($rest['quantity']), null, $place);
        }

        return $this->finishConsumption($title, $purpose, $reason, $art);
    }

    /**
     * Stefan 2026-12-02 «Massenfunktion … ausbuchen»: the ticked lots of a material's Bestand leave together, each from its
     * place — one Vorgang, so one «Stornieren» brings them all back. Purpose, reason and kind as for one lot.
     *
     * @param list<array{lot: int, place: int, quantity: string}> $rows
     * @return list<array<string, mixed>>
     */
    public function consumptionOfLots(array $rows, Purpose $purpose, string $title, string $reason = '', int $art = 0): array
    {
        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        $this->start();

        foreach ($rows as $row) {
            $this->line($title, (string) $row['lot'], '-' . Quantity::positive($row['quantity']), null, $row['place'] > 0 ? $row['place'] : null);
        }

        return $this->finishConsumption($title, $purpose, $reason, $art);
    }

    /**
     * The Vorgang of a consumption: D-1088 its purpose in the Bezug, the reason in its description; D-1297 a kind below
     * «Verbrauch» where one is chosen, else «Verbrauch» itself.
     *
     * @return list<array<string, mixed>>
     */
    private function finishConsumption(string $title, Purpose $purpose, string $reason, int $art): array
    {
        $s     = $this->structure;
        $field = $s->hasField('transaction_reference') ? 'transaction_reference' : 'transaction_project';
        $extra = $purpose->subject > 0 && $s->hasField($field) ? [(string) $s->field($field) => (string) $purpose->subject] : [];

        if (trim($reason) !== '' && $s->hasField('description')) {
            $extra[(string) $s->field('description')] = trim($reason);
        }

        return $this->finish($title, $art > 0 && $s->isConsumption($art) ? $art : 'kind_consumption', $extra);
    }

    /**
     * D-1146: what a build takes from its box and gives back, one Vorgang «Verbrauch» with the order as its Bezug.
     *
     * @param list<array{lot: int, place: int, quantity: float}> $rows signed: negative is taken
     * @return list<array<string, mixed>>
     */
    public function build(array $rows, int $reference, string $title, int $art = 0, string $reason = '', int $position = 0): array
    {
        $s = $this->structure;

        if (! $s->hasField('transaction_reference')) {
            throw StockError::notConfigured('fields.transaction_reference');
        }

        $this->start();

        foreach ($rows as $row) {
            // D-1652: a refill names the parts-list position on each line, so its Storno and the price find it without the title.
            $this->line($title, (string) $row['lot'], self::signed($row['quantity']), null, $row['place'], null, null, $position > 0 ? $position : null);
        }

        $extra = [(string) $s->field('transaction_reference') => (string) $reference];

        if (trim($reason) !== '' && $s->hasField('description')) {
            $extra[(string) $s->field('description')] = trim($reason);
        }

        // D-1302: scrap is the kind «Defekt/Ausschuss» below «Verbrauch» (D-1297); a build stays «Verbrauch».
        return $this->finish($title, $art > 0 && $s->isConsumption($art) ? $art : 'kind_consumption', $extra);
    }

    /**
     * D-1328 (D9): strips cut for a build order in one Vorgang «Verbrauch» whose Bezug is the order — the long strips
     * leave their place, the pieces come into the box as new lots, what is left of a strip stays at its place as a lot
     * of the shorter strip. `$prelude` creates rest materials first; their refs stand in `rests[].thing`.
     * D-1398: a strip counted in pins may also take from rest lots (`more`), and its rests go back as lots of the same
     * material where their strip lay (`rests[].place`).
     *
     * @param list<array{lot: int, place: int, take: int, thing: int|string, pieces: int, into: int, name: string, more?: list<array{lot: int, place: int, take: int}>, value?: array{amount: string, unit: string|null}|null, rests: list<array{thing: string, quantity: int, name: string, place?: int, value?: array{amount: string, unit: string|null}|null}>}> $rows
     * D-1535 (P2): a rest shorter than 2 pins (`scrap`) is not taken in this Vorgang; it goes in a second one of
     * the kind «Defekt/Ausschuss» (D-1297) with the same Bezug and `$scrapReason` as description — both in one act.
     *
     * @param list<array<string, mixed>> $prelude
     * @return list<array<string, mixed>>
     */
    public function cut(array $rows, int $reference, string $title, array $prelude = [], string $scrapReason = '', string $note = ''): array
    {
        $s = $this->structure;

        if (! $s->hasField('transaction_reference')) {
            throw StockError::notConfigured('fields.transaction_reference');
        }

        $this->start();
        $this->changes = $prelude;
        $this->cutLots = [];
        $scrap         = [];

        foreach ($rows as $row) {
            foreach ($row['scrap'] ?? [] as $bit) {
                $scrap[] = $bit;
            }
        }

        foreach ($rows as $row) {
            foreach ([['lot' => $row['lot'], 'place' => $row['place'], 'take' => $row['take']], ...($row['more'] ?? [])] as $take) {
                foreach ($row['scrap'] ?? [] as $bit) {
                    if ($bit['lot'] === $take['lot'] && $bit['place'] === $take['place']) {
                        $take['take'] -= $bit['pins'];
                    }
                }

                if ($take['take'] > 0) {
                    $this->line($title, (string) $take['lot'], self::signed(-$take['take']), null, $take['place']);
                }
            }

            // D-1398: pieces and rests keep the strip's value per pin.
            $pieces = $this->lot($row['name'], (string) $row['thing'], null, $this->valueOf($row['value'] ?? null), '', $row['into']);
            $this->cutLots[] = $pieces;
            $this->line($row['name'], $pieces, self::signed($row['pieces']), null, $row['into']);

            foreach ($row['rests'] as $rest) {
                $at  = $rest['place'] ?? $row['place'];
                $lot = $this->lot($rest['name'], $rest['thing'], null, $this->valueOf($rest['value'] ?? null), '', $at);
                $this->line($rest['name'], $lot, self::signed($rest['quantity']), null, $at);
            }
        }

        $head = [(string) $s->field('transaction_reference') => (string) $reference];

        // D-1596: what the booking cannot show in whole strips — the loss of a split — is written into its description.
        if (trim($note) !== '' && $s->hasField('description')) {
            $head[(string) $s->field('description')] = trim($note);
        }

        $cut = $this->finish($title, 'kind_consumption', $head);

        if ($scrap === []) {
            return $cut;
        }

        $this->start();

        foreach ($scrap as $bit) {
            $this->line($title, (string) $bit['lot'], self::signed(-$bit['pins']), null, $bit['place']);
        }

        $extra = [(string) $s->field('transaction_reference') => (string) $reference];

        if (trim($scrapReason) !== '' && $s->hasField('description')) {
            $extra[(string) $s->field('description')] = trim($scrapReason);
        }

        return [...$cut, ...$this->finish($title, $s->hasValue('kind_scrap') ? 'kind_scrap' : 'kind_consumption', $extra)];
    }

    /**
     * Plan 1.2 «Vereinzeln im Bestand als Buchung» (provisional): `$take` of a lot leave its place and come back there as
     * new lots of other materials — a set or an assortment box taken apart. The new lots keep the source's Bestellposition
     * (its Herkunft) and name the lot they came from; the Bezug is the source material. Kind «Verbrauch» like «Zerlegen»
     * (D-1596) until the model has a kind «Vereinzelung» of its own (a model act).
     *
     * 2.0 item 36 (provisional): «Demontage» books the same way with the kind `kind_dismantle` (act 894660).
     *
     * @param list<array{thing: int, quantity: float, name: string, value: array{amount: string, unit: string|null}|null}> $parts
     * @return list<array<string, mixed>>
     */
    public function separate(int $lot, int $place, float $take, ?int $purchase, array $parts, int $reference, string $title, string $note, string $kind = 'kind_consumption'): array
    {
        $s = $this->structure;

        if (! $s->hasField('transaction_reference')) {
            throw StockError::notConfigured('fields.transaction_reference');
        }

        $this->start();
        $this->line($title, (string) $lot, self::signed(-$take), null, $place);

        foreach ($parts as $part) {
            $new = $this->lot($part['name'], (string) $part['thing'], $purchase === null ? null : (string) $purchase, $this->valueOf($part['value']), $note, $place);
            $this->line($part['name'], $new, self::signed($part['quantity']), null, $place);
        }

        $head = [(string) $s->field('transaction_reference') => (string) $reference];

        if ($s->hasField('description')) {
            $head[(string) $s->field('description')] = $note;
        }

        return $this->finish($title, $kind !== 'kind_consumption' && $s->hasValue($kind) ? $kind : 'kind_consumption', $head);
    }

    /**
     * Plan 2.0 B12 «Satz packen» (provisional), the way back of {@see separate()}: the parts of `$sets` sets leave their lots
     * at one place and come back there as one new lot of the set material — one Vorgang, its Bezug the set material, kind
     * «Verbrauch» like «Vereinzeln». The set's value is what its parts were worth.
     *
     * @param list<array{lot: int, take: float}> $takes
     * @param array{amount: string, unit: string|null}|null $value per set
     * @return list<array<string, mixed>>
     */
    public function pack(array $takes, int $thing, float $sets, string $name, ?array $value, int $place, string $title, string $note): array
    {
        $s = $this->structure;

        if (! $s->hasField('transaction_reference')) {
            throw StockError::notConfigured('fields.transaction_reference');
        }

        $this->start();

        foreach ($takes as $take) {
            $this->line($title, (string) $take['lot'], self::signed(-$take['take']), null, $place);
        }

        $set = $this->lot($name, (string) $thing, null, $this->valueOf($value), $note, $place);
        $this->line($name, $set, self::signed($sets), null, $place);

        $head = [(string) $s->field('transaction_reference') => (string) $thing];

        if ($s->hasField('description')) {
            $head[(string) $s->field('description')] = $note;
        }

        return $this->finish($title, 'kind_consumption', $head);
    }

    /**
     * D-1143: the finished things of a build order as one Vorgang «Zugang» with the order as its Bezug — new lots at the
     * place, and cancelled pieces taken back from this order's lots.
     *
     * ⚠️ *INFERRED: the kind is the goods receipt without a purchase, like a count; a kind «Fertigung» of its own is not in
     * the model.*
     *
     * @param list<array{thing: int, quantity: float, name: string}> $new
     * @param list<array{lot: int, place: int, quantity: float, reverses?: int}> $back
     * @param string|null                                            $value price per piece in the reference currency (D-1425)
     * @param Calculation|null                                       $calculation D-1425: its frozen inputs, kept at this Vorgang
     * @return list<array<string, mixed>>
     */
    public function output(array $new, array $back, int $place, int $reference, string $title, bool $tested = false, int $stage = 0, ?string $value = null, ?Calculation $calculation = null): array
    {
        $s = $this->structure;

        if (! $s->hasField('transaction_reference')) {
            throw StockError::notConfigured('fields.transaction_reference');
        }

        $this->start();

        // D-1143: a finished board comes in untested; the test after the receipt (D-1002) frees it.
        // D-1177, his word «prüfung ist pflicht»: one tested in the manufacturing comes in as «funktioniert», tested today.
        $condition = $tested ? 'test_ok' : 'condition_untested';
        $untested  = $s->hasField('lot_condition') && $s->hasValue($condition);

        foreach ($new as $row) {
            // D-1425: the calculated price per piece of a finished board is its value.
            $lot = $this->lot($row['name'], (string) $row['thing'], null, $value === null ? null : $this->moneyPart(Quantity::amount($value), null), '', $place);

            if ($untested) {
                $this->changes[] = ['op' => 'set_values', 'record' => $lot, 'values' => [(string) $s->field('lot_condition') => (string) $s->value($condition)]
                    + ($tested && $s->hasField('lot_tested_on') ? [(string) $s->field('lot_tested_on') => $this->today] : [])];
            }

            // D-1303: a finished board starts its stage on the production's receipt line in the same act.
            if ($stage > 0 && $s->hasField('lot_stage')) {
                $this->changes[] = ['op' => 'set_values', 'record' => $lot, 'values' => [(string) $s->field('lot_stage') => (string) $stage]];
            }

            $this->line($row['name'], $lot, self::signed($row['quantity']), null, $place);
        }

        // D-1701: a row naming its receipt line is that line's Storno.
        foreach ($back as $row) {
            $this->line($title, (string) $row['lot'], self::signed(-$row['quantity']), null, $row['place'], $row['reverses'] ?? null);
        }

        $extra = [(string) $s->field('transaction_reference') => (string) $reference];

        // D-1425: one calculation per completion, at its receipt; the lots reach it through their lines.
        if ($calculation !== null && $s->hasField('transaction_calculation')) {
            $extra[(string) $s->field('transaction_calculation')] = ['kalkulation' => $this->calculationValues($calculation)];
        }

        return $this->finish($title, 'kind_receipt', $extra);
    }

    /**
     * D-1425: the calculation's inputs as the values of its part — money in the reference currency, times in seconds, the
     * price source only where a price was found.
     *
     * @return array<string, mixed>
     */
    private function calculationValues(Calculation $calculation): array
    {
        $s       = $this->structure;
        $number  = static fn (float $n): string => self::decimal($n, 4);
        $seconds = fn (float $n): array => $this->moneyPart($number($n), $s->hasValue('unit_second') ? (string) $s->value('unit_second') : null);
        $values  = [
            (string) $s->field('calc_wage')          => $this->moneyPart($number($calculation->wage), null),
            (string) $s->field('calc_setup_hours')   => $seconds($calculation->setupSeconds),
            (string) $s->field('calc_setup_divisor') => $number($calculation->divisor),
        ];

        if ($calculation->workSeconds !== null) {
            $values[(string) $s->field('calc_minutes')] = $seconds($calculation->workSeconds);
        }

        if ($calculation->testSeconds !== null && $s->hasField('calc_test_minutes')) {
            $values[(string) $s->field('calc_test_minutes')] = $seconds($calculation->testSeconds);
        }

        // D-1726: the consumables per solder joint, frozen with the calculation like the wage.
        if ($calculation->consumables !== null && $s->hasField('calc_consumables')) {
            $values[(string) $s->field('calc_consumables')] = $this->moneyPart($number($calculation->consumables), null);
        }

        if ($calculation->joints !== null && $s->hasField('calc_joints')) {
            $values[(string) $s->field('calc_joints')] = (string) $calculation->joints;
        }

        $sources = [
            BuildPrices::LOT           => $s->hasValue('price_source_lot') ? (string) $s->value('price_source_lot') : '',
            BuildPrices::LAST_PURCHASE => $s->hasValue('price_source_last_purchase') ? (string) $s->value('price_source_last_purchase') : '',
        ];
        $parts = [];

        foreach ($calculation->parts as $i => $part) {
            $row = [
                (string) $s->field('calc_part_thing')    => (string) $part['thing'],
                (string) $s->field('calc_part_quantity') => $number($part['quantity']),
            ];

            if ($part['lot'] > 0) {
                $row[(string) $s->field('calc_part_lot')] = (string) $part['lot'];
            }

            if ($part['unit_price'] !== null) {
                $row[(string) $s->field('calc_part_price')] = $this->moneyPart($number($part['unit_price']), null);
            }

            if (($sources[$part['source']] ?? '') !== '') {
                $row[(string) $s->field('calc_part_source')] = $sources[$part['source']];
            }

            $parts['teil' . $i] = $row;
        }

        $scrap = [];

        foreach ($calculation->scrap as $i => $piece) {
            $scrap['ausschuss' . $i] = [
                (string) $s->field('calc_scrap_thing')    => (string) $piece['thing'],
                (string) $s->field('calc_scrap_quantity') => $this->quantities->written($s->field('calc_scrap_quantity'), $number($piece['quantity']), (int) $piece['thing']),
            ];
        }

        return $values + ($parts === [] ? [] : [(string) $s->field('calc_parts') => $parts]) + ($scrap === [] ? [] : [(string) $s->field('calc_scrap') => $scrap]);
    }

    /**
     * D-1382: a correction as the inventory books it, for a reader over MCP — one Vorgang «Inventur/Korrektur» whose lines
     * add to or take from an existing lot at a place, or bring a new lot in at its place. Nothing is set on a lot's place
     * directly (D-1233); a new lot's place is where its first line puts it.
     *
     * @param list<array{lot: int, thing: int, purchase: int, place: int, quantity: string, value: ?string, name: string}> $rows
     * @return list<array<string, mixed>>
     */
    public function correction(array $rows, string $title, string $note): array
    {
        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        $this->start();

        foreach ($rows as $row) {
            if ($row['place'] <= 0) {
                throw new \InvalidArgumentException('A correction names its place.');
            }

            if ($row['lot'] > 0) {
                $amount = trim($row['quantity']);

                if (! is_numeric($amount) || (float) $amount === 0.0) {
                    throw new \InvalidArgumentException('A correction of a lot needs a quantity other than 0.');
                }

                $this->line($row['name'], (string) $row['lot'], $amount, null, $row['place']);

                continue;
            }

            if ($row['thing'] <= 0) {
                throw StockError::nothingToBook();
            }

            $quantity = Quantity::positive($row['quantity']);
            $value    = $row['value'] === null ? null : $this->moneyPart(Quantity::amount($row['value']), null);
            $lot      = $this->lot($row['name'], (string) $row['thing'], $row['purchase'] > 0 ? (string) $row['purchase'] : null, $value, $note, $row['place']);
            $this->line($row['name'], $lot, $quantity, $quantity, $row['place']);
        }

        return $this->finish($title, 'kind_count', []);
    }

    /**
     * D-1260: the goods of a sale leave in one Vorgang «Verkauf» whose Bezug is the sale.
     *
     * @param list<array{lot: int, place: int|null, quantity: string}> $rows
     * @return list<array<string, mixed>>
     */
    public function sale(array $rows, int $sale, string $title, array $quota = [], string $quotaTitle = ''): array
    {
        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        $this->start();

        foreach ($rows as $row) {
            $this->line($title, (string) $row['lot'], '-' . Quantity::positive($row['quantity']), null, $row['place']);
        }

        $changes = $this->saleDeal($title, $sale);

        // D-1720: a sale from an offer's quota takes back as much of the offer's reservation in the same act — the Storno names the sale.
        return $quota === [] ? $changes : [...$changes, ...$this->cancelReservation($sale, $quota, $quotaTitle !== '' ? $quotaTitle : $title, '')];
    }

    /**
     * D-1720: the Storno of a sale from a quota gives the offer its reservation back — per Storno line of the quota a line
     * «+Menge» naming it, so the position it cancelled is open again ({@see Reservations::from()}).
     *
     * @param array<int, array{thing: int, lot: int|null, quantity: float}> $lines Storno line → what it took back
     * @return list<array<string, mixed>>
     */
    public function restoreQuota(array $lines, int $sale, string $title, string $note): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses')) {
            throw StockError::notConfigured('fields.line_reverses');
        }

        $this->start();

        foreach ($lines as $line => $position) {
            $this->line($title, $position['lot'] === null ? '' : (string) $position['lot'], self::decimal($position['quantity'], 6), null, null, $line, $position['thing']);
        }

        $extra = ($s->hasField('transaction_reference') ? [(string) $s->field('transaction_reference') => (string) $sale] : [])
            + ($note !== '' && $s->hasField('description') ? [(string) $s->field('description') => $note] : []);

        return $this->finish($title, 'kind_reservation', $extra);
    }

    /**
     * D-1260, an old sale nobody booked stock for: a new lot comes in as «Nacherfassung» on the day of the sale and leaves
     * at once as «Verkauf» — two Vorgänge in one act, the stock of today unchanged, the history complete.
     *
     * @return list<array<string, mixed>>
     */
    public function backfill(string $name, int $thing, string $quantity, ?string $value, int $place, int $sale, string $title): array
    {
        $s      = $this->structure;
        $amount = Quantity::positive($quantity);

        $this->start();
        $lot = $this->lot($name, (string) $thing, null, $value === null ? null : $this->moneyPart(Quantity::amount($value), null), '', $place);
        $this->line($name, $lot, $amount, null, $place);
        $this->finish($name, 'kind_receipt', [(string) $s->field('transaction_reference') => (string) $sale]);

        $this->lineRefs  = [];
        $this->lineParts = [];
        $this->line($title, $lot, '-' . $amount, null, $place);

        return $this->saleDeal($title, $sale);
    }

    /** @return list<array<string, mixed>> */
    private function saleDeal(string $title, int $sale): array
    {
        $s = $this->structure;

        if (! $s->hasValue('kind_sale')) {
            throw StockError::notConfigured('values.kind_sale');
        }

        if (! $s->hasField('transaction_reference')) {
            throw StockError::notConfigured('fields.transaction_reference');
        }

        return $this->finish($title, 'kind_sale', [(string) $s->field('transaction_reference') => (string) $sale]);
    }

    /**
     * D-1036 for a consumption: a Vorgang «Verbrauch» whose lines put back what each line took, at its place, naming
     * the line it cancels. A reservation the consumption lowered is open again by as much (D-1088).
     *
     * @param list<array{lot: int, place: int|null, quantity: string, reverses: int}> $rows
     * @return list<array<string, mixed>>
     */
    public function cancelConsumption(array $rows, string $title, string $note): array
    {
        return $this->reversal($rows, $title, $note, 'kind_consumption');
    }

    /**
     * D-1036 for a count: a Vorgang «Inventur» whose lines take out what each counted line put in, naming the line it
     * cancels. The lot stays, at zero.
     *
     * @param list<array{lot: int, place: int|null, quantity: string, reverses: int}> $rows
     * @return list<array<string, mixed>>
     */
    public function cancelCount(array $rows, string $title, string $note): array
    {
        return $this->reversal($rows, $title, $note, 'kind_count');
    }

    /**
     * W1-01 (D-1036 instead of D-1009): a goods receipt taken back — a Vorgang «Wareneingang» of the same order whose lines
     * take out what each receipt line put in, naming the line they cancel. The lots stay, at zero.
     *
     * @param list<array{lot: int, place: int|null, quantity: string, reverses: int}> $rows
     * @return list<array<string, mixed>>
     */
    public function cancelReceipt(array $rows, int $order, string $title, string $note): array
    {
        return $this->reversal($rows, $title, $note, 'kind_receipt', [(string) $this->structure->field('transaction_order') => (string) $order]);
    }

    /**
     * Stefan 20.12.2026: a recording («Nacherfassung», D-1260) taken back — its receipt by a Vorgang «Wareneingang» and its goods
     * out by a Vorgang «Verkauf», both naming the sale and each line the line it cancels. Its lot stays, at zero.
     *
     * @param list<array{lot: int, place: int|null, quantity: string, reverses: int}> $receipt
     * @param list<array{lot: int, place: int|null, quantity: string, reverses: int}> $out
     * @return list<array<string, mixed>>
     */
    public function cancelRecording(array $receipt, array $out, int $sale, string $title, string $note): array
    {
        $bezug = [(string) $this->structure->field('transaction_reference') => (string) $sale];

        return [...$this->reversal($receipt, $title, $note, 'kind_receipt', $bezug), ...$this->reversal($out, $title, $note, 'kind_sale', $bezug)];
    }

    /**
     * A Storno Vorgang of `$kind`: per row one line naming the line it cancels (D-1036).
     *
     * @param list<array{lot: int, place: int|null, quantity: string, reverses: int}> $rows
     * @param array<string, string> $head further values of the Vorgang
     * @return list<array<string, mixed>>
     */
    private function reversal(array $rows, string $title, string $note, string $kind, array $head = []): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses')) {
            throw StockError::notConfigured('fields.line_reverses');
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        $this->start();

        foreach ($rows as $row) {
            $this->line($title, (string) $row['lot'], $row['quantity'], null, $row['place'], $row['reverses']);
        }

        $extra = $head + ($note !== '' && $s->hasField('description') ? [(string) $s->field('description') => $note] : []);

        return $this->finish($title, $kind, $extra);
    }

    /**
     * An Umbuchung (D-1039): one Vorgang, per row a line «−Menge» at the old place and «+Menge» at the new one — also
     * when a whole lot moves. The lot keeps its «Lagerort» (where it came in); where it lies now is the sum of its lines.
     * A Storno (D-1036) is the same with the places swapped and each line naming the line it cancels.
     *
     * D-1082: with `$reserved`, nothing reserved goes into a reserved area; `$bound` are the lots a reservation names.
     * D-1146: a pick for a build order names the order as its Bezug (`$reference`).
     *
     * D-1582: with `$reservations`, what leaves a reserved area ends the reservations naming it there — a Storno each, in
     * the same write ({@see Reservations::endedBy()}).
     *
     * @param list<TransferRow> $rows
     * @param array<int, true>  $bound
     * @return list<array<string, mixed>>
     */
    public function transfer(array $rows, string $title, Ledger $ledger, string $note = '', ?ReservedPlaces $reserved = null, array $bound = [], int $reference = 0, ?Reservations $reservations = null): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_location')) {
            throw StockError::notConfigured('fields.line_location');
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        $this->start();

        foreach ($rows as $row) {
            $quantity = Quantity::positive($row->quantity);

            if ($row->from === $row->to) {
                throw StockError::samePlace($row->lot);
            }

            if ((float) $quantity > $ledger->restAt($row->lot, $row->from) + 0.0000001) {
                throw StockError::notEnoughAt($row->lot, $row->from);
            }

            $reserved?->checkTransfer($row->lot, $row->from, $row->to, isset($bound[$row->lot]));

            $this->line($title, (string) $row->lot, '-' . $quantity, null, $row->from, $row->reversesOut);
            $this->line($title, (string) $row->lot, $quantity, null, $row->to, $row->reversesIn);
        }

        $extra = $note !== '' && $s->hasField('description') ? [(string) $s->field('description') => $note] : [];

        if ($reference > 0 && $s->hasField('transaction_reference')) {
            $extra[(string) $s->field('transaction_reference')] = (string) $reference;
        }

        $changes = $this->finish($title, 'kind_transfer', $extra);

        foreach ($reserved === null || $reservations === null ? [] : $reservations->endedBy($rows, $ledger, $reserved) as $deal => $positions) {
            $changes = [...$changes, ...$this->cancelReservation($reservations->subjectOf($deal), $positions, $title, $note)];
        }

        return $changes;
    }

    /**
     * D-1091: a box (a movable place) hung elsewhere is a Vorgang «Umlagerung» — the box in its own field and two positions
     * without a lot (− one at the old place, + one at the new), so from and to stay readable; the stock counts only
     * positions with a lot, so nothing in the box is rebooked. A place of 0 is the top level, written as a position
     * without a place.
     *
     * @return list<array<string, mixed>>
     */
    public function relocate(int $box, int $from, int $to, string $title): array
    {
        $s = $this->structure;

        if (! $s->hasValue('kind_relocation') || ! $s->hasField('transaction_carrier') || ! $s->hasField('line_location')) {
            throw StockError::notConfigured('values.kind_relocation, fields.transaction_carrier');
        }

        if ($from === $to) {
            throw StockError::samePlace($box);
        }

        $this->start();
        $this->line($title, '', '-1', null, $from);
        $this->line($title, '', '1', null, $to);

        return $this->finish($title, 'kind_relocation', [(string) $s->field('transaction_carrier') => (string) $box]);
    }

    /**
     * D-1083: positions of a subject's reservation. The first make the Vorgang «Reservierung» with its subject, date and
     * deadline; later ones join the open reservation of the same subject (one per subject). Checks of the quantities are
     * {@see Reservations::check()}'s.
     *
     * @param list<ReservationRow> $rows
     * @param int|null             $open the subject's open reservation
     * @return list<array<string, mixed>>
     */
    public function reserve(int $subject, string $deadline, array $rows, ?int $open, Table $transactions, string $title): array
    {
        $s = $this->structure;

        foreach (['transaction_reference', 'line_thing'] as $key) {
            if (! $s->hasField($key)) {
                throw StockError::notConfigured('fields.' . $key);
            }
        }

        if ($subject <= 0) {
            throw StockError::noSubject();
        }

        if ($rows === []) {
            throw StockError::nothingToBook();
        }

        $this->start();

        foreach ($rows as $row) {
            $this->line($title, $row->lot === null ? '' : (string) $row->lot, Quantity::positive($row->quantity), null, $row->place, null, $row->thing, $row->position);
        }

        $deadline = $this->deadline($deadline);

        if ($open === null) {
            return $this->finish($title, 'kind_reservation', [(string) $s->field('transaction_reference') => (string) $subject] + $deadline);
        }

        // D-1097: new parts join the parts the reservation holds; an aggregation is written whole, the old ids first.
        $this->changes[] = ['op' => 'set_values', 'record' => (string) $open, 'values' => [
            (string) $s->field('transaction_lines') => $s->composes('transaction_lines')
                ? $this->lineParts
                : ['values' => [...$transactions->all($open, $s->field('transaction_lines')), ...$this->lineRefs]],
        ] + $deadline];

        return $this->changes;
    }

    /**
     * D-1036 for a reservation: a Vorgang «Reservierung» whose lines take back what is left of the positions, each naming
     * the position it cancels.
     *
     * @param array<int, array{thing: int, lot: int|null, quantity: float}> $positions line → what to cancel
     * @return list<array<string, mixed>>
     */
    public function cancelReservation(int $subject, array $positions, string $title, string $note): array
    {
        $s = $this->structure;

        if (! $s->hasField('line_reverses')) {
            throw StockError::notConfigured('fields.line_reverses');
        }

        $this->start();

        foreach ($positions as $line => $position) {
            $this->line($title, $position['lot'] === null ? '' : (string) $position['lot'], '-' . self::decimal($position['quantity'], 6), null, null, $line, $position['thing']);
        }

        $extra = ($subject > 0 && $s->hasField('transaction_reference') ? [(string) $s->field('transaction_reference') => (string) $subject] : [])
            + ($note !== '' && $s->hasField('description') ? [(string) $s->field('description') => $note] : []);

        return $this->finish($title, 'kind_reservation', $extra);
    }

    /** @return array<string, string> the deadline's value, when one is given and the field is there */
    private function deadline(string $deadline): array
    {
        $deadline = trim($deadline);

        if ($deadline === '' || ! $this->structure->hasField('transaction_deadline')) {
            return [];
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline) !== 1) {
            throw StockError::notADate($deadline);
        }

        return [(string) $this->structure->field('transaction_deadline') => $deadline];
    }

    /**
     * D-1264: purchase → the thing it was booked or assigned as in the last booking built — an id, or the ref of a thing
     * made in the same act.
     *
     * @return array<int, string>
     */
    public function chosenThings(): array
    {
        return $this->chosen;
    }

    private function start(): void
    {
        $this->chosen    = [];
        $this->changes   = [];
        $this->lineRefs  = [];
        $this->lineParts = [];
    }

    /** The thing a purchase goes in as; a new one is created here, and the purchase is told its «Modell». */
    private function thingFor(int $purchase, ReceiptChoice $choice, Table $purchases): string
    {
        $s = $this->structure;

        if ($choice->keep) {
            $model = (int) $purchases->first($purchase, $s->field('purchase_model'));

            return $model > 0 ? $this->chosen[$purchase] = (string) $model : throw StockError::purchaseWithoutThing($purchase);
        }

        $thing = match (true) {
            $choice->new !== null   => '@' . $this->newThing($choice->new),
            $choice->thing !== null => (string) $choice->thing,
            default                 => throw StockError::purchaseWithoutThing($purchase),
        };

        $this->changes[] = ['op' => 'set_values', 'record' => $purchase, 'values' => [(string) $s->field('purchase_model') => $thing]];
        $this->chosen[$purchase] = $thing;

        return $thing;
    }

    /** D-995: a material that is not yet in the tree becomes a thing there, named; D-1071: with what its purchase tells about its Lager view. */
    private function newThing(NewThing $new): string
    {
        $ref = $this->ref('d');

        $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $new->node];
        $values = [(string) $this->structure->field('label') => trim($new->name)];

        foreach ($new->values as $relation => $value) {
            $values[(string) $relation] = $value;
        }

        $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values];

        if ($new->lager !== null) {
            array_push($this->changes, ...(new LagerChanges($this->structure))->save('@' . $ref, null, $new->lager, $this->ref('l')));
        }

        return $ref;
    }

    /** @param array<string, array<string, string>>|null $value */
    /**
     * Where each lot of this booking came in. D-1233, the report 2026-11-08 (HD15, SMD parts): an Umbuchung and then a changed «Lagerort»
     * of the lot counted it twice at the new place — the first line had no place of its own and followed the lot's field. So the
     * first line names its place too; the lot's field no longer moves anything booked.
     *
     * @var array<string, int>
     */
    private array $homes = [];

    private function homeOf(string $lot): ?int
    {
        return $this->homes[$lot] ?? null;
    }

    /** @param array<string, string> $extra further values of the lot, relation id → raw value */
    private function lot(string $name, string $thing, ?string $purchase, ?array $value, string $note, ?int $location = null, array $extra = []): string
    {
        $s   = $this->structure;
        $ref = $this->ref('l');

        $values = [
            (string) $s->field('label')        => $name,
            (string) $s->field('lot_thing')    => $thing,
            (string) $s->field('lot_location') => (string) ($location ?? $s->value('location_default')),
            (string) $s->field('lot_date')     => $this->today,
        ];

        if ($purchase !== null) {
            $values[(string) $s->field('lot_purchase')] = $purchase;
        }

        if ($value !== null) {
            $values[(string) $s->lotValueInput()] = $value;
        }

        if ($note !== '' && $s->hasField('description')) {
            $values[(string) $s->field('description')] = $note;
        }

        $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('lot')];
        $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values + $extra];
        $this->homes['@' . $ref] = (int) $values[(string) $s->field('lot_location')];
        $this->lotThings['@' . $ref] = ctype_digit($thing) ? (int) $thing : null;

        return '@' . $ref;
    }

    private function line(string $name, string $lot, string $quantity, ?string $counted, ?int $place = null, ?int $reverses = null, ?int $thing = null, ?int $position = null): void
    {
        $s   = $this->structure;
        $ref = $this->ref('p');

        $values = [(string) $s->field('label') => $name];

        // D-1083: a reservation position may name no lot, only its material.
        if ($lot !== '') {
            $values[(string) $s->field('line_lot')] = $lot;
        }

        // D-1656: the material's own unit where the line knows it, its lot's otherwise.
        $values[(string) $s->field('line_quantity')] = $this->quantities->written(
            $s->field('line_quantity'),
            $quantity,
            $thing ?? (array_key_exists($lot, $this->lotThings) ? $this->lotThings[$lot] : null),
            ctype_digit($lot) ? (int) $lot : null
        );

        if ($thing !== null) {
            $values[(string) $s->field('line_thing')] = (string) $thing;
        }

        if ($counted !== null) {
            $values[(string) $s->field('line_counted')] = $counted;
        }

        if ($place !== null && $place > 0 && $s->hasField('line_location')) {
            $values[(string) $s->field('line_location')] = (string) $place;
        }

        if ($reverses !== null) {
            $values[(string) $s->field('line_reverses')] = (string) $reverses;
        }

        if ($position !== null && $position > 0 && $s->hasField('line_position')) {
            $values[(string) $s->field('line_position')] = (string) $position;
        }

        // D-1097: a part has no ref of its own — nothing later in the list names a line, so none is needed.
        if ($s->composes('transaction_lines')) {
            $this->lineParts[$ref] = $values;

            return;
        }

        $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('line')];
        $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values];
        $this->lineRefs[] = '@' . $ref;
    }

    /**
     * The Vorgang itself, last: its «Positionen» name the lines created above — or, as a composition, hold them as parts.
     *
     * @param array<string, mixed> $extra
     * @return list<array<string, mixed>>
     */
    private function finish(string $title, string|int $kind, array $extra): array
    {
        $s   = $this->structure;
        $ref = $this->ref('v');

        $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('transaction')];
        $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [
            (string) $s->field('label')              => $title,
            (string) $s->field('transaction_kind')   => (string) (is_int($kind) ? $kind : $s->value($kind)),
            (string) $s->field('transaction_date')   => $this->today,
            (string) $s->field('transaction_source') => (string) $s->value('source_manual'),
            (string) $s->field('transaction_lines')  => $s->composes('transaction_lines') ? $this->lineParts : ['values' => $this->lineRefs],
        ] + $extra];

        return $this->changes;
    }

    /**
     * The purchase's price per piece as a new money part — landed price if it has one, else the price paid.
     *
     * @return array<string, array<string, string>>|null
     */
    private function priceOf(int $purchase, Table $purchases, Table $money): ?array
    {
        $s    = $this->structure;
        $part = $purchases->first($purchase, $s->field('purchase_landed_price'))
            ?? $purchases->first($purchase, $s->field('purchase_unit_price'));

        $amount = $part === null ? null : $money->first((int) $part, $s->field('money_amount'));

        return $amount === null ? null : $this->moneyPart($amount, $money->first((int) $part, $s->field('money_unit')));
    }

    /** @return array<string, array<string, string>> */
    /**
     * The value per piece of a counted row: as given, else the total over the counted quantity; neither is no value.
     *
     * @return array<string, array<string, string>>|null
     */
    private function countedValue(InventoryRow $row, string $quantity): ?array
    {
        if ($row->value !== null && $row->value !== '') {
            return $this->moneyPart(Quantity::amount($row->value), $row->unit);
        }

        if ($row->total === null || $row->total === '') {
            return null;
        }

        return $this->moneyPart(self::signed((float) Quantity::amount($row->total) / (float) $quantity), $row->unit);
    }

    /**
     * D-1398: a value per piece handed in as amount and unit, as a new money part; none stays none.
     *
     * @param array{amount: string, unit: string|null}|null $value
     * @return array<string, array<string, string>>|null
     */
    private function valueOf(?array $value): ?array
    {
        return $value === null ? null : $this->moneyPart($value['amount'], $value['unit']);
    }

    private function moneyPart(string $amount, ?string $unit): array
    {
        $s    = $this->structure;
        $unit ??= $s->hasValue('currency_default') ? (string) $s->value('currency_default') : null;

        $part = [(string) $s->field('money_amount') => $amount];

        if ($unit !== null) {
            $part[(string) $s->field('money_unit')] = $unit;
        }

        // A non-numeric key adds a new part (taxmod/apply, set_values).
        return ['neu' => $part];
    }

    private static function signed(float $quantity): string
    {
        return self::decimal($quantity, 6);
    }

    private function ref(string $prefix): string
    {
        return $prefix . ++$this->counter;
    }

    /**
     * A number as the model stores it (dot, no thousands, trailing zeros cut) — storage text, never display (D-1500, CD-1: the
     * core formats nothing for a reader; what a page shows goes through the modeller's `ListPage::number`/`money`).
     */
    private static function decimal(float $value, int $places): string
    {
        $text = number_format($value, $places, '.', '');
        $text = str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;

        return $text === '-0' ? '0' : $text;
    }

}
