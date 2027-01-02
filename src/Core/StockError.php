<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Why a booking cannot be made; the boundary turns it into a WP_Error (CD-10).
 *
 * The message is a code plus a detail, not user text: the boundary words it through the text domain (AR-2).
 */
final class StockError extends \RuntimeException
{
    private function __construct(public readonly string $reason, public readonly string $detail)
    {
        parent::__construct($reason . ': ' . $detail);
    }

    public static function notConfigured(string $key): self
    {
        return new self('not_configured', $key);
    }

    public static function purchaseUndetermined(int $purchaseId): self
    {
        return new self('purchase_undetermined', (string) $purchaseId);
    }

    /** D-995: a purchase goes in as a thing — its «Modell», one chosen, or one created. */
    public static function purchaseWithoutThing(int $purchaseId): self
    {
        return new self('purchase_without_thing', (string) $purchaseId);
    }

    /** D-1030: a new place needs a name. */
    public static function placeWithoutName(): self
    {
        return new self('place_without_name', '');
    }

    /** D-1184: a new contact needs a name. */
    public static function contactWithoutName(): self
    {
        return new self('contact_without_name', '');
    }

    /** D-1474: a value of a choice list needs a name. */
    public static function choiceWithoutName(): self
    {
        return new self('choice_without_name', '');
    }

    /** D-1771: a quantity, unit or prefix needs a name. */
    public static function unitWithoutName(): self
    {
        return new self('unit_without_name', '');
    }

    /** D-1771: a factor or offset that is not a number, or a factor of 0. */
    public static function unitBadNumber(string $typed): self
    {
        return new self('unit_bad_number', $typed);
    }

    /** D-1474: the node is not below the model's Konstanten, or a merge would leave its list. */
    public static function notAChoice(int $nodeId): self
    {
        return new self('not_a_choice', (string) $nodeId);
    }

    /** D-1184: the node is not in the contact branch. */
    public static function notAContactGroup(int $nodeId): self
    {
        return new self('not_a_contact_group', (string) $nodeId);
    }

    /** D-1184: only the contact just created by this user can be taken back. */
    public static function contactNotUndoable(int $recordId): self
    {
        return new self('contact_not_undoable', (string) $recordId);
    }

    /** D-1030: a place cannot sit inside itself or inside something it holds. */
    public static function placeIntoItself(int $place): self
    {
        return new self('place_into_itself', (string) $place);
    }

    /** D-1123: a type of place whose parts lead back to itself. */
    public static function placeTypeLoop(int $type): self
    {
        return new self('place_type_loop', (string) $type);
    }

    /** D-1058: closing a purchase without stock needs its reason. */
    public static function notStockedWithoutReason(int $purchaseId): self
    {
        return new self('not_stocked_without_reason', (string) $purchaseId);
    }

    public static function notClosedWithoutStock(int $purchaseId): self
    {
        return new self('not_closed_without_stock', (string) $purchaseId);
    }

    public static function alreadyReceived(int $purchaseId): self
    {
        return new self('already_received', (string) $purchaseId);
    }

    public static function notAThing(int $recordId): self
    {
        return new self('not_a_thing', (string) $recordId);
    }

    /** Stefan 02.01.2027: a board revision is a plan; stock goes to its bare board or finished material. */
    public static function revisionAsMaterial(int $revision): self
    {
        return new self('revision_as_material', (string) $revision);
    }

    /** A new thing goes into a group of the tree under `Model`. */
    public static function notAGroup(int $nodeId): self
    {
        return new self('not_a_group', (string) $nodeId);
    }

    /** D-972: the chosen place is not a record of «Lagerorte». */
    /** D-1267: a place that is still used is not deleted; the detail names why. */
    public static function placeInUse(string $reasons): self
    {
        return new self('place_in_use', $reasons);
    }

    /** F42: a material or a place type that something still needs cannot be deleted; the reason says what. */
    public static function recordInUse(string $reasons): self
    {
        return new self('record_in_use', $reasons);
    }

    /** F42 step 2: a material that cannot be laid still, with the reason. */
    public static function cannotRetire(string $reason): self
    {
        return new self('cannot_retire', $reason);
    }

    /** D-1328: a strip of `$from` poles cannot give pieces of `$poles`. */
    public static function cutNotPossible(int $poles, int $from): self
    {
        return new self('cut_not_possible', $poles . '|' . $from);
    }

