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
            return __('Der Wareneingang braucht fields.purchase_model (das Feld «Modell» der Bestellpositionen) in der Lager-Struktur. Bitte die Struktur aus structure-live.json neu einfügen (Taxonomy Modeller › Configuration › Lager).', 'taxmod-stock');
        }

        return match ($error->reason) {
            /* translators: %s: key of the missing id, e.g. nodes.lager */
            'not_configured'            => sprintf(__('Die Lager-Struktur ist nicht vollständig eingestellt: %s fehlt (Taxonomy Modeller › Configuration › Lager).', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the purchase */
            'purchase_undetermined'     => sprintf(__('Bestellposition #%s ist noch nicht näher bestimmt — erst bestimmen, dann einbuchen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the purchase */
            'purchase_without_thing'    => sprintf(__('Bestellposition #%s hat kein Material — eines wählen, suchen oder «neu anlegen».', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the purchase */
            /* translators: %s: record id of the purchase */
            'not_stocked_without_reason' => sprintf(__('Bestellposition #%s: Bitte einen Grund angeben, warum sie nicht eingelagert wird.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the purchase */
            'not_closed_without_stock'  => sprintf(__('Bestellposition #%s ist nicht als «nicht eingelagert» abgeschlossen.', 'taxmod-stock'), $error->detail),
            'contact_without_name'      => __('Ein neuer Kontakt braucht einen Namen.', 'taxmod-stock'),
            'unit_without_name'         => __('Größe, Einheit und Präfix brauchen einen Namen.', 'taxmod-stock'),
            /* translators: %s: what was typed */
            'unit_bad_number'           => sprintf(__('«%s» ist keine gültige Zahl (Faktor nie 0).', 'taxmod-stock'), $error->detail),
            'choice_without_name'       => __('Ein Wert einer Auswahlliste braucht einen Namen.', 'taxmod-stock'),
            /* translators: %s: node id */
            'not_a_choice'              => sprintf(__('Knoten %s ist kein Wert dieser Auswahlliste.', 'taxmod-stock'), $error->detail),
            /* translators: %s: node id */
            'not_a_contact_group'       => sprintf(__('Knoten %s liegt nicht im Kontakt-Ast.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'contact_not_undoable'      => sprintf(__('Kontakt %s kann nicht mehr zurückgenommen werden; im Taxonomy Modeller entfernen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: field=value as typed */
            /* translators: %s: names of place types */
            /* translators: %s: record id */
            /* translators: %s: why */
            'place_without_name'        => __('Ein neuer Lagerort braucht einen Namen.', 'taxmod-stock'),
            /* translators: %s: record id of the place */
            'place_type_loop'           => sprintf(__('Platzart #%s enthält sich über ihre Teile selbst.', 'taxmod-stock'), $error->detail),
            'place_into_itself'         => sprintf(__('Lagerort #%s kann nicht in sich selbst oder in etwas liegen, das in ihm liegt.', 'taxmod-stock'), $error->detail),
            'already_received'          => sprintf(__('Bestellposition #%s ist schon eingegangen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'not_a_thing'               => sprintf(__('#%s ist kein Material im Baum.', 'taxmod-stock'), $error->detail),
            /* translators: %s: node id */
            'not_a_group'               => sprintf(__('Knoten %s ist keine Gruppe unter Model.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'cut_not_possible'          => vsprintf(__('Aus einer Leiste mit %2$s Polen lassen sich keine Stücke mit %1$s Polen ablängen.', 'taxmod-stock'), explode('|', $error->detail) + ['', '']),
            /* translators: %s: record id */
            'unknown_lot'               => sprintf(__('#%s ist kein Bestandsposten.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'no_calculation'            => sprintf(__('Posten #%s hat keine Kalkulation aus der Fertigung.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'no_build_found'            => sprintf(__('Für Posten #%s ist der Verbrauch der Fertigmeldung nicht zu finden.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'build_ambiguous'           => sprintf(__('Für Posten #%s passen mehrere Verbräuche zur Fertigmeldung; der Preis wird nicht neu berechnet.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'not_a_stage'               => sprintf(__('#%s ist keine Stufe eines Bestandspostens.', 'taxmod-stock'), $error->detail),
            'cut_no_lot'                => sprintf(__('#%s ist kein Posten im Bestand, aus dem abgelängt werden kann.', 'taxmod-stock'), $error->detail),
            'cut_too_short'             => vsprintf(__('Posten #%1$s reicht nicht: zum Ablängen werden %2$s gebraucht.', 'taxmod-stock'), explode('|', $error->detail) + ['', '']),
            'not_a_location'            => sprintf(__('#%s ist kein Lagerort.', 'taxmod-stock'), $error->detail),
            'not_a_firm'                => sprintf(__('#%s ist keine Firma unter «Organisation».', 'taxmod-stock'), $error->detail),
            'not_a_pack_content'        => sprintf(__('«%s» ist kein Packungsinhalt: eine Zahl größer als null.', 'taxmod-stock'), $error->detail),
            'not_a_unit'                => sprintf(__('#%s ist keine Basiseinheit und kein Vorsatz.', 'taxmod-stock'), $error->detail),
            'set_without_content'       => __('Ein Set braucht mindestens eine Zeile Inhalt (Material und Menge).', 'taxmod-stock'),
            /* translators: %s: the lot already used */
            'set_already_used'          => sprintf(__('Set kann nicht geändert werden: aus Posten %s ist schon etwas ausgebucht oder verbraucht.', 'taxmod-stock'), \TaxmodStock\Core\LabelKind::Lot->code((int) $error->detail)),
            'not_a_lot'                 => sprintf(__('Bestellposition #%s ist kein Konvolut: Aufteilen geht nur bei «noch nicht näher bestimmt», und es braucht mindestens eine Zeile.', 'taxmod-stock'), $error->detail),
            'thing_without_name'        => __('Ein neues Material braucht eine Bezeichnung.', 'taxmod-stock'),
            'thing_without_group'       => __('Ein neues Material braucht eine Materialgruppe im Baum.', 'taxmod-stock'),
            /* translators: %s: record id of the purchase */
            'not_in_order'              => sprintf(__('Bestellposition #%s gehört nicht zu dieser Bestellung.', 'taxmod-stock'), $error->detail),
            /* translators: %s: what was typed */
            'not_a_quantity'            => sprintf(__('«%s» ist keine gültige Menge.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'lot_blocked'               => sprintf(__('Posten #%s ist gesperrt: er muss noch getestet werden. Erst ein Testergebnis gibt ihn frei.', 'taxmod-stock'), $error->detail),
            'no_way_chosen'             => __('Bitte wählen, wohin der Bestand der bisherigen Unterplätze geht.', 'taxmod-stock'),
            /* translators: %s: the material and its variants */
            'choose_variant'            => sprintf(__('Das Material hat Varianten; eingelagert wird eine Variante. Bitte bei der Bestellposition eine Variante zuordnen — %s', 'taxmod-stock'), $error->detail),
            'variants_need_two'         => __('Mindestens zwei Materialien anhaken, um sie als Varianten zusammenzufassen.', 'taxmod-stock'),
            'variants_two_groups'       => __('Die angehakten Materialien gehören zu zwei Variantengruppen. Bitte nur Materialien einer Gruppe und freie anhaken.', 'taxmod-stock'),
            'not_a_variant'             => sprintf(__('Keine Variante, nichts zu lösen: %s', 'taxmod-stock'), $error->detail),
            /* translators: %s: lot numbers */
            'no_standard_place'         => sprintf(__('Ohne Standard-Lagerort: %s. Für diese Posten das Ziel mit «Umbuchen nach …» wählen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: purchase numbers */
            'price_unconfirmed'         => sprintf(__('Nicht eingebucht: der Stückpreis von %s weicht stark von der letzten Bestellposition ab. Bitte prüfen und «Preis stimmt» anhaken.', 'taxmod-stock'), $error->detail),
            'nothing_to_book'           => __('Nichts zu buchen: keine Zeile ausgefüllt.', 'taxmod-stock'),
            'lot_has_value'             => __('Der Posten hat schon einen Wert je Stück.', 'taxmod-stock'),
            /* translators: %s: record id of the thing */
            'no_lot'                    => sprintf(__('Material #%s hat keinen passenden Bestandsposten.', 'taxmod-stock'), $error->detail),
            'already_booked'            => __('Von dieser Bestellung ist schon etwas eingebucht — sie bleibt angekommen.', 'taxmod-stock'),
            'nothing_to_unbook'         => __('Von dieser Bestellung ist nichts eingebucht.', 'taxmod-stock'),
            /* translators: %s: record id of the lot */
            /* translators: %s: record id of the lot */
            'lot_booked_since_count'    => sprintf(__('Bestandsposten #%s hat seit der Inventur weitere Buchungen (Verbrauch, Umbuchung, Reservierung) — erst diese stornieren.', 'taxmod-stock'), $error->detail),
            'follow_up_bookings'        => sprintf(
                /* translators: 1: record id of the lot, 2: record ids of the Vorgänge, in the order to cancel them */
                __('Bestandsposten #%1$s hat Folgebuchungen — erst diese stornieren, in dieser Reihenfolge: %2$s.', 'taxmod-stock'),
                $error->followUps()['lot'],
                implode(' → ', array_map(static fn (int $deal): string => '#' . $deal, $error->followUps()['deals']))
            ),
            'booking_is_not_undone'     => sprintf(
                /* translators: %s: record ids of the Vorgänge */
                __('Diese Änderung ist eine Buchung (Vorgang %s) — Rückweg ist Storno, nicht Rückgängig.', 'taxmod-stock'),
                implode(', ', array_map(static fn (string $deal): string => '#' . $deal, array_filter(explode(',', $error->detail))))
            ),
            'lot_already_used'          => sprintf(__('Bestandsposten #%s wurde seit dem Wareneingang verbraucht oder gezählt — der Wareneingang bleibt.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the thing */
            'not_enough_for_build'      => sprintf(__('Material #%s liegt nicht in der benötigten Menge im Gebinde — nichts gebucht.', 'taxmod-stock'), $error->detail),
            /* translators: %s: thing@place */
            'not_enough_to_pick'        => sprintf(__('%s: Am genannten Ort liegt nicht so viel freies Material — nichts umgebucht.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the thing */
            'not_taken_for_build'       => sprintf(__('Von Material #%s hat dieser Auftrag nicht so viel entnommen, wie zurückgegeben werden soll — nichts gebucht.', 'taxmod-stock'), $error->detail),
            'does_not_fit'              => __('Passt nicht: die Außenabmessung ist größer als die Innenabmessung des Ortes, und seine Platzart meldet das als «Fehler» — nichts geändert.', 'taxmod-stock'),
            'not_produced_for_order'    => sprintf(__('Von Material #%s hat dieser Auftrag nicht so viel eingelagert, wie storniert werden soll — nichts gebucht.', 'taxmod-stock'), $error->detail),
            'no_tracking_number'        => __('Keine Sendungsnummer eingegeben.', 'taxmod-stock'),
            /* translators: %s: role of the order field, e.g. received_at */
            'no_import_targets'         => sprintf(__('Das Feld «%s» der Bestellungen fehlt in den Ziel-Ids des Eingangs (Taxonomy Modeller › Configuration › Import).', 'taxmod-stock'), $error->detail),
            'test_without_reason'       => __('«Teilweise OK» und «Wartung nötig» brauchen eine Begründung: was geht nicht, was ist zu tun.', 'taxmod-stock'),
            /* translators: %s: record id of the order */
            'not_a_demand'              => sprintf(__('#%s ist kein offener Bedarf (Bestellung «Entwurf» ohne Händler).', 'taxmod-stock'), $error->detail),
            'demand_without_name'       => __('Ein neuer Bedarf braucht einen Namen, z. B. das Projekt.', 'taxmod-stock'),
            'no_merchant'               => __('Bitte einen Händler wählen oder eintragen.', 'taxmod-stock'),
            /* translators: %s: record id of the order */
            'other_merchant'            => sprintf(__('Entwurf #%s gehört zu einem anderen Händler: zusammenführen und verschieben nur innerhalb eines Händlers.', 'taxmod-stock'), $error->detail),
            'not_a_draft'               => sprintf(__('Bestellung #%s steht nicht im passenden Status für diesen Schritt.', 'taxmod-stock'), $error->detail),
            /* translators: %s: the modeller's message */
            'would_drop'                => sprintf(__('Nicht verschoben: in der neuen Gruppe fehlen Felder, deren Werte dabei verloren gingen: %s. Erst die Werte leeren oder die Felder an der Gruppe anlegen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'cut_piece_moved'           => sprintf(__('Posten #%s aus dem Ablängen liegt nicht mehr, wo das Ablängen ihn hingelegt hat (verbraucht oder umgebucht) — erst zurückbuchen, dann stornieren.', 'taxmod-stock'), $error->detail),
            'purchase_lies_nowhere'     => sprintf(__('Von Bestellposition #%s liegt nichts mehr im Lager (verbraucht oder ausgebucht) — nichts umzubuchen.', 'taxmod-stock'), $error->detail),
            'same_place'                => sprintf(__('Posten #%s liegt schon dort — bitte einen anderen Ort wählen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'same_material'             => sprintf(__('Posten #%s gehört schon zu diesem Material — bitte das richtige wählen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'material_of_build'         => sprintf(__('Posten #%s kommt aus einem Fertigungsauftrag: sein Material ist das des Auftrags — nichts geändert.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'material_reserved'         => sprintf(__('Posten #%s ist reserviert: erst die Reservierung stornieren, dann das Material ändern — nichts geändert.', 'taxmod-stock'), $error->detail),
            /* translators: %s: lot and place, «lot@place» */
            'not_enough_at'             => sprintf(__('So viel liegt dort nicht (Posten@Ort %s) — höchstens die Menge, die an diesem Ort liegt, umbuchen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the Vorgang */
            'already_cancelled'         => sprintf(__('Vorgang #%s ist schon storniert oder selbst ein Storno.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the Vorgang */
            'not_cancellable'           => sprintf(__('Vorgang #%s lässt sich hier nicht stornieren.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'already_reserved'          => sprintf(__('Posten #%s ist schon reserviert und darf nicht in einen für die Produktion reservierten Bereich.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the place */
            'not_same_level'            => sprintf(__('Lagerort #%s liegt auf einer anderen Ebene: einreihen geht nur zwischen Geschwistern. Zum Verschieben auf die Zeile selbst ziehen.', 'taxmod-stock'), $error->detail),
            'reserved_for_sale'         => sprintf(__('Lagerort #%s ist eine Verkaufsbox: verbraucht wird dort nur für einen Verkauf, für alles andere erst aus der Box umbuchen.', 'taxmod-stock'), $error->detail),
            'reserved_for_production'   => sprintf(__('Lagerort #%s ist reserviert: verbraucht wird dort nur für seinen Bezug (sein Projekt, sonst «für Produktion»), für alles andere erst aus dem Bereich umbuchen.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'reserved_for_other'        => sprintf(__('Posten #%s ist reserviert: verbraucht werden darf nur, was frei ist, oder für genau den Bezug der Reservierung.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id */
            'not_a_reservation'         => sprintf(__('#%s ist keine Reservierung.', 'taxmod-stock'), $error->detail),
            /* translators: %s: record id of the lot */
            'loss_too_large'            => sprintf(__('Posten #%s hat nicht so viel Rest — mehr kann nicht verloren gegangen sein.', 'taxmod-stock'), $error->detail),
            'not_enough_free'           => sprintf(__('Posten #%s hat nicht so viel frei — ein Teil liegt in einem reservierten Bereich oder ist schon reserviert.', 'taxmod-stock'), $error->detail),
            'sale_too_large'            => sprintf(__('Posten #%s hat nicht so viel Rest für diesen Verkauf.', 'taxmod-stock'), $error->detail),
            'no_backfill_place'         => sprintf(__('Kein Lagerort für die Nacherfassung von Material #%s: weder angegeben noch am Material, an seiner Gruppe oder als «Lagerort für Bestellpositionen ohne Material» eingestellt.', 'taxmod-stock'), $error->detail),
            'place_in_use'              => sprintf(__('Dieser Lagerort wird noch gebraucht: %s', 'taxmod-stock'), $error->detail),
            'no_subject'                => __('Kein gültiger Bezug: ein Projekt oder ein Verkauf.', 'taxmod-stock'),
            'not_an_order_of_project'   => __('Aus einem Projekt-Gebinde bekommt nur ein Auftrag dieses Projekts etwas zugewiesen.', 'taxmod-stock'),
            'no_consumption_kind'       => __('Bitte die Art des Verbrauchs wählen (z. B. Betriebsbedarf).', 'taxmod-stock'),
            /* translators: %s: what was typed */
            'not_a_date'                => sprintf(__('«%s» ist kein gültiges Datum.', 'taxmod-stock'), $error->detail),
            'model_refused'             => sprintf(__('Der Taxonomy Modeller hat die Buchung abgelehnt, nichts wurde geschrieben: %s', 'taxmod-stock'), $error->detail),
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
        return sprintf(__('#%1$s lässt sich nicht löschen: auf seine Positionen verweisen noch andere Sätze — %2$s. Erst diese Verweise entfernen; nichts wurde geschrieben.', 'taxmod-stock'), $head, implode('; ', $who));
    }

    public static function lockReason(string $reason): string
    {
        return match ($reason) {
            'received'                  => __('schon eingegangen', 'taxmod-stock'),
            'not_stocked'               => __('nicht eingelagert', 'taxmod-stock'),
            'purchase_undetermined'     => __('noch nicht näher bestimmt', 'taxmod-stock'),
            'purchase_without_thing'    => __('kein Material', 'taxmod-stock'),
            default                     => $reason,
        };
    }
}
