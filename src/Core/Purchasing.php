<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Purchasing in three steps (D-1027): a demand without a supplier, a source per position, an order per supplier.
 *
 * A demand is an order «Entwurf» without «Händler»; a supplier's draft is an order «Entwurf» with one. Choosing a source
 * moves the purchase from the demand into its supplier's draft and lets it point back at the demand, so the demand stays
 * the bracket — all parts of a project, bought from several suppliers. Every step has its way back.
 *
 * D-1097, D-1098: when the order's «Positionen» is a composition in the model, a purchase is a part of its order — a new one
 * is written as a part of it, and choosing a source re-hangs it with `move_part`, keeping its id. While it is an aggregation,
 * the order's list of ids is rewritten as before ({@see Structure::composes()}).
 *
 * ```mermaid
 * flowchart LR
 *   M["Material «Nachbestellen»"] --> B["Bedarf (Entwurf, kein Händler)"]
 *   B -->|Bezugsquelle| E["Entwurf beim Händler"] -->|bestellt| O["Bestellung «bestellt»"]
 *   E -->|zurück| B
 *   O -->|zurück| E
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/einkauf.md
 */
final class Purchasing
{
    /** @var list<array<string, mixed>> */
    private array $changes = [];

    private int $counter = 0;

    private readonly QuantityParts $quantities;

    /**
     * @param (\Closure(list<int>): list<int>)|null $standardShops Stefan 16.12. (Karte «Jetzt bauen»): the firms every new demand
     *                                              starts «Angefragt bei» with, so their columns stand from the start; asked only
     *                                              when a demand is made, with its materials (Stefan 01.01.2027: bare boards
     *                                              start with the board makers)
     */
    public function __construct(private readonly Structure $structure, private readonly string $today, ?QuantityParts $quantities = null, private readonly ?\Closure $standardShops = null)
    {
        $this->quantities = $quantities ?? QuantityParts::plain();
    }

    /** A demand: a draft without a supplier. */
    public function isDemand(int $order, Table $orders): bool
    {
        return $this->isDraft($order, $orders) && $this->merchantOf($order, $orders) === '';
    }

    /**
     * D-1320 ergänzt, his word 2026-11-14 «wenn ein bedarf bestellt ist geht er in ein oder mehrere bestellungen über»: a demand
     * with no position of its own whose positions all went to suppliers has passed on. It stays as their bracket, unlisted.
     *
     * @param array<int, true> $brackets demands that purchases name as theirs, from {@see self::brackets()}
     */
    public function hasPassedOn(int $order, Table $orders, array $brackets): bool
    {
        return isset($brackets[$order]) && $this->isDemand($order, $orders) && $orders->all($order, $this->structure->field('order_lines')) === [];
    }

    /**
     * D-1320 ergänzt, his words 2026-11-15 «den bedarf auf beendet setzen und nach nem monat geht er nach archiviert»: what a
     * passed-on demand is now — «beendet», or «archiviert» once every order it went into is placed and the newest was placed
     * at least `$days` ago. Reckoned from the positions and the dates, never stored. '' for a demand still open.
     *
     * @param array<int, true>      $brackets  from {@see self::brackets()}
     * @param array<int, list<int>> $into      demand → the orders its positions stand in, from {@see self::passedInto()}
     * @param array<int, string>    $orderedOn order → the day it was placed, YYYY-MM-DD
     */
    public function endState(int $demand, Table $orders, array $brackets, array $into, array $orderedOn, string $today, int $days): string
    {
        if (! $this->hasPassedOn($demand, $orders, $brackets)) {
            return '';
        }

        $newest = '';

        foreach ($into[$demand] ?? [] as $order) {
            if ($this->isDraft($order, $orders) || ($orderedOn[$order] ?? '') === '') {
                return 'beendet';
            }

            $newest = max($newest, substr($orderedOn[$order], 0, 10));
        }

        return $newest !== '' && $newest <= date('Y-m-d', (int) strtotime($today . ' -' . max(1, $days) . ' days')) ? 'archiviert' : 'beendet';
    }

    /**
     * The orders the positions of each demand stand in now, in one pass over the orders.
     *
     * @return array<int, list<int>> demand → orders
     */
    public function passedInto(Table $orders, Table $purchases): array
    {
        $field = $this->structure->field('purchase_demand');
        $into  = [];

        foreach ($orders->ids() as $order) {
            foreach ($orders->all($order, $this->structure->field('order_lines')) as $line) {
                $demand = (int) $purchases->first((int) $line, $field);

                if ($demand > 0 && $demand !== $order && ! in_array($order, $into[$demand] ?? [], true)) {
                    $into[$demand][] = $order;
                }
            }
        }

        return $into;
    }

    /**
     * The demands some purchase names as its bracket, in one pass.
     *
     * @return array<int, true>
     */
    public function brackets(Table $purchases): array
    {
        $field = $this->structure->field('purchase_demand');
        $out   = [];

        foreach ($purchases->ids() as $id) {
            $demand = (int) $purchases->first($id, $field);

            if ($demand > 0) {
                $out[$demand] = true;
            }
        }

        return $out;
    }

    public const STAGES = ['demand', 'offer', 'list', 'ordered', 'received', 'cancelled'];

    /**
     * Stage 1.3 (Stefan 23.12. «Ja, Bestellposition»): the order item is the Vorgang — its stage is read from where it stands,
     * never stored: in a demand (with an offer chosen once it names an article number or a price), on a supplier's list
     * (Einkaufsliste), ordered, received (a lot came in) or cancelled. '' for an item in no order.
     *
     * @param array<int, true> $received purchases a lot came in for
     */
    public function stageOf(int $purchase, ?int $order, Table $orders, Table $purchases, array $received = []): string
    {
        $s = $this->structure;

        return match (true) {
            isset($received[$purchase])                => 'received',
            $order === null                            => '',
            $this->isCancelled($order, $orders)        => 'cancelled',
            $this->isOrdered($order, $orders)          => 'ordered',
            $this->isSupplierDraft($order, $orders)    => 'list',
            $this->isDemand($order, $orders)           => trim((string) ($s->hasField('purchase_number') ? $purchases->first($purchase, $s->field('purchase_number')) ?? '' : '')) !== ''
                || $purchases->first($purchase, $s->field('purchase_unit_price')) !== null ? 'offer' : 'demand',
            default                                    => '',
        };
    }

    /** A supplier's draft: a draft with a supplier, not yet ordered. */
    public function isSupplierDraft(int $order, Table $orders): bool
    {
        return $this->isDraft($order, $orders) && $this->merchantOf($order, $orders) !== '';
    }

    public function isOrdered(int $order, Table $orders): bool
    {
        $s = $this->structure;

        // D-1038: shipped and delivered are still ordered — nothing of it is booked yet.
        return $this->statusIs($order, $orders, 'status_ordered') || $this->statusIs($order, $orders, 'status_shipped') || $this->statusIs($order, $orders, 'status_delivered');
    }

    public function isCancelled(int $order, Table $orders): bool
    {
        return $this->statusIs($order, $orders, 'status_cancelled');
    }

    public function merchantOf(int $order, Table $orders): string
    {
        $s = $this->structure;

        return $s->hasField('order_merchant') ? trim((string) $orders->first($order, $s->field('order_merchant'))) : '';
    }

    /**
     * The quantity «Nachbestellen» proposes: what is missing to the minimum, counting what is already on its way; at least 1.
     */
    public static function proposedQuantity(?float $minimum, float $stock, float $open): int
    {
        if ($minimum === null || $minimum <= 0.0) {
            return 1;
        }

        return max(1, (int) ceil($minimum - $stock - $open));
    }

    /**
     * Per thing, the quantity in drafts and ordered orders — what is wanted or coming but not yet in stock.
     *
     * Earth-e2e 20.12. (Abfrage «Arduino Nano 33 IoT»: Gewünscht/Bestellt 1 = Am Lager 1): an order stays «zugestellt» after its
     * receipt, so a line a lot already names is in stock and no longer counted here.
     *
     * @param array<int, true> $received purchases some lot names ({@see \TaxmodStock\WordPress\StockService::receivedPurchases()})
     * @return array<int, float> thing → quantity
     */
    public function openQuantities(Table $orders, Table $purchases, array $received = []): array
    {
        $s   = $this->structure;
        $out = [];

        foreach ($orders->ids() as $order) {
            if (! $this->isDraft($order, $orders) && ! $this->isOrdered($order, $orders)) {
                continue;
            }

            foreach ($orders->all($order, $s->field('order_lines')) as $line) {
                if (isset($received[(int) $line])) {
                    continue;
                }

                $thing = (int) $purchases->first((int) $line, $s->field('purchase_model'));

                if ($thing > 0) {
                    $out[$thing] = ($out[$thing] ?? 0.0) + (float) ($purchases->first((int) $line, $s->field('purchase_quantity')) ?? 0);
                }
            }
        }

        return $out;
    }

    /**
     * «Nachbestellen»: the things go into a demand — an open one, or a new one with this name. A thing already in the
     * demand gets the quantity added instead of a second position.
     *
     * Stefan 07.12.: a row may name its Bezug (`reference`, a production order, project or sale); a thing held for another
     * Bezug gets a position of its own, so every position knows what it is wanted for.
     *
     * @param array<int, array{label: string, quantity: string, reference?: int}> $things thing → its label, the quantity and its Bezug
     * @return list<array<string, mixed>>
     */
    public function reorder(array $things, ?int $demand, string $newName, Table $orders, Table $purchases): array
    {
        $s = $this->structure;

        if ($things === []) {
            throw StockError::nothingToBook();
        }

        $this->start();

        if ($demand !== null) {
            // His word 2026-11-14 «wenn ich in der Bestellung bin … eine Position hinzufügen»: a supplier's draft takes one as well.
            if (! $orders->has($demand) || ! ($this->isDemand($demand, $orders) || $this->isSupplierDraft($demand, $orders))) {
                throw StockError::notADemand($demand);
            }

            $record = (string) $demand;
            $lines  = $orders->all($demand, $s->field('order_lines'));
        } else {
            $newName = trim($newName);

            if ($newName === '') {
                throw StockError::demandWithoutName();
            }

            $record          = '@' . $this->ref('b');
            $lines           = [];
            $this->changes[] = ['op' => 'create_record', 'ref' => substr($record, 1), 'node' => $s->node('order')];
            $this->changes[] = ['op' => 'set_values', 'record' => $record, 'values' => $this->draftValues($newName, '', array_map('intval', array_keys($things)))];
        }

        $held = [];

        foreach ($lines as $line) {
            $held[$this->heldKey((int) $purchases->first((int) $line, $s->field('purchase_model')), $this->referenceOf((int) $line, $purchases))] = (int) $line;
        }

        $added = [];

        foreach ($things as $thing => $row) {
            // D-1667: a quantity in its unit — 2,5 m is not cut to 2.
            $quantity  = Quantity::positive($row['quantity']);
            $reference = max(0, (int) ($row['reference'] ?? 0));
            $key       = $this->heldKey($thing, $reference);

            if (isset($held[$key])) {
                $was             = $purchases->first($held[$key], $s->field('purchase_quantity'));
                $sum             = QuantityParts::text((float) ($was ?? 0) + (float) $quantity);
                $this->changes[] = ['op' => 'set_values', 'record' => (string) $held[$key], 'values' => [(string) $s->field('purchase_quantity') => $was !== null
                    ? $this->quantities->rewritten($s->field('purchase_quantity'), $sum)
                    : $this->quantities->written($s->field('purchase_quantity'), $sum, $thing)]];
                continue;
            }

            $ref    = $this->ref('k');
            $values = [
                (string) $s->field('label')                 => trim($row['label']) !== '' ? trim($row['label']) : '#' . $thing,
                (string) $s->field('purchase_model')        => (string) $thing,
                (string) $s->field('purchase_quantity')     => $this->quantities->written($s->field('purchase_quantity'), $quantity, $thing),
                (string) $s->field('purchase_undetermined') => '0',
            ] + $this->referenceValue($reference);

            // D-1097: a part of the demand when «Positionen» is a composition, else a purchase of its own the demand lists.
            if ($s->composes('order_lines')) {
                $added[$ref] = $values;
                continue;
            }

            $added[]         = '@' . $ref;
            $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('purchase')];
            $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values];
        }

        if ($added !== []) {
            $this->changes[] = ['op' => 'set_values', 'record' => $record, 'values' => [(string) $s->field('order_lines') => $s->composes('order_lines') ? $added : ['values' => [...$lines, ...$added]]]];
        }

        return $this->changes;
    }

    /**
     * «Bezugsquelle wählen»: the position leaves its demand for the supplier's draft — the open one of that supplier, or
     * a new one — and keeps the demand as its bracket. Article number and price per piece come along where given.
     *
     * Stefan 07.12. «ein Bedarf kann in mehrere Bestellungen enden»: with a `$quantity` below the position's, only that much
     * goes — as a new position with the same material, Bezug and demand — and the rest stays in the demand.
     *
     * @return list<array<string, mixed>>
     */
    public function source(int $demand, int $purchase, string $merchant, string $number, ?string $unitPrice, Table $orders, Table $purchases, ?string $quantity = null): array
    {
        $s        = $this->structure;
        $merchant = trim($merchant);

        if (! $orders->has($demand) || ! $this->isDemand($demand, $orders)) {
            throw StockError::notADemand($demand);
        }

        $lines = $orders->all($demand, $s->field('order_lines'));

        if (! in_array((string) $purchase, $lines, true)) {
            throw StockError::notInOrder($purchase);
        }

        if ($merchant === '') {
            throw StockError::noMerchant();
        }

        $this->start();
        $draft = $this->draftOf($merchant, $orders);

        if ($draft === null) {
            $target          = '@' . $this->ref('e');
            $draftLines      = [];
            $label           = $merchant . ' · ' . trim((string) $orders->first($demand, $s->field('label')));
            $this->changes[] = ['op' => 'create_record', 'ref' => substr($target, 1), 'node' => $s->node('order')];
            $this->changes[] = ['op' => 'set_values', 'record' => $target, 'values' => $this->draftValues($label, $merchant)];
        } else {
            $target     = (string) $draft;
            $draftLines = $orders->all($draft, $s->field('order_lines'));
        }

        $values = [(string) $s->field('purchase_demand') => (string) $demand];

        if ($s->hasField('purchase_number') && trim($number) !== '') {
            $values[(string) $s->field('purchase_number')] = trim($number);
        }

        if ($unitPrice !== null && trim($unitPrice) !== '') {
            $values[(string) $s->field('purchase_unit_price')] = $this->moneyPart(Quantity::amount($unitPrice), $purchases->first($purchase, $s->field('purchase_unit_price')) !== null);
        }

        $held  = (float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 0);
        $taken = $quantity === null || trim($quantity) === '' ? null : (float) Quantity::positive($quantity);

        if ($taken !== null && $held > 0.0 && $taken < $held - 1e-9) {
            return $this->sourcePart($demand, $purchase, $target, $draftLines, $values, $held, $taken, $purchases);
        }

        // Stefan 11.12. (E9): more than a Bezug wants is bought as asked, but only what was wanted stays for the Bezug — the rest is
        // its own position without Bezug, so the receipt reserves the 2 and leaves the 8 free. «Zurück in Bedarf» takes both back.
        $surplus = $taken !== null && $held > 0.0 && $taken > $held + 1e-9 && $this->referenceOf($purchase, $purchases) > 0 ? $taken - $held : 0.0;

        // Stefan 07.12. «um die Menge richtig zu bestimmen»: more than wanted (a minimum, a pack, a reel) is bought as asked.
        if ($surplus === 0.0 && $taken !== null && $taken > $held + 1e-9) {
            $field                  = $s->field('purchase_quantity');
            $thing                  = (int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0);
            $values[(string) $field] = $purchases->first($purchase, $field) !== null
                ? $this->quantities->rewritten($field, QuantityParts::text($taken))
                : $this->quantities->written($field, QuantityParts::text($taken), $thing > 0 ? $thing : null);
        }

        $this->changes[] = ['op' => 'set_values', 'record' => (string) $purchase, 'values' => $values];

        $part = $surplus > 0.0 ? $this->surplusPart($purchase, $surplus, $values, $purchases) : null;

        // D-1098, his word «f2 wecheln erlauben»: the part is re-hung, its id stays — no list is rewritten.
        if ($s->composes('order_lines')) {
            $this->changes[] = $this->movePart($purchase, $target);

            if ($part !== null) {
                $this->changes[] = ['op' => 'set_values', 'record' => $target, 'values' => [(string) $s->field('order_lines') => [$this->ref('t') => $part]]];
            }

            return $this->changes;
        }

        $added = [(string) $purchase];

        if ($part !== null) {
            $ref             = $this->ref('t');
            $added[]         = '@' . $ref;
            $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('purchase')];
            $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $part];
        }

        $this->changes[] = ['op' => 'set_values', 'record' => (string) $demand, 'values' => [(string) $s->field('order_lines') => ['values' => array_values(array_diff($lines, [(string) $purchase]))]]];
        $this->changes[] = ['op' => 'set_values', 'record' => $target, 'values' => [(string) $s->field('order_lines') => ['values' => [...$draftLines, ...$added]]]];

        return $this->changes;
    }

    /**
     * Stefan 11.12. (E9): the part of a sourced quantity beyond what its Bezug wants — same material, label, number, price and
     * demand, no Bezug: it fills the stock.
     *
     * @param array<string, mixed> $values number, price and demand of the sourced position
     * @return array<string, mixed>
     */
    private function surplusPart(int $purchase, float $surplus, array $values, Table $purchases): array
    {
        $s     = $this->structure;
        $thing = (int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0);
        $field = $s->field('purchase_quantity');

        return [
            (string) $s->field('label')                 => (string) ($purchases->first($purchase, $s->field('label')) ?? ''),
            (string) $s->field('purchase_model')        => (string) $thing,
            (string) $field                             => $this->quantities->written($field, QuantityParts::text($surplus), $thing > 0 ? $thing : null),
            (string) $s->field('purchase_undetermined') => '0',
        ] + $values;
    }

    /**
     * Back from the supplier's draft into the demand it came from. A draft left without positions is cancelled, not deleted.
     *
     * @return list<array<string, mixed>>
     */
    public function unsource(int $draft, int $purchase, Table $orders, Table $purchases): array
    {
        return $this->unsourceMany($draft, [$purchase], $orders, $purchases);
    }

    /**
     * The positions of a demand that went to a supplier: they point at the demand and stand in another order now — not the
     * ones back in the demand itself («Zurück in den Bedarf» keeps the pointer), nor those of a cancelled order (e2e 0.64.345:
     * «2 Positionen · 2 beim Händler» after taking both back).
     *
     * @return list<int>
     */
    public function sourcedFrom(int $demand, Table $orders, Table $purchases): array
    {
        $s = $this->structure;

        if (! $s->hasField('purchase_demand')) {
            return [];
        }

        $in = [];

        foreach ($orders->ids() as $order) {
            foreach ($orders->all($order, $s->field('order_lines')) as $line) {
                $in[(int) $line] = $order;
            }
        }

        return array_values(array_filter($purchases->ids(), fn (int $id): bool => (int) $purchases->first($id, $s->field('purchase_demand')) === $demand
            && ($in[$id] ?? 0) > 0 && $in[$id] !== $demand && ! $this->isCancelled($in[$id], $orders)));
    }

    /** Stefan 08.12.: a supplier draft with at least one position that came from a demand — it can go back. */
    public function hasDemandLines(int $draft, Table $orders, Table $purchases): bool
    {
        $s = $this->structure;

        if (! $s->hasField('purchase_demand') || ! $orders->has($draft) || ! $this->isSupplierDraft($draft, $orders)) {
            return false;
        }

        foreach ($orders->all($draft, $s->field('order_lines')) as $line) {
            if ((int) $purchases->first((int) $line, $s->field('purchase_demand')) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Stefan 08.12. «bestellung zurück nach bedarf geht nicht?» (D-1611 Rückweg als Mehrfachaktion): several positions of a
     * supplier draft back into the demands they came from, as one act; `[]` takes every position that came from a demand.
     * A draft left empty is cancelled, as with one position.
     *
     * @param list<int> $picked
     * @return list<array<string, mixed>>
     */
    public function unsourceMany(int $draft, array $picked, Table $orders, Table $purchases): array
    {
        $s = $this->structure;

        if (! $orders->has($draft) || ! $this->isSupplierDraft($draft, $orders)) {
            throw StockError::notADraft($draft);
        }

        $lines = $orders->all($draft, $s->field('order_lines'));
        $demandOf = static fn (int $purchase): int => (int) $purchases->first($purchase, $s->field('purchase_demand'));

        if ($picked === []) {
            $picked = array_values(array_filter(array_map('intval', $lines), static fn (int $p): bool => $demandOf($p) > 0));
        }

        if ($picked === []) {
            throw StockError::nothingToBook();
        }

        $into = [];

        foreach (array_values(array_unique($picked)) as $purchase) {
            $demand = $demandOf($purchase);

            if (! in_array((string) $purchase, $lines, true)) {
                throw StockError::notInOrder($purchase);
            }

            if ($demand <= 0 || ! $orders->has($demand) || ! $this->isDemand($demand, $orders)) {
                throw StockError::notADemand($demand);
            }

            $into[$demand][] = (string) $purchase;
        }

        $moved     = array_merge(...array_values($into));
        $left      = array_values(array_diff($lines, $moved));
        $cancelled = $left === [] && $s->hasValue('status_cancelled') ? [(string) $s->field('order_status') => (string) $s->value('status_cancelled')] : [];
        $this->start();

        // D-1098: back into the demand by re-hanging the part; only a draft left empty still needs its status.
        if ($s->composes('order_lines')) {
            foreach ($into as $demand => $parts) {
                foreach ($parts as $part) {
                    $this->changes[] = $this->movePart((int) $part, (string) $demand);
                }
            }

            if ($cancelled !== []) {
                $this->changes[] = ['op' => 'set_values', 'record' => (string) $draft, 'values' => $cancelled];
            }

            return $this->changes;
        }

        foreach ($into as $demand => $parts) {
            $this->changes[] = ['op' => 'set_values', 'record' => (string) $demand, 'values' => [(string) $s->field('order_lines') => ['values' => [...$orders->all($demand, $s->field('order_lines')), ...$parts]]]];
        }

        $this->changes[] = ['op' => 'set_values', 'record' => (string) $draft, 'values' => [(string) $s->field('order_lines') => ['values' => $left]] + $cancelled];

        return $this->changes;
    }

    /**
     * C5 (D-1320): positions of a demand moved together into another demand or a new one of this name; each keeps its
     * id (D-1098). A demand left empty stays, as an empty bracket he removes himself.
     *
     * Stefan 08.12. «2 LCSC-Listen … mergen, beziehungsweise Listen aufteilen»: a supplier's draft the same way — into another
     * draft of the same supplier or a new one; the position keeps its id, so its demand and Bezug stay.
     *
     * @param list<int> $positions
     * @return list<array<string, mixed>>
     */
    public function moveLines(int $from, array $positions, ?int $to, string $newName, Table $orders): array
    {
        $s = $this->structure;

        if (! $orders->has($from) || ! ($this->isDemand($from, $orders) || $this->isSupplierDraft($from, $orders))) {
            throw StockError::notADemand($from);
        }

        $merchant = $this->merchantOf($from, $orders);
        $lines    = $orders->all($from, $s->field('order_lines'));

        foreach ($positions as $position) {
            if (! in_array((string) $position, $lines, true)) {
                throw StockError::notInOrder($position);
            }
        }

        if ($positions === [] || $to === $from) {
            throw StockError::nothingToBook();
        }

        $this->start();

        if ($to !== null) {
            $this->sameKind($to, $merchant, $orders);
            $target      = (string) $to;
            $targetLines = $orders->all($to, $s->field('order_lines'));
        } else {
            $newName = trim($newName);

            if ($newName === '') {
                throw StockError::demandWithoutName();
            }

            $target          = '@' . $this->ref('b');
            $targetLines     = [];
            $this->changes[] = ['op' => 'create_record', 'ref' => substr($target, 1), 'node' => $s->node('order')];
            $this->changes[] = ['op' => 'set_values', 'record' => $target, 'values' => $this->draftValues($newName, $merchant)];
        }

        if ($s->composes('order_lines')) {
            foreach ($positions as $position) {
                $this->changes[] = $this->movePart($position, $target);
            }

            return $this->changes;
        }

        $moved           = array_map('strval', $positions);
        $this->changes[] = ['op' => 'set_values', 'record' => (string) $from, 'values' => [(string) $s->field('order_lines') => ['values' => array_values(array_diff($lines, $moved))]]];
        $this->changes[] = ['op' => 'set_values', 'record' => $target, 'values' => [(string) $s->field('order_lines') => ['values' => [...$targetLines, ...$moved]]]];

        return $this->changes;
    }

    /**
     * One merge for every list of orders still open (Stefan 08.12. drafts, 11.12. «hat ja da nix mit händler zu tun ist einfach
     * ne gruppierung»): every position into the oldest, each keeping its id (so demand and Bezug stay); «Angefragt bei» firms are
     * added to it. Only what is one kind merges: demands with demands, a supplier's drafts only with drafts of the same supplier,
     * since a draft is what goes to that shop. An order left empty is dropped («Verworfen», not deleted), unless purchases still
     * name it as their bracket (D-1320): then it stays, passed on. The way back: «Wiederherstellen» and «Verschieben nach …» (D-1611).
     *
     * @param list<int>        $merged
     * @param array<int, true> $brackets demands that purchases name as theirs, from {@see self::brackets()}
     * @return list<array<string, mixed>>
     */
    public function merge(array $merged, Table $orders, array $brackets = []): array
    {
        $s      = $this->structure;
        $merged = array_values(array_unique(array_map('intval', $merged)));
        sort($merged);

        if (count($merged) < 2) {
            throw StockError::nothingToBook();
        }

        $into = $merged[0];

        foreach ($merged as $order) {
            if (! $orders->has($order) || ! $this->isDraft($order, $orders)) {
                throw StockError::notADraft($order);
            }

            $this->sameKind($order, $this->merchantOf($into, $orders), $orders);
        }

        $asked = $s->hasField('order_asked') ? array_map('intval', $orders->all($into, $s->field('order_asked'))) : [];
        $more  = $asked;
        $this->start();
        $all = $orders->all($into, $s->field('order_lines'));

        foreach (array_slice($merged, 1) as $order) {
            $lines = $orders->all($order, $s->field('order_lines'));

            if ($s->composes('order_lines')) {
                foreach ($lines as $line) {
                    $this->changes[] = $this->movePart((int) $line, (string) $into);
                }
            } else {
                $this->changes[] = ['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_lines') => ['values' => []]]];
                $all             = [...$all, ...$lines];
            }

            if ($s->hasField('order_asked')) {
                $more = [...$more, ...array_map('intval', $orders->all($order, $s->field('order_asked')))];
            }

            if (! isset($brackets[$order])) {
                $this->changes[] = ['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_status') => (string) $s->value('status_cancelled')]];
            }
        }

        if (! $s->composes('order_lines')) {
            $this->changes[] = ['op' => 'set_values', 'record' => (string) $into, 'values' => [(string) $s->field('order_lines') => ['values' => $all]]];
        }

        $more = array_values(array_unique(array_filter($more)));

        if ($s->hasField('order_asked') && array_diff($more, $asked) !== []) {
            $this->changes[] = ['op' => 'set_values', 'record' => (string) $into, 'values' => [(string) $s->field('order_asked') => ['values' => array_map('strval', $more)]]];
        }

        return $this->changes;
    }

    /** A move's target: a demand for a demand, a draft of the same supplier for a supplier's draft. */
    private function sameKind(int $to, string $merchant, Table $orders): void
    {
        if ($merchant === '') {
            if (! $orders->has($to) || ! $this->isDemand($to, $orders)) {
                throw StockError::notADemand($to);
            }

            return;
        }

        if (! $orders->has($to) || ! $this->isSupplierDraft($to, $orders)) {
            throw StockError::notADraft($to);
        }

        if (mb_strtolower($this->merchantOf($to, $orders)) !== mb_strtolower($merchant)) {
            throw StockError::otherMerchant($to);
        }
    }

    /**
     * A position's quantity in a demand or a supplier's draft — and, Stefan 07.12. «wenn ich bei Mouser die Bestellung abgegeben
     * habe, könnte ich die Mengen noch anpassen … es wird mehr geliefert», in an order placed, as long as the position is not
     * received yet. After the receipt the goods receipt corrects it (D-1036, Storno).
     *
     * @param array<int, true> $received purchases some lot already names
     * @return list<array<string, mixed>>
     */
    public function setQuantity(int $order, int $purchase, string $quantity, Table $orders, ?Table $purchases = null, array $received = []): array
    {
        $s = $this->structure;
        $this->requireOpenLine($order, $purchase, $orders, $received);
        $number = Quantity::positive($quantity);
        $held   = $purchases?->first($purchase, $s->field('purchase_quantity'));
        $thing  = $purchases === null ? null : ((int) $purchases->first($purchase, $s->field('purchase_model')) ?: null);

        // D-1667: the part the position holds keeps its unit; a position without a quantity gets a new part.
        return [['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $s->field('purchase_quantity') => $held !== null || $purchases === null
            ? $this->quantities->rewritten($s->field('purchase_quantity'), $number)
            : $this->quantities->written($s->field('purchase_quantity'), $number, $thing)]]];
    }

    /**
     * A position taken out of a demand or a supplier's draft; «Nachbestellen» brings it back.
     *
     * @return list<array<string, mixed>>
     */
    public function removeLine(int $order, int $purchase, Table $orders): array
    {
        $s     = $this->structure;
        $lines = $this->requireDraftLine($order, $purchase, $orders);

        $cancel = $this->cancelledWhenEmptied($order, $lines, [$purchase], $orders);

        // D-1097: removing a part takes it off its order's list as well.
        if ($s->composes('order_lines')) {
            return [['op' => 'remove_record', 'record' => (string) $purchase], ...$cancel];
        }

        return [
            ['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_lines') => ['values' => array_values(array_diff($lines, [(string) $purchase]))]]],
            ['op' => 'remove_record', 'record' => (string) $purchase],
            ...$cancel,
        ];
    }

    /**
     * Stefan 08.12. «massen bearbeitung»: the ticked positions of a demand or draft removed in one act.
     *
     * @param list<int> $positions
     * @return list<array<string, mixed>>
     */
    public function removeLines(int $order, array $positions, Table $orders): array
    {
        $s = $this->structure;

        if ($positions === []) {
            throw StockError::nothingToBook();
        }

        $lines   = [];
        $changes = [];

        foreach ($positions as $purchase) {
            $lines     = $this->requireDraftLine($order, $purchase, $orders);
            $changes[] = ['op' => 'remove_record', 'record' => (string) $purchase];
        }

        if (! $s->composes('order_lines')) {
            array_unshift($changes, ['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_lines') => ['values' => array_values(array_diff($lines, array_map('strval', $positions)))]]]);
        }

        return [...$changes, ...$this->cancelledWhenEmptied($order, $lines, $positions, $orders)];
    }

    /**
     * D-1611 (Prüftor 09.12., e2e 0.64.347): a supplier's draft emptied by removing its positions is dropped, as «zurück in Bedarf»
     * drops it — the way back is «Wiederherstellen» under «Verworfen». A demand stays, empty.
     *
     * @param list<string> $lines
     * @param list<int>    $removed
     * @return list<array<string, mixed>>
     */
    private function cancelledWhenEmptied(int $order, array $lines, array $removed, Table $orders): array
    {
        $s = $this->structure;

        if (array_diff($lines, array_map('strval', $removed)) !== [] || ! $s->hasValue('status_cancelled') || ! $this->isSupplierDraft($order, $orders)) {
            return [];
        }

        return $this->discard($order, $orders);
    }

    /**
     * «Als bestellt markieren»: he has ordered at the supplier; the order gets its number and today's date. D-1405: when the
     * merchant is a platform the order also names it as «Plattform», so the mail import finds the order by platform and number.
     *
     * @param string|null $platform what «Plattform» gets when the merchant is a platform — its name while the field is text, the
     *        firm's id once it is a reference (D-1487); `null` when the merchant is no platform
     * @return list<array<string, mixed>>
     */
    public function markOrdered(int $draft, string $number, Table $orders, ?string $platform = null): array
    {
        $s = $this->structure;

        if (! $orders->has($draft) || ! $this->isSupplierDraft($draft, $orders)) {
            throw StockError::notADraft($draft);
        }

        if ($orders->all($draft, $s->field('order_lines')) === []) {
            throw StockError::nothingToBook();
        }

        $values = [(string) $s->field('order_status') => (string) $s->value('status_ordered')];

        if ($s->hasField('order_number') && trim($number) !== '') {
            $values[(string) $s->field('order_number')] = trim($number);
        }

        if ($s->hasField('order_date')) {
            $values[(string) $s->field('order_date')] = $this->today;
        }

        $merchant = $this->merchantOf($draft, $orders);

        // D-1250: only an empty «Plattform» is filled.
        if ($platform !== null && $platform !== '' && $merchant !== '' && $s->hasField('order_platform') && trim((string) $orders->first($draft, $s->field('order_platform'))) === '') {
            $values[(string) $s->field('order_platform')] = $platform;
        }

        return [['op' => 'set_values', 'record' => (string) $draft, 'values' => $values]];
    }

    /**
     * Back from «bestellt» to the supplier's draft — only while nothing of it has arrived.
     *
     * @return list<array<string, mixed>>
     */
    public function backToDraft(int $order, Table $orders, string $receivedOn): array
    {
        $s = $this->structure;

        // Once on its way (D-1038) it is no draft again.
        if (! $orders->has($order) || ! $this->statusIs($order, $orders, 'status_ordered') || $this->merchantOf($order, $orders) === '') {
            throw StockError::notADraft($order);
        }

        if (trim($receivedOn) !== '') {
            throw StockError::alreadyBooked();
        }

        return [['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_status') => (string) $s->value('status_draft')]]];
    }

    /**
     * «Verwerfen»: a demand or draft is cancelled, nothing is deleted; «Wiederherstellen» makes it a draft again.
     *
     * @return list<array<string, mixed>>
     */
    public function discard(int $order, Table $orders, ?Table $purchases = null): array
    {
        $s = $this->structure;

        if (! $orders->has($order) || ! $this->isDraft($order, $orders)) {
            throw StockError::notADraft($order);
        }

        $cancel = ['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_status') => (string) $s->value('status_cancelled')]];

        return $purchases === null ? [$cancel] : [...$this->recalled($order, $orders, $purchases), $cancel];
    }

    /**
     * Stefan 10.12. «wenn der bedarf gelöscht wird muss auch die zuordnung verschwinden»: a demand discarded takes back what it
     * passed to suppliers' drafts — those positions return into it, so it holds them while cancelled and «Wiederherstellen»
     * brings all back. What is ordered already stays; its way back is «Zurück zu Entwurf».
     *
     * @return list<array<string, mixed>>
     */
    private function recalled(int $demand, Table $orders, Table $purchases): array
    {
        $s = $this->structure;

        if (! $this->isDemand($demand, $orders) || ! $s->hasField('purchase_demand')) {
            return [];
        }

        $byDraft = [];

        foreach ($orders->ids() as $draft) {
            if ($draft === $demand || ! $this->isSupplierDraft($draft, $orders)) {
                continue;
            }

            foreach ($orders->all($draft, $s->field('order_lines')) as $line) {
                if ((int) $purchases->first((int) $line, $s->field('purchase_demand')) === $demand) {
                    $byDraft[$draft][] = (int) $line;
                }
            }
        }

        $changes = [];
        $lines   = $orders->all($demand, $s->field('order_lines'));

        foreach ($byDraft as $draft => $picked) {
            foreach ($this->unsourceMany($draft, $picked, $orders, $purchases) as $change) {
                // Several drafts fill the same demand: its list grows across them instead of each overwriting the last.
                if (! $s->composes('order_lines') && $change['op'] === 'set_values' && $change['record'] === (string) $demand) {
                    $lines = array_values(array_unique([...$lines, ...array_map('strval', $picked)]));
                    continue;
                }

                $changes[] = $change;
            }
        }

        if (! $s->composes('order_lines') && $byDraft !== []) {
            $changes[] = ['op' => 'set_values', 'record' => (string) $demand, 'values' => [(string) $s->field('order_lines') => ['values' => $lines]]];
        }

        return $changes;
    }

    /** @return list<array<string, mixed>> */
    public function restore(int $order, Table $orders): array
    {
        $s = $this->structure;

        if (! $orders->has($order) || ! $this->isCancelled($order, $orders)) {
            throw StockError::notADraft($order);
        }

        return [['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_status') => (string) $s->value('status_draft')]]];
    }

    /**
     * The positions of a supplier's draft as one line each, «Art.-Nr. Menge», for the shop's quick order.
     *
     * @return list<string>
     */
    public function cartLines(int $draft, Table $orders, Table $purchases): array
    {
        return array_map(static fn (array $row): string => ($row['number'] !== '' ? $row['number'] : $row['label']) . ' ' . QuantityParts::text($row['quantity']), $this->cartRows($draft, $orders, $purchases));
    }

    /**
     * The positions of a supplier's draft for its cart file ({@see CartFile}): article number, quantity, label and the
     * material, whose own numbers fill in where the position has none (StockService::cartRows).
     *
     * @return list<array{number: string, quantity: float, label: string, thing: int}>
     */
    public function cartRows(int $draft, Table $orders, Table $purchases): array
    {
        $s   = $this->structure;
        $out = [];

        foreach ($orders->all($draft, $s->field('order_lines')) as $line) {
            $number = $s->hasField('purchase_number') ? trim((string) $purchases->first((int) $line, $s->field('purchase_number'))) : '';

            // Stefan 11.12. (E9): a surplus beside its Bezug's part is one line of the shop's cart, not two.
            if ($number !== '' && isset($out['#' . $number])) {
                $out['#' . $number]['quantity'] += (float) ($purchases->first((int) $line, $s->field('purchase_quantity')) ?? 1);
                continue;
            }

            $out[$number !== '' ? '#' . $number : count($out)] = [
                'number'   => $s->hasField('purchase_number') ? trim((string) $purchases->first((int) $line, $s->field('purchase_number'))) : '',
                'quantity' => (float) ($purchases->first((int) $line, $s->field('purchase_quantity')) ?? 1),
                'label'    => trim((string) $purchases->first((int) $line, $s->field('label'))),
                'thing'    => (int) ($purchases->first((int) $line, $s->field('purchase_model')) ?? 0),
            ];
        }

        return array_values($out);
    }

    /**
     * E46 (e2e 18.12.): the article number a supplier sold each material under before — from the material's earlier positions in
     * orders of that supplier, the newest first. One pass over the orders; a cart line without a source of supply takes it
     * before it falls back on the maker's number.
     *
     * ⚠️ *P6 (1.1): an order from the mail import names the shop as «Plattform» (the firm's reference, D-1487/D-1739) and its own
     * seller wording as «Händler» («reichelt elektronik»), the draft the firm's name («Reichelt») — compared by «Händler» alone,
     * Reichelt's «X7R-5 100N» was never found and the maker's number went into the cart. An order is the supplier's when its
     * «Händler» or its «Plattform» names him: by name, or by the firm's id `$firm` where «Plattform» is a reference.*
     *
     * @param list<int> $things
     * @param int $firm the supplier's firm in the register, 0 when unknown
     * @return array<int, string> thing → the supplier's number
     */
    public function earlierNumbers(string $merchant, array $things, int $except, Table $orders, Table $purchases, int $firm = 0): array
    {
        $s        = $this->structure;
        $merchant = mb_strtolower(trim($merchant));
        $wanted   = array_fill_keys($things, true);
        $out      = [];

        if (($merchant === '' && $firm <= 0) || $wanted === [] || ! $s->hasField('purchase_number') || ! $s->hasField('order_merchant')) {
            return [];
        }

        $ids = $orders->ids();
        rsort($ids);

        foreach ($ids as $order) {
            if ($order === $except || ! $this->soldBy($order, $merchant, $firm, $orders)) {
                continue;
            }

            foreach ($orders->all($order, $s->field('order_lines')) as $line) {
                $thing  = (int) ($purchases->first((int) $line, $s->field('purchase_model')) ?? 0);
                $number = trim((string) $purchases->first((int) $line, $s->field('purchase_number')));

                if ($number !== '' && isset($wanted[$thing]) && ! isset($out[$thing])) {
                    $out[$thing] = $number;
                }
            }
        }

        return $out;
    }

    /** Whether an order is the supplier's: its «Händler» or «Plattform» is his name, or its «Plattform» his firm's id. */
    private function soldBy(int $order, string $merchant, int $firm, Table $orders): bool
    {
        $s        = $this->structure;
        $platform = $s->hasField('order_platform') ? trim((string) $orders->first($order, $s->field('order_platform'))) : '';
        $names    = [mb_strtolower(trim((string) $orders->first($order, $s->field('order_merchant')))), mb_strtolower($platform)];

        return ($merchant !== '' && in_array($merchant, $names, true))
            || ($firm > 0 && preg_match('/^\d+$/', $platform) === 1 && (int) $platform === $firm);
    }

    /**
     * «Warenkorb einlesen»: the lines of a shop's cart file as positions of that supplier's draft — the open one, or a new one
     * named `$label`. A material already in the draft gets the quantity added; each position keeps the shop's article number.
     *
     * @param array<int, array{label: string, quantity: string, number: string}> $things thing → label, quantity in bought units, article number
     * @return list<array<string, mixed>>
     */
    public function cartImport(string $merchant, string $label, array $things, Table $orders, Table $purchases): array
    {
        $s        = $this->structure;
        $merchant = trim($merchant);

        if ($merchant === '') {
            throw StockError::noMerchant();
        }

        if ($things === []) {
            throw StockError::nothingToBook();
        }

        $this->start();
        $draft = $this->draftOf($merchant, $orders);

        if ($draft === null) {
            $record          = '@' . $this->ref('w');
            $lines           = [];
            $this->changes[] = ['op' => 'create_record', 'ref' => substr($record, 1), 'node' => $s->node('order')];
            $this->changes[] = ['op' => 'set_values', 'record' => $record, 'values' => $this->draftValues($merchant . ' · ' . trim($label), $merchant)];
        } else {
            $record = (string) $draft;
            $lines  = $orders->all($draft, $s->field('order_lines'));
        }

        $held = [];

        foreach ($lines as $line) {
            $held[(int) $purchases->first((int) $line, $s->field('purchase_model'))] = (int) $line;
        }

        $added = [];

        foreach ($things as $thing => $row) {
            $quantity = Quantity::positive($row['quantity']);

            if (isset($held[$thing])) {
                $was             = $purchases->first($held[$thing], $s->field('purchase_quantity'));
                $sum             = QuantityParts::text((float) ($was ?? 0) + (float) $quantity);
                $this->changes[] = ['op' => 'set_values', 'record' => (string) $held[$thing], 'values' => [(string) $s->field('purchase_quantity') => $was !== null
                    ? $this->quantities->rewritten($s->field('purchase_quantity'), $sum)
                    : $this->quantities->written($s->field('purchase_quantity'), $sum, $thing)]];
                continue;
            }

            $ref    = $this->ref('k');
            $values = [
                (string) $s->field('label')                 => trim($row['label']) !== '' ? trim($row['label']) : '#' . $thing,
                (string) $s->field('purchase_model')        => (string) $thing,
                (string) $s->field('purchase_quantity')     => $this->quantities->written($s->field('purchase_quantity'), $quantity, $thing),
                (string) $s->field('purchase_undetermined') => '0',
            ];

            if ($s->hasField('purchase_number') && trim($row['number']) !== '') {
                $values[(string) $s->field('purchase_number')] = trim($row['number']);
            }

            if ($s->composes('order_lines')) {
                $added[$ref] = $values;
                continue;
            }

            $added[]         = '@' . $ref;
            $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('purchase')];
            $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values];
        }

        if ($added !== []) {
            $this->changes[] = ['op' => 'set_values', 'record' => $record, 'values' => [(string) $s->field('order_lines') => $s->composes('order_lines') ? $added : ['values' => [...$lines, ...$added]]]];
        }

        return $this->changes;
    }

    /**
     * Stefan 07.12.: part of a position goes to the supplier — a new position there with the material, label, Bezug and demand
     * of the old one; the old one keeps the rest in the demand.
     *
     * @param list<string>          $draftLines the lines of the target while it is an aggregation
     * @param array<string, mixed>  $values     number, price and demand for the new position
     * @return list<array<string, mixed>>
     */
    private function sourcePart(int $demand, int $purchase, string $target, array $draftLines, array $values, float $held, float $taken, Table $purchases): array
    {
        $s     = $this->structure;
        $thing = (int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0);
        $field = $s->field('purchase_quantity');
        $part  = [
            (string) $s->field('label')                 => (string) ($purchases->first($purchase, $s->field('label')) ?? ''),
            (string) $s->field('purchase_model')        => (string) $thing,
            (string) $field                             => $this->quantities->written($field, QuantityParts::text($taken), $thing > 0 ? $thing : null),
            (string) $s->field('purchase_undetermined') => '0',
        ] + $this->referenceValue($this->referenceOf($purchase, $purchases)) + $values;

        $this->changes[] = ['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $field => $this->quantities->rewritten($field, QuantityParts::text($held - $taken))]];

        if ($s->composes('order_lines')) {
            $this->changes[] = ['op' => 'set_values', 'record' => $target, 'values' => [(string) $s->field('order_lines') => [$this->ref('t') => $part]]];

            return $this->changes;
        }

        $ref             = $this->ref('t');
        $this->changes[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $s->node('purchase')];
        $this->changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $part];
        $this->changes[] = ['op' => 'set_values', 'record' => $target, 'values' => [(string) $s->field('order_lines') => ['values' => [...$draftLines, '@' . $ref]]]];

        return $this->changes;
    }

    /**
     * Stefan 07.12. «dann weiß ich, wie weit jeder Auftrag ist»: per Bezug and material, how much is announced (in a demand),
     * in a supplier's draft and ordered (placed, shipped or delivered, not yet received). Reckoned from the positions, never stored.
     *
     * @param list<int>        $references the Bezüge asked for
     * @param array<int, true> $received   purchases some lot already names
     * @return array<int, array<int, array{announced: float, drafted: float, ordered: float}>> Bezug → thing → quantities
     */
    public function supplyOf(array $references, Table $orders, Table $purchases, array $received = []): array
    {
        $s = $this->structure;

        if (! $s->hasField('purchase_reference') || $references === []) {
            return [];
        }

        $wanted = array_fill_keys(array_map('intval', $references), true);
        $out    = [];

        foreach ($orders->ids() as $order) {
            $stage = $this->isDemand($order, $orders) ? 'announced' : ($this->isSupplierDraft($order, $orders) ? 'drafted'
                : ($this->isOrdered($order, $orders) || $this->statusIs($order, $orders, 'status_partial') ? 'ordered' : null));

            if ($stage === null) {
                continue;
            }

            foreach ($orders->all($order, $s->field('order_lines')) as $line) {
                $line      = (int) $line;
                $reference = $this->referenceOf($line, $purchases);
                $thing     = (int) ($purchases->first($line, $s->field('purchase_model')) ?? 0);

                if ($reference <= 0 || ! isset($wanted[$reference]) || $thing <= 0 || isset($received[$line])) {
                    continue;
                }

                $out[$reference][$thing] ??= ['announced' => 0.0, 'drafted' => 0.0, 'ordered' => 0.0];
                $out[$reference][$thing][$stage] += (float) ($purchases->first($line, $s->field('purchase_quantity')) ?? 0);
            }
        }

        return $out;
    }

    /**
     * Stefan 10.12. «solange noch nichts wirklich bestellt ist sollte das doch gehen»: the way back of «Bedarf anmelden» (D-1611)
     * — the positions of these materials for this Bezug that sit in a demand or a supplier's draft are removed, per order in one
     * go (an emptied draft is dropped as by «Position entfernen»). What is ordered stays; its way back is «Zurück zu Entwurf».
     *
     * @param list<int> $things
     * @return list<array<string, mixed>>
     */
    public function withdraw(int $reference, array $things, Table $orders, Table $purchases): array
    {
        $s = $this->structure;

        if ($reference <= 0 || $things === [] || ! $s->hasField('purchase_reference')) {
            throw StockError::nothingToBook();
        }

        $wanted  = array_fill_keys(array_map('intval', $things), true);
        $changes = [];

        foreach ($orders->ids() as $order) {
            if (! $this->isDemand($order, $orders) && ! $this->isSupplierDraft($order, $orders)) {
                continue;
            }

            $picked = array_values(array_filter(array_map('intval', $orders->all($order, $s->field('order_lines'))),
                fn (int $line): bool => $this->referenceOf($line, $purchases) === $reference && isset($wanted[(int) ($purchases->first($line, $s->field('purchase_model')) ?? 0)])));

            if ($picked !== []) {
                array_push($changes, ...$this->removeLines($order, $picked, $orders));
            }
        }

        return $changes === [] ? throw StockError::nothingToBook() : $changes;
    }

    /** The Bezug a position is wanted for; 0 for stock or while the field is missing. */
    public function referenceOf(int $purchase, Table $purchases): int
    {
        return $this->structure->hasField('purchase_reference') ? (int) ($purchases->first($purchase, $this->structure->field('purchase_reference')) ?? 0) : 0;
    }

    /** @return array<string, string> the Bezug as a value, when there is one and the field is there */
    private function referenceValue(int $reference): array
    {
        return $reference > 0 && $this->structure->hasField('purchase_reference') ? [(string) $this->structure->field('purchase_reference') => (string) $reference] : [];
    }

    private function heldKey(int $thing, int $reference): string
    {
        return $thing . ':' . $reference;
    }

    /** The open draft of a supplier, the oldest if several; null when there is none. */
    public function draftOf(string $merchant, Table $orders): ?int
    {
        $ids = $orders->ids();
        sort($ids);

        foreach ($ids as $order) {
            if ($this->isSupplierDraft($order, $orders) && mb_strtolower($this->merchantOf($order, $orders)) === mb_strtolower(trim($merchant))) {
                return $order;
            }
        }

        return null;
    }

    private function isDraft(int $order, Table $orders): bool
    {
        return $this->statusIs($order, $orders, 'status_draft');
    }

    private function statusIs(int $order, Table $orders, string $value): bool
    {
        $s = $this->structure;

        return $s->hasValue($value) && (int) $orders->first($order, $s->field('order_status')) === $s->value($value);
    }

    /**
     * A line of a draft, or of an order placed that is not received yet.
     *
     * @param array<int, true> $received
     * @return list<string> the lines of the order
     */
    private function requireOpenLine(int $order, int $purchase, Table $orders, array $received): array
    {
        $placed = $orders->has($order) && ($this->isOrdered($order, $orders) || $this->statusIs($order, $orders, 'status_partial'));

        if (! $placed) {
            return $this->requireDraftLine($order, $purchase, $orders);
        }

        $lines = $orders->all($order, $this->structure->field('order_lines'));

        if (! in_array((string) $purchase, $lines, true)) {
            throw StockError::notInOrder($purchase);
        }

        if (isset($received[$purchase])) {
            throw StockError::alreadyReceived($purchase);
        }

        return $lines;
    }

    /** @return list<string> the lines of the order */
    private function requireDraftLine(int $order, int $purchase, Table $orders): array
    {
        if (! $orders->has($order) || ! $this->isDraft($order, $orders)) {
            throw StockError::notADraft($order);
        }

        $lines = $orders->all($order, $this->structure->field('order_lines'));

        if (! in_array((string) $purchase, $lines, true)) {
            throw StockError::notInOrder($purchase);
        }

        return $lines;
    }

    /**
     * @param list<int> $things the materials of a new demand, for its first shops
     * @return array<string, mixed>
     */
    private function draftValues(string $label, string $merchant, array $things = []): array
    {
        $s      = $this->structure;
        $values = [
            (string) $s->field('label')        => $label,
            (string) $s->field('order_status') => (string) $s->value('status_draft'),
        ];

        if ($merchant !== '') {
            $values[(string) $s->field('order_merchant')] = $merchant;
        } elseif ($this->standardShops !== null && $s->hasField('order_asked') && ($shops = ($this->standardShops)($things)) !== []) {
            $values[(string) $s->field('order_asked')] = ['values' => array_map('strval', $shops)];
        }

        return $values;
    }

    /** @return array<string, array<string, string>> a new money part, or the one the purchase holds overwritten */
    private function moneyPart(string $amount, bool $held): array
    {
        $s    = $this->structure;
        $part = [(string) $s->field('money_amount') => $amount];

        if ($s->hasValue('currency_default')) {
            $part[(string) $s->field('money_unit')] = (string) $s->value('currency_default');
        }

        // A non-numeric key adds a new part, «0» fills the one the record holds (taxmod/apply, set_values).
        return [$held ? '0' : 'neu' => $part];
    }

    /**
     * D-1098: the purchase re-hung onto another order's «Positionen» — appended there, its id unchanged.
     *
     * @return array<string, mixed>
     */
    private function movePart(int $purchase, string $order): array
    {
        return ['op' => 'move_part', 'part' => (string) $purchase, 'to' => $order, 'field' => (string) $this->structure->field('order_lines')];
    }

    private function start(): void
    {
        $this->changes = [];
    }

    private function ref(string $prefix): string
    {
        return $prefix . ++$this->counter;
    }
}