    /** D-1328: the lot to cut from is no lot in stock. */
    /** D-1303: a stage set on a lot that is not there. */
    public static function unknownLot(int $lot): self
    {
        return new self('unknown_lot', (string) $lot);
    }

    /** Stefan 20.12.2026: the lot is no recording («Nacherfassung») of a sale that still stands. */
    public static function notRecorded(int $lot): self
    {
        return new self('not_recorded', (string) $lot);
    }

    /** Stefan 20.12.2026: the stock to give a recorded sale is another material, a recording itself, or holds too little. */
    public static function notForRecorded(int $lot): self
    {
        return new self('not_for_recorded', (string) $lot);
    }

    /** D-1609: the lot came in without a frozen calculation of a completion. */
    public static function noCalculation(int $lot): self
    {
        return new self('no_calculation', (string) $lot);
    }

    /** D-1609: the consumption the completion of this lot was booked with is not found. */
    public static function noBuildFound(int $lot): self
    {
        return new self('no_build_found', (string) $lot);
    }

    /** D-1609: more than one consumption could be the build of this lot's completion; nothing is written. */
    public static function buildAmbiguous(int $lot): self
    {
        return new self('build_ambiguous', (string) $lot);
    }

    /** D-1303: a stage that is not one of the configured stages. */
    public static function notAStage(int $stage): self
    {
        return new self('not_a_stage', (string) $stage);
    }

    public static function cutNoLot(int $lot): self
    {
        return new self('cut_no_lot', (string) $lot);
    }

    /** D-1328: the lot to cut from holds fewer strips (or pins) than the cut takes. */
    public static function cutTooShort(int $lot, int $needed): self
    {
        return new self('cut_too_short', $lot . '|' . $needed);
    }

    public static function notALocation(int $recordId): self
    {
        return new self('not_a_location', (string) $recordId);
    }

    /** D-1018: a source names a firm under «Organisation». */
    public static function notAFirm(int $recordId): self
    {
        return new self('not_a_firm', (string) $recordId);
    }

    /** D-1019: a pack holds a positive number of the base unit. */
    public static function notAPackContent(string $given): self
    {
        return new self('not_a_pack_content', $given);
    }

    /** D-1019: a base unit and its prefix come from «Base units» and «Prefixes». */
    public static function notAUnit(int $nodeId): self
    {
        return new self('not_a_unit', (string) $nodeId);
    }

    /** Concept R3: only a purchase «not yet determined» is split, and it needs at least one part. */
    public static function notALot(int $purchaseId): self
    {
        return new self('not_a_lot', (string) $purchaseId);
    }

    /** D-1681: a set is received with at least one row of content. */
    public static function setWithoutContent(): self
    {
        return new self('set_without_content', '');
    }

    /** D-1681: a set is changed only while nothing of it has left its lots; the lot named is one already used. */
    public static function setAlreadyUsed(int $lot): self
    {
        return new self('set_already_used', (string) $lot);
    }

    public static function thingWithoutName(): self
    {
        return new self('thing_without_name', '');
    }

    public static function thingWithoutGroup(): self
    {
        return new self('thing_without_group', '');
    }

    public static function notInOrder(int $purchaseId): self
    {
        return new self('not_in_order', (string) $purchaseId);
    }

    public static function notAQuantity(string $given): self
    {
        return new self('not_a_quantity', $given);
    }

    /** D-1342: the lot waits for its test; it is not moved, used, sold or reserved before. */
    /** Stage 1.2: a lot blocked with a reason — at the lot or at the place it lies at. */
    public static function lotBlockedFor(int $lot, string $reason): self
    {
        return new self('lot_blocked_for', $lot . ': ' . $reason);
    }

    public static function lotBlocked(int $lot): self
    {
        return new self('lot_blocked', (string) $lot);
    }

    /** D-1315: the kind of an occupied place changes only with a way chosen for what lies inside. */
    public static function noWayChosen(): self
    {
        return new self('no_way_chosen', '');
    }

    /** D-1479: a material with variants is not received; one of its variants is. */
    public static function chooseVariant(int $thing, string $variants): self
    {
        return new self('choose_variant', '#' . $thing . ': ' . $variants);
    }

    /** D-1478: «Als Varianten zusammenfassen» needs at least two materials ticked. */
    public static function variantsNeedTwo(): self
    {
        return new self('variants_need_two', '');
    }

    /** D-1765: the ticked materials stand in two variant groups — one group at a time. */
    public static function variantsTwoGroups(): self
    {
        return new self('variants_two_groups', '');
    }

