<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * A purchase that is closed without going into stock — private, built in at once, given away, sent back (D-1058).
 *
 * The purchase keeps its reason in «Nicht eingelagert»; no lot is made. For the order it counts as done, so an order
 * whose other purchases are booked stands as received. Taking it back empties the reason (D-1035: undo, not delete).
 *
 * ```mermaid
 * flowchart LR
 *   K["Kauf"] -->|"Nicht einlagern + Grund"| N["closed, no lot"]
 *   N -->|"Zurücknehmen"| K
 * ```
 */
final class NotStocked
{
    public function __construct(private readonly Structure $structure)
    {
    }

    /** @return array<int, true> purchases closed without stock */
    public static function purchases(Structure $s, Table $purchases): array
    {
        if (! $s->hasField('purchase_not_stocked')) {
            return [];
        }

        $out = [];

        foreach ($purchases->ids() as $id) {
            if (trim((string) $purchases->first($id, $s->field('purchase_not_stocked'))) !== '') {
                $out[$id] = true;
            }
        }

        return $out;
    }

    /**
     * @param array<int, true> $received purchases some lot already names
     * @return list<array<string, mixed>>
     */
    public function close(int $order, int $purchase, string $reason, Table $orders, Table $purchases, array $received): array
    {
        $s      = $this->structure;
        $closed = self::purchases($s, $purchases);
        $this->inOrder($order, $purchase, $orders);

        if (trim($reason) === '') {
            throw StockError::notStockedWithoutReason($purchase);
        }

        if (isset($received[$purchase]) || isset($closed[$purchase])) {
            throw StockError::alreadyReceived($purchase);
        }

        $closed[$purchase] = true;

        return [
            ['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $s->field('purchase_not_stocked') => trim($reason)]],
            ...$this->status($order, $orders, $received, $closed),
        ];
    }

    /**
     * @param array<int, true> $received purchases some lot already names
     * @return list<array<string, mixed>>
     */
    public function reopen(int $order, int $purchase, Table $orders, Table $purchases, array $received): array
    {
        $s      = $this->structure;
        $closed = self::purchases($s, $purchases);
        $this->inOrder($order, $purchase, $orders);

        if (! isset($closed[$purchase])) {
            throw StockError::notClosedWithoutStock($purchase);
        }

        unset($closed[$purchase]);

        return [
            ['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $s->field('purchase_not_stocked') => '']],
            ...$this->status($order, $orders, $received, $closed, true),
        ];
    }

    /**
     * His word 2026-12-03 «pro Position privat nicht einlagern für den ganzen Kauf»: every purchase of the order still open
     * — neither booked nor closed — closed with one reason, the order's status set once. Nothing open is refused.
     *
     * @param array<int, true> $received purchases some lot already names
     * @return list<array<string, mixed>>
     */
    public function closeAll(int $order, string $reason, Table $orders, Table $purchases, array $received): array
    {
        $s      = $this->structure;
        $closed = self::purchases($s, $purchases);
        $open   = array_values(array_diff(array_map('intval', $orders->all($order, $s->field('order_lines'))), array_keys($received + $closed)));

        if (trim($reason) === '') {
            throw StockError::notStockedWithoutReason($order);
        }

        if ($open === []) {
            throw StockError::nothingToBook();
        }

        $changes = [];

        foreach ($open as $purchase) {
            $closed[$purchase] = true;
            $changes[] = ['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $s->field('purchase_not_stocked') => trim($reason)]];
        }

        return [...$changes, ...$this->status($order, $orders, $received, $closed)];
    }

    /**
     * The way back of {@see closeAll()} (D-1611): every purchase of the order closed without stock is open again, the order's
     * status set once.
     *
     * @param array<int, true> $received purchases some lot already names
     * @return list<array<string, mixed>>
     */
    public function reopenAll(int $order, Table $orders, Table $purchases, array $received): array
    {
        $s      = $this->structure;
        $closed = self::purchases($s, $purchases);
        $mine   = array_values(array_intersect(array_map('intval', $orders->all($order, $s->field('order_lines'))), array_keys($closed)));

        if ($mine === []) {
            throw StockError::nothingToBook();
        }

        $changes = [];

        foreach ($mine as $purchase) {
            unset($closed[$purchase]);
            $changes[] = ['op' => 'set_values', 'record' => (string) $purchase, 'values' => [(string) $s->field('purchase_not_stocked') => '']];
        }

        return [...$changes, ...$this->status($order, $orders, $received, $closed, true)];
    }

    private function inOrder(int $order, int $purchase, Table $orders): void
    {
        if (! in_array((string) $purchase, $orders->all($order, $this->structure->field('order_lines')), true)) {
            throw StockError::notInOrder($purchase);
        }
    }

    /**
     * Received when every purchase is booked or closed; partly received only when something was booked — a purchase closed
     * before the parcel came does not make the order arrived (his word 2026-11-01: private positions are marked «schon in
     * der bestellungs ansicht»). Otherwise the status stays, and taking back a close returns it to «bestellt».
     *
     * @param array<int, true> $booked
     * @param array<int, true> $closed
     * @return list<array<string, mixed>>
     */
    private function status(int $order, Table $orders, array $booked, array $closed, bool $reopening = false): array
    {
        $s      = $this->structure;
        $lines  = array_map('intval', $orders->all($order, $s->field('order_lines')));
        $left   = array_diff($lines, array_keys($booked + $closed));
        $anyIn  = array_intersect($lines, array_keys($booked)) !== [];
        $status = match (true) {
            $lines !== [] && $left === [] => (string) $s->value('status_received'),
            $anyIn                        => (string) $s->value('status_partial'),
            $reopening                    => $s->hasValue('status_ordered') ? (string) $s->value('status_ordered') : '',
            default                       => null,
        };

        return $status === null ? [] : [['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $s->field('order_status') => $status]]];
    }

    /**
     * An order whose every purchase is booked or closed without stock, one at least booked: nothing left to receive.
     *
     * @param array<int, true> $booked
     * @param array<int, mixed> $closed
     */
    public static function allIn(Structure $s, Table $orders, int $order, array $booked, array $closed): bool
    {
        $lines = array_map('intval', $orders->all($order, $s->field('order_lines')));

        // Asked per line, not against the key lists: those were built anew for every order of the model, and the cockpit asks for each one.
        $in = 0;

        foreach ($lines as $line) {
            if (isset($booked[$line])) {
                ++$in;
            } elseif (! isset($closed[$line])) {
                return false;
            }
        }

        return $in > 0;
    }

    /** An order whose every purchase was closed without stock and none booked: private, straight to the archive. */
    public static function wholeOrder(Structure $s, Table $orders, int $order, array $booked, array $closed): bool
    {
        $lines = array_map('intval', $orders->all($order, $s->field('order_lines')));

        foreach ($lines as $line) {
            if (isset($booked[$line]) || ! isset($closed[$line])) {
                return false;
            }
        }

        return $lines !== [];
    }
}
