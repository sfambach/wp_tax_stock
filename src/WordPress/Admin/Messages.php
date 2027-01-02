<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use TaxmodStock\Core\StockError;

/**
 * The words for a refused booking — the core says why, the boundary says it in German (AR-2).
 */
final class Messages
{
    public static function of(StockError $error): string
    {
        // A structure pasted before 0.1.2 lacks the purchase's «Modell»; only the goods receipt needs it.
        if ($error->reason === 'not_configured' && $error->detail === 'fields.purchase_model') {
            return __('Goods in needs fields.purchase_model (the field «Model» of the order items) in the stock structure. Please insert the structure from structure-live.json again (Taxonomy Modeller › Configuration › Stock).', 'taxmod-stock');
        }

        return match ($error->reason) {
            /* translators: %s: key of the missing id, e.g. nodes.lager */
            'not_configured'            => sprintf(__('The stock structure is not completely set: %s is missing (Taxonomy Modeller › Configuration › Stock).', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the purchase */
            'purchase_undetermined'     => sprintf(__('Order item #%s is not determined yet — determine it first, then book it in.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the purchase */
            'purchase_without_thing'    => sprintf(__('Order item #%s has no material — choose one, search or «create new».', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the purchase */
            /* translators: %s: record id of the purchase */
            'not_stocked_without_reason' => sprintf(__('Order item #%s: please give a reason why it is not put away.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the purchase */
            'not_closed_without_stock'  => sprintf(__('Order item #%s is not closed as «not put away».', 'taxmod-stock'), $error->detail),
            'contact_without_name'      => __('A new contact needs a name.', 'taxmod-stock'),
            'unit_without_name'         => __('Quantity, unit and prefix need a name.', 'taxmod-stock'),
            /* translators: %s: what was typed */
            'unit_bad_number'           => sprintf(__('«%s» is not a valid number (factor never 0).', 'taxmod-stock'), $error->detail),
            'choice_without_name'       => __('A value of a choice list needs a name.', 'taxmod-stock'),
            /* translators: %s: node id */
            'not_a_choice'              => sprintf(__('Node %s is not a value of this choice list.', 'taxmod-stock'), $error->detail),
            /* translators: %s: node id */
            'not_a_contact_group'       => sprintf(__('Node %s is not in the contact branch.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'contact_not_undoable'      => sprintf(__('Contact %s can no longer be undone; remove it in the Taxonomy Modeller.', 'taxmod-stock'), $error->detail),
            /* translators: %s: field=value as typed */
            /* translators: %s: names of place types */
            /* translators: %s: record id */
            /* translators: %s: why */
            'place_without_name'        => __('A new storage place needs a name.', 'taxmod-stock'),
            /* translators: %s: record id of the place */
            'place_type_loop'           => sprintf(__('Place type #%s contains itself through its parts.', 'taxmod-stock'), $error->detail),
            'place_into_itself'         => sprintf(__('Storage place #%s cannot lie in itself or in something that lies in it.', 'taxmod-stock'), $error->detail),
            'already_received'          => sprintf(__('Order item #%s has already been received.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'revision_as_material'      => sprintf(__('#%s is a board revision, not a material: choose its bare board or finished material.', 'taxmod-stock'), $error->detail),
            'not_a_thing'               => sprintf(__('#%s is not a material in the tree.', 'taxmod-stock'), $error->detail),
            /* translators: %s: node id */
            'not_a_group'               => sprintf(__('Node %s is not a group under Model.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'cut_not_possible'          => vsprintf(__('Pieces with %1$s pins cannot be cut from a strip with %2$s pins.', 'taxmod-stock'), explode('|', $error->detail) + ['', '']),
            /* translators: %s: record id */
            'unknown_lot'               => sprintf(__('#%s is not a stock lot.', 'taxmod-stock'), $error->detail),
            'not_recorded'              => sprintf(__('Lot #%s is no recording of a sale that still stands.', 'taxmod-stock'), $error->detail),
            'not_for_recorded'          => sprintf(__('Lot #%s cannot stand in for the recording: another material, a recording itself, or too little left.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'no_calculation'            => sprintf(__('Lot #%s has no calculation from manufacturing.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'no_build_found'            => sprintf(__('The completion\'s consumption for lot #%s cannot be found.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'build_ambiguous'           => sprintf(__('Several consumptions fit the completion for lot #%s; the price is not recalculated.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'not_a_stage'               => sprintf(__('#%s is not a stage of a stock lot.', 'taxmod-stock'), $error->detail),
            'cut_no_lot'                => sprintf(__('#%s is not a lot in stock that can be cut from.', 'taxmod-stock'), $error->detail),
            'cut_too_short'             => vsprintf(__('Lot #%1$s is not enough: cutting needs %2$s.', 'taxmod-stock'), explode('|', $error->detail) + ['', '']),
            'not_a_location'            => sprintf(__('#%s is not a storage place.', 'taxmod-stock'), $error->detail),
            'not_a_firm'                => sprintf(__('#%s is not a company under «Organisation».', 'taxmod-stock'), $error->detail),
            'not_a_pack_content'        => sprintf(__('«%s» is not a pack content: a number greater than zero.', 'taxmod-stock'), $error->detail),
            'not_a_unit'                => sprintf(__('#%s is neither a base unit nor a prefix.', 'taxmod-stock'), $error->detail),
            'set_without_content'       => __('A set needs at least one content row (material and quantity).', 'taxmod-stock'),
            /* translators: %s: the lot already used */
            'set_already_used'          => sprintf(__('Set cannot be changed: something has already been booked out of or consumed from lot %s.', 'taxmod-stock'), \TaxmodStock\Core\LabelKind::Lot->code((int) $error->detail)),
            'not_a_lot'                 => sprintf(__('Order item #%s is not a bundle: splitting only works for «not determined yet», and it needs at least one row.', 'taxmod-stock'), $error->detail),
            'thing_without_name'        => __('A new material needs a designation.', 'taxmod-stock'),
            'thing_without_group'       => __('A new material needs a material group in the tree.', 'taxmod-stock'),
            /* translators: %s: record id of the purchase */
            'not_in_order'              => sprintf(__('Order item #%s does not belong to this order.', 'taxmod-stock'), $error->detail),
            /* translators: %s: what was typed */
            'not_a_quantity'            => sprintf(__('«%s» is not a valid quantity.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            /* translators: %s: lot id and the reason it is blocked */
            'lot_blocked_for'           => sprintf(__('Lot #%s — blocked. Release the block first (lot or place).', 'taxmod-stock'), $error->detail),
            'lot_blocked'               => sprintf(__('Lot #%s is blocked: it still has to be tested. Only a test result releases it.', 'taxmod-stock'), $error->detail),
            'no_way_chosen'             => __('Please choose where the stock of the previous sub-places goes.', 'taxmod-stock'),
            /* translators: %s: the material and its variants */
            'choose_variant'            => sprintf(__('The material has variants; a variant is put away. Please assign a variant at the order item — %s', 'taxmod-stock'), $error->detail),
            'variants_need_two'         => __('Tick at least two materials to combine them as variants.', 'taxmod-stock'),
            'variants_two_groups'       => __('The ticked materials belong to two variant groups. Please tick only materials of one group and free ones.', 'taxmod-stock'),
            'group_without_name'        => __('Please name the variant group.', 'taxmod-stock'),
            /* translators: %s: material numbers */
            'not_in_a_live_group'       => sprintf(__('Not in a variant group with live presets, nothing to dissolve: %s', 'taxmod-stock'), $error->detail),
            'not_a_variant'             => sprintf(__('No variant, nothing to release: %s', 'taxmod-stock'), $error->detail),
            /* translators: %s: lot numbers */
            'no_standard_place'         => sprintf(__('Without default storage place: %s. Choose the target for these lots with «Transfer to …».', 'taxmod-stock'), $error->detail),
            /* translators: %s: purchase numbers */
            'price_unconfirmed'         => sprintf(__('Not booked in: the unit price of %s deviates strongly from the last order item. Please check and tick «Price is right».', 'taxmod-stock'), $error->detail),
            'nothing_to_book'           => __('Nothing to book: no row filled in.', 'taxmod-stock'),
            'lot_has_value'             => __('The lot already has a value per piece.', 'taxmod-stock'),
            'serial_needs_one_piece'    => __('A serial number names one piece: the lot must hold exactly one. Split it first.', 'taxmod-stock'),
            'serial_taken'              => __('This serial number is already given to another lot; a serial number is never given twice.', 'taxmod-stock'),
            /* translators: %s: record id of the thing */
            'no_purchase'               => sprintf(__('There is no order item #%s.', 'taxmod-stock'), $error->detail),
            'no_lot'                    => sprintf(__('Material #%s has no matching stock lot.', 'taxmod-stock'), $error->detail),
            'already_booked'            => __('Something of this order is already booked in — it stays arrived.', 'taxmod-stock'),
            'nothing_to_unbook'         => __('Nothing of this order is booked in.', 'taxmod-stock'),
            /* translators: %s: record id of the lot */
            /* translators: %s: record id of the lot */
            'lot_booked_since_count'    => sprintf(__('Stock lot #%s has further bookings since the stocktaking (consumption, transfer, reservation) — cancel those first.', 'taxmod-stock'), $error->detail),
            'follow_up_bookings'        => sprintf(
                /* translators: 1: record id of the lot, 2: record ids of the Vorgänge, in the order to cancel them */
                __('Stock lot #%1$s has follow-up bookings — cancel those first, in this order: %2$s.', 'taxmod-stock'),
                $error->followUps()['lot'],
                implode(' → ', array_map(static fn (int $deal): string => '#' . $deal, $error->followUps()['deals']))
            ),
            'booking_is_not_undone'     => sprintf(
                /* translators: %s: record ids of the Vorgänge */
                __('This change is a booking (transaction %s) — the way back is cancellation, not undo.', 'taxmod-stock'),
                implode(', ', array_map(static fn (string $deal): string => '#' . $deal, array_filter(explode(',', $error->detail))))
            ),
            'lot_already_used'          => sprintf(__('Stock lot #%s has been consumed or counted since goods in — the goods in stays.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the thing */
            'not_enough_for_build'      => sprintf(__('Material #%s is not in the container in the quantity needed — nothing booked.', 'taxmod-stock'), $error->detail),
            /* translators: %s: thing@place */
            'not_enough_to_pack'        => sprintf(__('%s: not enough of this part lies free at the place — no set packed.', 'taxmod-stock'), $error->detail),
            'not_enough_to_pick'        => sprintf(__('%s: not that much free material lies at the named place — nothing transferred.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the thing */
            'not_taken_for_build'       => sprintf(__('This order did not take as much of material #%s as is to be returned — nothing booked.', 'taxmod-stock'), $error->detail),
            'does_not_fit'              => __('Does not fit: the outer dimension is larger than the place\'s inner dimension, and its place type reports this as «Error» — nothing changed.', 'taxmod-stock'),
            'not_produced_for_order'    => sprintf(__('This order did not put away as much of material #%s as is to be cancelled — nothing booked.', 'taxmod-stock'), $error->detail),
            'no_tracking_number'        => __('No tracking number entered.', 'taxmod-stock'),
            /* translators: %s: role of the order field, e.g. received_at */
            'no_import_targets'         => sprintf(__('The orders\' field «%s» is missing from the inbox\'s target ids (Taxonomy Modeller › Configuration › Import).', 'taxmod-stock'), $error->detail),
            'test_without_reason'       => __('«Partly OK» and «Maintenance needed» need a reason: what does not work, what is to be done.', 'taxmod-stock'),
            /* translators: %s: record id of the order */
            'not_a_demand'              => sprintf(__('#%s is no open demand (order «Draft» without supplier).', 'taxmod-stock'), $error->detail),
            'demand_without_name'       => __('A new demand needs a name, e.g. the project.', 'taxmod-stock'),
            'no_merchant'               => __('Please choose or enter a supplier.', 'taxmod-stock'),
            /* translators: %s: supplier */
            'other_value'               => sprintf(__('Not assigned: the shop names another value (%s) than the position. Check the number or confirm it in the search.', 'taxmod-stock'), $error->detail),
            'one_per_supplier'          => sprintf(__('Tick only one hit per supplier (%s twice).', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the order */
            'other_merchant'            => sprintf(__('Draft #%s belongs to another supplier: merging and moving only within one supplier.', 'taxmod-stock'), $error->detail),
            'not_a_draft'               => sprintf(__('Order #%s is not in the right status for this step.', 'taxmod-stock'), $error->detail),
            /* translators: %s: the modeller's message */
            'would_drop'                => sprintf(__('Not moved: the new group lacks fields whose values would be lost: %s. First clear the values or create the fields at the group.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'cut_piece_moved'           => sprintf(__('Lot #%s from cutting no longer lies where the cutting put it (consumed or transferred) — book it back first, then cancel.', 'taxmod-stock'), $error->detail),
            'purchase_lies_nowhere'     => sprintf(__('Nothing of order item #%s is left in stock (consumed or booked out) — nothing to transfer.', 'taxmod-stock'), $error->detail),
            'same_place'                => sprintf(__('Lot #%s already lies there — please choose another place.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'same_material'             => sprintf(__('Lot #%s already belongs to this material — please choose the right one.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'material_of_build'         => sprintf(__('Lot #%s comes from a manufacturing order: its material is the order\'s — nothing changed.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'material_reserved'         => sprintf(__('Lot #%s is reserved: first cancel the reservation, then change the material — nothing changed.', 'taxmod-stock'), $error->detail),
            /* translators: %s: lot and place, «lot@place» */
            'not_enough_at'             => sprintf(__('Not that much lies there (lot@place %s) — transfer at most the quantity that lies at this place.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the Vorgang */
            'already_cancelled'         => sprintf(__('Transaction #%s is already cancelled or is itself a cancellation.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the Vorgang */
            'not_cancellable'           => sprintf(__('Transaction #%s cannot be cancelled here.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            /* translators: %s: record id of the lot */
            'lot_in_reserved_area'      => sprintf(__('Lot #%s lies in a project box or is reserved: not transferred with the others. Transfer it at the lot; nothing was booked.', 'taxmod-stock'), $error->detail),
            'already_reserved'          => sprintf(__('Lot #%s is already reserved and may not go into an area reserved for production.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the place */
            'not_same_level'            => sprintf(__('Storage place #%s is on another level: ordering only works between siblings. To move, drag onto the row itself.', 'taxmod-stock'), $error->detail),
            'reserved_for_sale'         => sprintf(__('Storage place #%s is a sales box: consumption there is only for a sale; for everything else transfer out of the box first.', 'taxmod-stock'), $error->detail),
            'reserved_for_production'   => sprintf(__('Storage place #%s is reserved: consumption there is only for its reference (its project, otherwise «for production»); for everything else transfer out of the area first.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'reserved_for_other'        => sprintf(__('Lot #%s is reserved: only what is free may be consumed, or for exactly the reservation\'s reference.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'not_a_reservation'         => sprintf(__('#%s is not a reservation.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'loss_too_large'            => sprintf(__('Lot #%s does not have that much rest — no more can have been lost.', 'taxmod-stock'), $error->detail),
            'not_enough_free'           => sprintf(__('Lot #%s does not have that much free — part of it lies in a reserved area or is already reserved.', 'taxmod-stock'), $error->detail),
            'consumption_too_large'     => (static function (string $detail): string {
                [$lot, $rest] = array_pad(explode('|', $detail, 2), 2, '0');

                /* translators: 1: the lot's id, 2: what lies at the place */
                return sprintf(__('Not that much lies there: lot #%1$s holds %2$s at this place — book out at most that.', 'taxmod-stock'), $lot, \Taxmod\WordPress\Admin\ListPage::number((float) $rest));
            })($error->detail),
            'sale_too_large'            => sprintf(__('Lot #%s does not have that much rest for this sale.', 'taxmod-stock'), $error->detail),
            'no_backfill_place'         => sprintf(__('No storage place for the late recording of material #%s: neither given nor set at the material, at its group or as «Storage place for order items without material».', 'taxmod-stock'), $error->detail),
            'place_in_use'              => sprintf(__('This storage place is still needed: %s', 'taxmod-stock'), $error->detail),
            /* translators: %s: what still needs it */
            'record_in_use'             => sprintf(__('Cannot be deleted: %s', 'taxmod-stock'), $error->detail),
            'cannot_retire'             => sprintf(__('Cannot be retired: %s', 'taxmod-stock'), $error->detail),
            'no_subject'                => __('No valid reference: a project or a sale.', 'taxmod-stock'),
            'not_an_order_of_project'   => __('Only an order of this project gets something assigned from a project container.', 'taxmod-stock'),
            'no_consumption_kind'       => __('Please choose the kind of consumption (e.g. operating supplies).', 'taxmod-stock'),
            /* translators: %s: what was typed */
            'not_a_date'                => sprintf(__('«%s» is not a valid date.', 'taxmod-stock'), $error->detail),
            'model_refused'             => sprintf(__('The Taxonomy Modeller refused the booking, nothing was written: %s', 'taxmod-stock'), $error->detail),
            'parts_referenced'          => self::partsReferenced($error->detail),
            default                     => $error->getMessage(),
        };
    }

    /** D-1099: who still points at a position of the head, one «Position #… ← #… («Feld»)» each. */
    private static function partsReferenced(string $detail): string
    {
        [$head, $list] = explode('|', $detail, 2) + [1 => ''];
        $who           = [];

        foreach (array_filter(explode(';', $list)) as $entry) {
            [$part, $record, $field] = explode(':', $entry, 3) + [1 => '', 2 => ''];
            /* translators: 1: record id of the position, 2: record id that points at it, 3: name of its field */
            $who[] = sprintf(__('Position #%1$s ← #%2$s («%3$s»)', 'taxmod-stock'), $part, $record, $field);
        }

        /* translators: 1: record id of the head (order, Vorgang), 2: list of who points at its positions */
        return sprintf(__('#%1$s cannot be deleted: other records still refer to its positions — %2$s. Remove these references first; nothing was written.', 'taxmod-stock'), $head, implode('; ', $who));
    }

    public static function lockReason(string $reason): string
    {
        return match ($reason) {
            'received'                  => __('already received', 'taxmod-stock'),
            'not_stocked'               => __('not put away', 'taxmod-stock'),
            'purchase_undetermined'     => __('not determined yet', 'taxmod-stock'),
            'purchase_without_thing'    => __('no material', 'taxmod-stock'),
            default                     => $reason,
        };
    }
}