    /**
     * D-1765: «Aus Variantengruppe lösen» only for variants.
     *
     * @param list<int> $things
     */
    public static function notAVariant(array $things): self
    {
        return new self('not_a_variant', implode(', ', array_map(static fn (int $id): string => '#' . $id, $things)));
    }

    /** D-1794: a variant group needs a name — it becomes a node of the tree. */
    public static function groupWithoutName(): self
    {
        return new self('group_without_name', '');
    }

    /** D-1794: «Gruppe auflösen» only for materials standing in a group with live presets. */
    public static function notInALiveGroup(array $things): self
    {
        return new self('not_in_a_live_group', implode(', ', array_map(static fn (int $id): string => '#' . $id, $things)));
    }

    /** Stefan 30.11.: «An Standard-Lagerort» — these lots' materials have none (outside the goods receipt); a target is chosen. */
    public static function noStandardPlace(array $lots): self
    {
        return new self('no_standard_place', implode(', ', array_map(static fn (int $lot): string => '#' . $lot, $lots)));
    }

    /** D-1649: the € action only gives a value to a lot that has none. */
    /** 2.0 item B6: a serial number names one piece — the lot must hold exactly one. */
    public static function serialNeedsOnePiece(int $lot): self
    {
        return new self('serial_needs_one_piece', (string) $lot);
    }

    /** 2.0 item B6 (Q4): a serial number is never given twice. */
    public static function serialTaken(string $serial): self
    {
        return new self('serial_taken', $serial);
    }

    public static function lotHasValue(int $lot): self
    {
        return new self('lot_has_value', (string) $lot);
    }

    /**
     * D-1375 changed 2026-12-03: purchases whose unit price strays from the last purchase and were not confirmed.
     *
     * @param list<int> $purchases
     */
    public static function priceUnconfirmed(array $purchases): self
    {
        return new self('price_unconfirmed', implode(', ', array_map(static fn (int $id): string => '#' . $id, $purchases)));
    }

    public static function nothingToBook(): self
    {
        return new self('nothing_to_book', '');
    }

    /** Stage 1.6: no order item with this id. */
    public static function noPurchase(int $purchase): self
    {
        return new self('no_purchase', (string) $purchase);
    }

    public static function noLot(int $thingId): self
    {
        return new self('no_lot', (string) $thingId);
    }

    /** D-1001: «Zurück» from «Angekommen» while a purchase of the order is already in stock. */
    public static function alreadyBooked(): self
    {
        return new self('already_booked', '');
    }

    /** D-1036: a counted lot booked since the count keeps its count until that booking is cancelled. */
    public static function lotBookedSinceCount(int $lot): self
    {
        return new self('lot_booked_since_count', (string) $lot);
    }

    public static function nothingToUnbook(): self
    {
        return new self('nothing_to_unbook', '');
    }

    /** D-1009: a lot that was consumed or counted since the receipt keeps the receipt where it is. */
    /**
     * Idealbild P0 «Storno nur ohne Folgebuchung»: the lot carries later bookings; they are named in the order to cancel them.
     *
     * @param list<int> $deals the Folgebuchungen, latest first
     */
    public static function followUpBookings(int $lot, array $deals): self
    {
        return new self('follow_up_bookings', $lot . ':' . implode(',', $deals));
    }

    /**
     * D-1701: an undo would remove a booking — it goes back by Storno instead.
     *
     * @param list<int> $deals the Vorgänge the undo would remove
     */
    public static function bookingIsNotUndone(array $deals): self
    {
        return new self('booking_is_not_undone', implode(',', $deals));
    }

    /** @return array{lot: int, deals: list<int>} the detail of {@see self::followUpBookings()} */
    public function followUps(): array
    {
        [$lot, $deals] = array_pad(explode(':', $this->detail, 2), 2, '');

        return ['lot' => (int) $lot, 'deals' => array_values(array_filter(array_map('intval', explode(',', $deals))))];
    }

    public static function lotAlreadyUsed(int $lot): self
    {
        return new self('lot_already_used', (string) $lot);
    }

    public static function noTrackingNumber(): self
    {
        return new self('no_tracking_number', '');
    }

    /** D-1001: the cockpit reads the order fields from the modeller's import targets. */
    public static function noImportTargets(string $role): self
    {
        return new self('no_import_targets', $role);
    }

