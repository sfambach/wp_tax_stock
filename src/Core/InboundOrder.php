<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * One order as the goods receipt cockpit reads it, and the stage that follows from it (D-1001).
 *
 * Nothing here is stored by the module: status, «Eingegangen am» and the tracking numbers are the order's own fields,
 * the carrier stages are the last answers of the carrier modules (DHL, GLS; D-1132). The first rule that holds wins.
 *
 * ```mermaid
 * flowchart LR
 *   S["status draft/cancelled"] -->|none| X["no tab"]
 *   R["status received · every purchase booked or closed"] --> B["Booked"]
 *   R -->|"booked long ago (else received, else ordered)"| AA["Archived"]
 *   H["ordered before the start day"] --> AA
   H -->|"a purchase fetched back: own «Angekommen am», still open"| AR
 *   A["partial · received on · carrier delivered"] --> AR["Arrived"]
 *   T["tracking number"] --> SH["Shipped"]
 *   E["else"] --> O["Ordered"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/cockpit-wareneingang.md WC2
 */
final class InboundOrder
{
    /** Days after «Bestellt am» an order without a tracking number counts as overdue (INFERRED, WC4). */
    public const ORDERED_DAYS = 14;

    /** Days after «Bestellt am» a shipped order that has not arrived counts as overdue (INFERRED, WC4). */
    public const SHIPPED_DAYS = 21;

    /** A carrier module's stage for a delivered parcel; DHL and GLS answer alike (D-1132). */
    public const DELIVERED = 'delivered';

    /**
     * @param list<string>          $tracking the order's tracking numbers
     * @param array<string, string> $carrierStages tracking number → the carrier module's last stage, where one answered
     * @param array<int, PurchaseStatus> $purchases D-1411: purchase → its status, from {@see PurchaseStatus::of()}
     * @param array<int, true>      $ownArrival purchases with their own «Angekommen am» (D-1411)
     * @param string|null           $bookedOn the day of its latest goods receipt Vorgang, null without one
     */
    public function __construct(
        public readonly int $id,
        public readonly ?int $status,
        public readonly ?string $orderedOn,
        public readonly ?string $receivedOn,
        public readonly array $tracking,
        public readonly array $carrierStages = [],
        public readonly bool $closedWithoutStock = false,
        public readonly bool $allIn = false,
        public readonly array $purchases = [],
        public readonly array $ownArrival = [],
        public readonly ?string $bookedOn = null,
    ) {
    }

    public function stage(Structure $s, ?InboundArchive $archive = null): InboundStage
    {
        $is = static fn (string $value, ?int $status): bool => $s->hasValue($value) && $status === $s->value($value);

        return match (true) {
            $is('status_draft', $this->status), $is('status_cancelled', $this->status) => InboundStage::None,
            // D-1060: every purchase private or otherwise closed without stock — nothing to receive, straight to the archive.
            $this->closedWithoutStock                                                  => InboundStage::Archived,
            // Stefan 16.11. (Amazon 306-8618798-9457148): every purchase booked or closed is «Eingebucht», whatever the status says.
            // Stefan 13.12. (Bestellung 47797, AliExpress 2025, «eingegangen»): a purchase fetched back (D-1638) is open again —
            // the order's status «eingegangen» no longer holds it under «Eingebucht»/Archiv.
            $is('status_received', $this->status) && ! $this->fetchedBack(), $this->allIn => $archive?->isDone($this->doneOn()) ? InboundStage::Archived : InboundStage::Booked,
            // D-1638, his word 2026-12-02 «zurück in den wareneingang holen»: history, unless a purchase was fetched back.
            (bool) $archive?->isHistory($this->orderedOn) && ! $this->fetchedBack()    => InboundStage::Archived,
            // D-1411: the furthest stage an open purchase stands in; the order rules below only where none is known.
            $this->openStages($archive) !== []                                          => $this->openStages($archive)[count($this->openStages($archive)) - 1],
            // D-1038: «zugestellt» and «versendet» as the stock process set them on the inbox's event.
            $is('status_partial', $this->status), $is('status_delivered', $this->status), $this->hasArrived() => InboundStage::Arrived,
            $this->tracking !== [], $is('status_shipped', $this->status)               => InboundStage::Shipped,
            default                                                                     => InboundStage::Ordered,
        };
    }

    /**
     * D-1411, his word 2026-11-16 «Ich glaube hier fehlt ein status auf positionsebene»: every tab one of its purchases stands
     * in — an order partly arrived is under «Versendet» and «Angekommen», a done purchase puts it under «Eingebucht» too.
     *
     * @return list<InboundStage> in tab order
     */
    public function stages(Structure $s, ?InboundArchive $archive = null): array
    {
        $stage = $this->stage($s, $archive);

        if ($this->openStages($archive) === [] || ! in_array($stage, [InboundStage::Ordered, InboundStage::Shipped, InboundStage::Arrived], true)) {
            return [$stage];
        }

        $all = array_map(static fn (PurchaseStatus $p): InboundStage => $p->stage(), $this->counted($archive));

        return array_values(array_filter(InboundStage::tabs(), static fn (InboundStage $t): bool => in_array($t, $all, true)));
    }

    /**
     * The purchases of this order that a tab shows; without statuses every one.
     *
     * @param list<int> $all the order's purchases
     * @return list<int>
     */
    public function purchasesIn(InboundStage $tab, array $all): array
    {
        if ($this->purchases === [] || ! in_array($tab, InboundStage::tabs(), true)) {
            return $all;
        }

        return array_values(array_filter($all, fn (int $p): bool => ($this->purchases[$p] ?? null)?->stage() === $tab));
    }

    /** D-1639, his word 2026-12-02 «das einbuchungsdatum sollte zählen»: the archive days run from the booking, else as before. */
    private function doneOn(): ?string
    {
        foreach ([$this->bookedOn, $this->receivedOn, $this->orderedOn] as $day) {
            if (($day ?? '') !== '') {
                return $day;
            }
        }

        return null;
    }

    /** A purchase given its own «Angekommen am» and still open: someone brought it back into the receipt on purpose. */
    public function fetchedBack(): bool
    {
        foreach (array_keys($this->ownArrival) as $purchase) {
            if (($this->purchases[$purchase] ?? null)?->isOpen() === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The purchases that place the order in the tabs: of a history order fetched back only those fetched back (D-1638) —
     * the rest of it stays history and does not turn up under «Bestellt» or «Versendet».
     *
     * @return array<int, PurchaseStatus>
     */
    private function counted(?InboundArchive $archive): array
    {
        if ($archive === null || ! $archive->isHistory($this->orderedOn)) {
            return $this->purchases;
        }

        return array_intersect_key($this->purchases, $this->ownArrival);
    }

    /** @return list<InboundStage> the stages of the open purchases, in tab order */
    private function openStages(?InboundArchive $archive = null): array
    {
        $open = array_map(static fn (PurchaseStatus $p): InboundStage => $p->stage(), array_filter($this->counted($archive), static fn (PurchaseStatus $p): bool => $p->isOpen()));

        return array_values(array_filter(InboundStage::tabs(), static fn (InboundStage $t): bool => in_array($t, $open, true)));
    }

    /** Whether he said it is here, a delivery message said so, or a carrier delivered a parcel of it. */
    public function hasArrived(): bool
    {
        return ($this->receivedOn ?? '') !== '' || in_array(self::DELIVERED, $this->carrierStages, true);
    }

    /** Overdue: ordered too long ago without a tracking number, or shipped too long ago and not arrived. */
    public function overdue(Structure $s, string $today, ?InboundArchive $archive = null): bool
    {
        if ($this->orderedOn === null || preg_match('/^\d{4}-\d{2}-\d{2}/', $this->orderedOn) !== 1) {
            return false;
        }

        $days = (int) ((strtotime(substr($today, 0, 10)) - strtotime(substr($this->orderedOn, 0, 10))) / 86400);

        return match ($this->stage($s, $archive)) {
            InboundStage::Ordered => $days > self::ORDERED_DAYS,
            InboundStage::Shipped => $days > self::SHIPPED_DAYS,
            default               => false,
        };
    }
}