    /** D-1002: «Teilweise OK» and «Wartung nötig» say what is wrong. */
    public static function testWithoutReason(string $result): self
    {
        return new self('test_without_reason', $result);
    }

    /** D-1027: a demand is an order «Entwurf» without a supplier. */
    public static function notADemand(int $orderId): self
    {
        return new self('not_a_demand', (string) $orderId);
    }

    /** Stefan 08.12.: drafts are merged or split only within one supplier; another supplier is a change of source. */
    public static function otherMerchant(int $orderId): self
    {
        return new self('other_merchant', (string) $orderId);
    }

    public static function demandWithoutName(): self
    {
        return new self('demand_without_name', '');
    }

    public static function noMerchant(): self
    {
        return new self('no_merchant', '');
    }

    /** Koordinator 30.12. (a 22 Ω number stood at 33 Ω): the shop names another value than the material's — not assigned. */
    public static function otherValue(string $value): self
    {
        return new self('other_value', $value);
    }

    /** Stefan 28.12.: of the ticked hits only one per supplier. */
    public static function onePerSupplier(string $merchant): self
    {
        return new self('one_per_supplier', $merchant);
    }

    /** D-1027: the step needs an order in another status — a draft, an ordered one or a cancelled one. */
    public static function notADraft(int $orderId): self
    {
        return new self('not_a_draft', (string) $orderId);
    }

    /** D-1073: moving the material to that group would drop the values of these fields; asked before it happens. */
    public static function wouldDrop(string $fields): self
    {
        return new self('would_drop', $fields);
    }

    /** D-1039: an Umbuchung needs another place than the one the goods lie at. */
    /** e2e 12.12.: «Umbuchen» on «Eingebucht» of a purchase whose lots lie nowhere any more (used, counted out). */
    public static function purchaseLiesNowhere(int $purchase): self
    {
        return new self('purchase_lies_nowhere', (string) $purchase);
    }

    /** E38: a piece or rest of an «Ablängen» no longer lies where the cut put it — its Storno would take out what is gone. */
    public static function cutPieceMoved(int $lot): self
    {
        return new self('cut_piece_moved', (string) $lot);
    }

    public static function samePlace(int $lot): self
    {
        return new self('same_place', (string) $lot);
    }

    /** D-1637: «Falsches Material» needs another material than the lot's own. */
    public static function sameMaterial(int $lot): self
    {
        return new self('same_material', (string) $lot);
    }

    /** D-1637: a lot a build order brought in has the order's material; it is changed there, not here. */
    public static function materialOfBuild(int $lot): self
    {
        return new self('material_of_build', (string) $lot);
    }

    /** D-1637: a lot an open reservation names keeps its material until the reservation is cancelled. */
    public static function materialReserved(int $lot): self
    {
        return new self('material_reserved', (string) $lot);
    }

    /** D-1039: an Umbuchung moves at most what lies at its place; the detail is «lot@place». */
    public static function notEnoughAt(int $lot, int $place): self
    {
        return new self('not_enough_at', $lot . '@' . $place);
    }

    /** D-1036: a Vorgang is cancelled once; a Storno is not cancelled again. */
    public static function alreadyCancelled(int $transaction): self
    {
        return new self('already_cancelled', (string) $transaction);
    }

    /** D-1036: only Vorgänge whose Storno the module can build are offered one. */
    public static function notCancellable(int $transaction): self
    {
        return new self('not_cancellable', (string) $transaction);
    }

    /** D-1082: goods reserved already may not go into a reserved area. */
    /** Stefan 22.12.: a bulk Umbuchung on «Eingebucht» never moves a lot out of a project box or a reservation unasked. */
    public static function lotInReservedArea(int $lot): self
    {
        return new self('lot_in_reserved_area', (string) $lot);
    }

    public static function alreadyReserved(int $lot): self
    {
        return new self('already_reserved', (string) $lot);
    }

    /** D-1095: a place is ranked only among its own siblings — dragged onto another level it is moved, not ranked. */
    public static function notSameLevel(int $place): self
    {
        return new self('not_same_level', (string) $place);
    }

    /** D-1082: nothing is consumed inside a reserved area before it is moved out. */
    public static function reservedForProduction(int $place): self
    {
        return new self('reserved_for_production', (string) $place);
    }

    /** D-1721: a sales box gives only to a sale; the detail is the place. */
    public static function reservedForSale(int $place): self
    {
        return new self('reserved_for_sale', (string) $place);
    }

    /** D-1083: the record is no reservation. */
    public static function notAReservation(int $transaction): self
    {
        return new self('not_a_reservation', (string) $transaction);
    }

    /** D-1088: reserved goods are consumed only for their own Bezug. */
    public static function reservedForOther(int $lot): self
    {
        return new self('reserved_for_other', (string) $lot);
    }

    /** D-1083: a lot gives a reservation only what lies free of it. */
    /** D-1168: a resend's loss larger than the rest of its lot. */
    public static function lossTooLarge(int $lot): self
    {
        return new self('loss_too_large', (string) $lot);
    }

    public static function notEnoughFree(int $lot): self
    {
        return new self('not_enough_free', (string) $lot);
    }

    /** D-1582: only an order of a project is given what lies in that project's box. */
    public static function notAnOrderOfProject(int $subject): self
    {
        return new self('not_an_order_of_project', (string) $subject);
    }

    /** D-1083: a reservation needs its subject — a project or a sale (D-1088: build runs and repairs are no Bezug). */
    /** D-1260: a sale takes no more from a lot than it holds; the detail is the lot. */
    public static function saleTooLarge(int $lot): self
    {
        return new self('sale_too_large', (string) $lot);
    }

    /** Earth r85: a consumption takes at most what lies at its place; the detail is «lot|rest», the rest as stored. */
    public static function consumptionTooLarge(int $lot, string $rest): self
    {
        return new self('consumption_too_large', $lot . '|' . $rest);
    }

    /** D-1260: an old sale is backfilled at a place: given, the material's, its group's or the one for purchases without material. */
    public static function noBackfillPlace(int $thing): self
    {
        return new self('no_backfill_place', (string) $thing);
    }

    public static function noSubject(): self
    {
        return new self('no_subject', '');
    }

    /** D-1297: a consumption names one of the kinds below «Verbrauch», a leaf. */
    public static function noConsumptionKind(): self
    {
        return new self('no_consumption_kind', '');
    }

    /** D-1146: a build takes only what lies in its box; the detail is the thing. */
    public static function notEnoughForBuild(int $thing): self
    {
        return new self('not_enough_for_build', (string) $thing);
    }

    /** D-1146: a pick takes only what lies free at the place it names; the detail is «thing@place». */
    public static function notEnoughToPick(int $thing, int $place): self
    {
        return new self('not_enough_to_pick', $thing . '@' . $place);
    }

    /** Plan 2.0 B12: a set is packed only from what lies free at its place; the detail is «thing@place». */
    public static function notEnoughToPack(int $thing, int $place, string $name = '', string $placeName = ''): self
    {
        return new self('not_enough_to_pack', $name !== '' ? $name . ' (' . ($placeName !== '' ? $placeName : '#' . $place) . ')' : $thing . '@' . $place);
    }

    /** D-1146: a build gives back at most what it took; the detail is the thing. */
    public static function notTakenForBuild(int $thing): self
    {
        return new self('not_taken_for_build', (string) $thing);
    }

    /** D-1143: a finished thing cancelled beyond what this order brought into stock and is still there. */
    public static function notProducedForOrder(int $thing): self
    {
        return new self('not_produced_for_order', (string) $thing);
    }

    /** D-1169: the place says «Verhindern», and what should go in does not fit; the detail is the place. */
    public static function doesNotFit(int $place): self
    {
        return new self('does_not_fit', (string) $place);
    }

    /** A date as the form sends it: Y-m-d. */
    public static function notADate(string $given): self
    {
        return new self('not_a_date', $given);
    }

    public static function modelRefused(string $message): self
    {
        return new self('model_refused', $message);
    }

    /**
     * The modeller's refusal, read for what the module can word: D-1099, his word «f3 verweigern» — a head whose positions
     * another record still points at is not deleted, and the modeller names who. Detail: «head|part:record:field;…».
     * Anything else stays {@see modelRefused()} with the modeller's own words.
     */
    public static function fromModel(string $message): self
    {
        if (preg_match('/Record (\d+) cannot be deleted: its parts are still referenced — (.+?)\. Remove those references first/u', $message, $m) !== 1) {
            return self::modelRefused($message);
        }

        preg_match_all('/part #(\d+) ← record #(\d+) \(«(.*?)»\)/u', $m[2], $who, PREG_SET_ORDER);

        return new self('parts_referenced', $m[1] . '|' . implode(';', array_map(static fn (array $w): string => $w[1] . ':' . $w[2] . ':' . $w[3], $who)));
    }
}
