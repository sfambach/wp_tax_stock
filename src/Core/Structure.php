<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Where the Stock tables live in the model: node, field and value ids, read from one option.
 *
 * The module never names a node by its label (code standard: no special-casing by name); every id it
 * writes to comes from here. `structure-live.json` holds the ids of fambach.net.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/konzept.md §12
 */
final class Structure
{
    /** D-995: the thing in the tree is the material; «lager» is the Lager view, one record per thing. */
    private const NODES = ['lager', 'lot', 'transaction', 'line', 'location', 'order', 'purchase', 'money'];

    private const FIELDS = [
        'label',
        'lager_thing', 'lager_single', 'lager_min',
        'lot_thing', 'lot_purchase', 'lot_location', 'lot_value', 'lot_date',
        'transaction_kind', 'transaction_date', 'transaction_order', 'transaction_source', 'transaction_lines',
        'line_lot', 'line_quantity', 'line_counted',
        'order_status', 'order_lines',
        'purchase_model', 'purchase_quantity', 'purchase_undetermined', 'purchase_landed_price', 'purchase_unit_price',
        'money_amount', 'money_unit',
    ];

    /** Nodes the module uses when they are there: the choices of «Verwendung». */
    private const OPTIONAL_NODES = ['lager_use', 'source', 'firm', 'base_units', 'prefixes', 'project', 'sale', 'offer',
        // D-1695: the data element «Teilenummer»; every field of a material pointing at it identifies the material.
        'part_number',
        // Stefan 20.12.: the data elements «Teilbar nach» and «Verlust je Schnitt»; the fields pointing at them hang at the groups
        // that need them (Stift-/Buchsenleiste) and win over the former ones in the Lager record.
        'split_by_element', 'cut_loss_element',
        // Stefan 19.12. 09:32: the data elements «Abmessungen» and «Gewicht» — technical data the material shows along, never stores twice.
        'dimensions_element', 'weight_element',
        // D-1123: the kinds of place and the parts a kind brings along.
        'location_type', 'location_type_part',
        // D-1381: the lines of a set's wanted content.
        'set_content',
        // B25/N6 (2.0, model act pending): a test protocol of a lot (one per test) and the result of one test step in it.
        'test_protocol', 'test_protocol_step',
        // Stage 2.0 item B1: the sub-lines of a purchase (a set's rows while it is not put away yet).
        'sub_line',
        // Stage 2.0 item B5 (live act 895659): «Chargen» — a batch as a record of its own, with material and expiry date.
        'batch',
        // D-1139: a project's boards, their revisions and the revisions' positions — the parts list of a project box.
        'board', 'board_revision', 'bom_position',
        // D-1153, D-1159: the labels; D-1160: the category a material prints from.
        'label_template', 'label_materials',
        // D-1190, D-1191: the printers, next to the labels.
        'label_printer', 'label_roll',
        // D-1158: the Dimension node behind a place type's outer and inner size.
        'dimension',
        // D-1184: the contact branch (firms, suppliers, manufacturers, persons) shown under Logistik › Kontakte.
        'contact',
        // D-1255, D-1256: the list of manufacturers; a group's manufacturer field is the one that points at it.
        'manufacturer',
        // D-1257: the node every group of material lies under; a new material is made below it. Not «material»: that key
        // is the former name of «lager» (FORMER_KEYS), and an old pasted structure holding it would read as another site.
        'material_root',
        // D-1425: the frozen price calculation of a completion, its parts and its scrap.
        'calculation', 'calculation_part', 'calculation_scrap',
        // D-1541: the test rules and their filters «Feld · Operator · Wert»; D-1558: the root of every rule type.
        'test_rule', 'test_rule_filter', 'rules_root',
        // Stage 1.2 step 1 (Stefan 23.12. «Ja, schrittweise»): the stored place stock — material × place × lot × quantity.
        'place_stock',
        // Stefan 29.12.2026: the bare board materials (branch «Platine»); two naming one revision are a finding.
        'bare_board'];

    /** Fields the module uses when they are there and leaves out when they are not. */
    /** D-1303: the stages a lot from production runs through, in this order; «In Reparatur» and «Verschrottet» step aside. */
    public const STAGES = ['stage_from_production', 'stage_in_test', 'stage_packed', 'stage_booked', 'stage_repair', 'stage_scrapped'];

    private const OPTIONAL_FIELDS = [
        // Stage 1.2 «Sperren mit Grund» (provisional, model act with its card): a lot or a place blocked with a reason.
        'lot_block_reason', 'location_block_reason',
        // D-1627: the value per piece typed or booked (stock count, production); «Wert je Stück» is calculated from it and the purchase.
        'lot_value_entered',
        // «Aus Bestand zuweisen» (his choice 2026-11-13): the bill-of-materials position a reservation line stands in for.
        'line_position',
        'description', 'title_image', 'lager_use',
        // D-1205: the ordered picture list; its first picture is the title picture.
        'images', 'lager_location', 'transaction_project',
        // Plan 2.0 item 75 (provisional, field act with the material names): the datasheet's address a shop gave.
        'thing_datasheet',
        // D-1002: the test after the goods receipt; its result is the lot's condition.
        'lot_condition', 'lot_tested_on', 'lot_test_note',
        // D-1018: «Bezugsquellen» of the Lager view — firm and number — and the name of a firm.
        'lager_sources', 'source_firm', 'source_number', 'firm_name',
        // D-1568: the other names of a material («DB9», «Sub-D 9»), which the material search also finds.
        'thing_aliases',
        // B18 (2.0, model act pending): «Abgekündigt» (yes/no) and «Nachfolger» (a material) of a Lager record.
        'lager_discontinued', 'lager_successor',
        // Stefan 19.12. (B19/N18, model act pending): a material's «Technische Daten» — one record in the branch «Hardware».
        'thing_tech_data',
        // 2.0 act 894660: an other unit with its factor (item 15), batch and serial number duty per material (B5, B6), a lot's serial number.
        'lager_alt_unit', 'lager_unit_factor', 'lager_batch_required', 'lager_serial_required', 'lot_serial',
        // F42 step 2 (Stefan 18.12.): «Stillgelegt» at the model's base node — a material laid still keeps its records, lists leave it out.
        'retired',
        // Earth 28.12. (D-1850 fix): the contacts' own «Archiviert» at Kontakte 3083 (2.0 act pending) — not the material's `retired`.
        'contact_retired',
        // Stefan 28.12. (D-1854 follow-up): the contacts' own «Bilder» at «Organisation» (live 149000112510) — its first picture is a
        // supplier's logo in an order's head. Without the role no logo is shown (no guessing among other picture fields).
        'contact_images',
        // Stage 1.2 step 1: a place stock row's lot, place, material, quantity; step 2: its Bezug (reservation, Stefan 23.12.).
        'place_stock_lot', 'place_stock_location', 'place_stock_thing', 'place_stock_quantity', 'place_stock_reference',
        // Stefan 29.12.2026: the revision a bare board material is the board of.
        'bare_board_revision',
        // D-1019: the base unit the Lager view counts in, and how much of it one pack of a source holds.
        'lager_unit', 'lager_prefix', 'source_content',
        // Stefan 16.12. (changes D-1314): the latest price of a source — price each, from which quantity, of which day.
        'source_price', 'source_price_quantity', 'source_price_date',
        // N1 (2.0, model act pending): a source's lead time in days and its minimum order quantity, for the reorder point.
        'source_lead_days', 'source_min_quantity',
        // D-1022: shipping and fees of a purchase, from which the model calculates the landed price.
        'purchase_shipping_share', 'purchase_fees_share',
        // Stefan 02.01.2027 (card): the purchase's share of the work of ordering bare boards, added to the landed price like shipping.
        'purchase_labor_share',
        // The purchase tab of a material: who sold it, when, and what it cost in all.
        'order_merchant', 'order_platform', 'order_date', 'purchase_total_price',
        // D-1027, purchasing: the supplier's order number, the article number of a purchase, and the demand it came from.
        'order_number', 'purchase_number', 'purchase_demand',
        // Stefan 07.12. «Bestellprozess»: the Bezug a position is wanted for — a production order, project or sale; empty for stock.
        'purchase_reference', 'purchase_complaint',
        // Stefan 10.12. «Angebot angefragt»: the shops a demand's cart files were fetched for (firms 0..n).
        'order_asked',
        // D-1058: why a purchase was closed without going into stock.
        'purchase_not_stocked',
        // D-1411: the day one purchase arrived — its own status in the goods receipt.
        'purchase_arrived_on',
        // D-1030: the place a place sits in, whether it is a box, and the project a box belongs to.
        'location_parent', 'location_movable', 'location_project',
        // D-1039: the place a Pos line moves at; without it a line sits where its lot came in («Lagerort» of the lot).
        'line_location',
        // D-1036: a line that cancels another one (Storno), pointing at it.
        'line_reverses',
        // D-1082: a place reserved for production; everything on it and below it is reserved.
        'location_reserved',
        // D-1083: the reservation's subject (project or sale; D-1088: also the purpose of a consumption), its deadline, and the material of a position.
        'transaction_reference', 'transaction_deadline', 'line_thing',
        // D-1091: the box (a movable place) a Vorgang «Umlagerung» moved.
        'transaction_carrier',
        // D-1123: a place's kind; a kind's movable mark and parts; a part's kind and count.
        'location_place_type', 'type_movable', 'type_parts', 'part_type', 'part_count',
        // D-1139: the way from a project to its parts list.
        'project_boards', 'board_revisions', 'revision_positions', 'position_part', 'position_count',
        // D-1150: a place's short mark (A1-S1), put before its name wherever the place is named.
        'location_short',
        // D-1337: a kind's Kürzel, from which short marks are proposed. D-1338: a place's own colour over its kind's.
        'type_short', 'location_colour', 'type_colour',
        // D-1339: a part line counts its places as a unit value in pieces.
        'part_quantity',
        // D-1095: a place's own rank among its siblings — the setting «position» every record has (D-1250).
        'location_order',
        // D-1396: a finished board's revision, the revision's test steps, a step's instruction and firmware, their order.
        'thing_revision', 'revision_tests', 'test_instruction', 'test_firmware', 'test_order',
        // D-1184: a person's first name, put before the name in the contact list.
        'contact_first_name',
        // Plan 2.0 N7: a contact's partner roles (Lieferant, Hersteller, Kunde, Versanddienst) — more than one, beside its group.
        'contact_roles',
        // D-1249: a firm's link templates with {nr} — to an order by its number, to a product by its article number.
        'firm_order_link', 'firm_product_link',
        // D-1709: a firm's cart file — its head line, its line pattern with {nr} {menge} {bezeichnung}, the shop's upload page.
        'firm_cart_head', 'firm_cart_line', 'firm_cart_link',
        // D-1284: the field naming a material's Bauform — its nodes carry a default label, inherited like a group's.
        'thing_form',
        // D-1151: the unit name a line of a place type's parts gives the places it brings.
        'part_unit_name',
        // D-1153: label formats and templates as records; a place type names its template and how many labels.
        // D-1159: a label carries its own size; the separate format records are gone.
        'template_key', 'template_width', 'template_height', 'template_roll', 'template_copies', 'template_layout',
        'type_label_template', 'type_label_copies',
        // D-1191: every print setting is the printer's — its queue, the roll it holds, whether it turns roll-wide labels, its
        // options, the options for a turned label, the CUPS name of each size, and where its lines start (D-1190).
        'printer_queue', 'printer_turns', 'printer_options', 'printer_turn_options', 'printer_sizes',
        'printer_offset', 'printer_line',
        // D-1192: the roll a printer holds, and a roll's width and the labels it allows.
        'printer_loaded_roll', 'roll_width', 'roll_labels',
        // D-1201: how a printer is set up and how a new label size gets onto it — his «als anleitung … beim drucker setup».
        'printer_setup',
        // D-1231: a printer can be switched off; it then leaves the label dialog. No value counts as on.
        'printer_active',
        // D-1234: whether CUPS may try a failed job again by itself; off unless set.
        'printer_retry',
        // D-1333: the seconds the print service waits after each job to this printer; empty is 0.
        'printer_pause',
        // D-1158: a place type's outer and inner size, and the three sides of a Dimension.
        'type_outer', 'type_inner', 'dimension_length', 'dimension_width', 'dimension_height',
        // D-1169: a place type chooses its fit calculation and its message.
        'type_fit_rule', 'type_fit_level',
        // D-1528 (W6), D-1544: what a place is for (on the place, not its type) — Lager, Wareneingang, Warenausgang, Test, Klärung.
        'place_function',
        // Stefan 07.12.2026 «Inventur-Flag an Platz»: the content of the place and below it is not counted yet.
        'location_inventory_open',
        // N5 (2.0, Idealbild, model act pending): the day a place was last counted, for rolling stocktaking.
        'location_counted_on',
        // B20 (2.0, model act pending): the category of a place type (Boxen, Regale, Fächer …), a choice list.
        'location_type_category',
        // D-1541: a test rule's position, node and filters; a filter's field, operator and value.
        'test_rule_position', 'test_rule_node', 'test_rule_filters', 'test_filter_kind', 'test_filter_field', 'test_filter_operator', 'test_filter_value',
        // D-1178: a material handled in packs — the pack's name, how many pieces it holds, and the pieces lost per cut.
        'lager_pack_name', 'lager_pack_content', 'lager_cut_loss',
        // D-1596: «Teilbar nach» — the material field that counts the parts; empty is «not splittable».
        'lager_split_by',
        // D-1328: what makes two strips the same kind, and how many poles a strip has.
        'connector_poles', 'connector_rows', 'connector_pitch', 'connector_orientation',
        // D-1303: the stage of a lot on the production's receipt line.
        'lot_stage',
        // D-1535 (P4): a strip's «Kontaktart» (D-1390); Rundkontakt is a value of its choice.
        'connector_contact',
        // D-1535 (P3): a lot of loose old rests of a strip counted in pins, which no cut plan takes from.
        'lot_loose_rests',
        // D-1381: a bought set — the set material's wanted content (material and quantity per line), and the set lot a lot came from.
        'lager_set_content', 'set_content_thing', 'set_content_quantity', 'lot_from_set',
        // Stage 2.0 item B1 (live act 895659): «Unterpositionen» of a purchase — material and quantity per line.
        'purchase_sub_lines', 'sub_line_thing', 'sub_line_count',
        // Stage 2.0 item B5 (live act 895659): a batch's material and expiry date, a lot's batch («Charge (Objekt)»).
        'batch_thing', 'batch_expiry', 'lot_batch',
        // D-1425: the calculation at the receipt of a completion.
        'transaction_calculation', 'calc_wage', 'calc_setup_hours', 'calc_setup_divisor', 'calc_minutes', 'calc_parts', 'calc_scrap',
        'calc_part_thing', 'calc_part_lot', 'calc_part_quantity', 'calc_part_price', 'calc_part_source', 'calc_scrap_thing', 'calc_scrap_quantity',
        // B25/N6 (2.0, model act pending): a lot's test protocols — date, result, finding, build order and the step results; a
        // step result's instruction, ok, measured value, unit and firmware; a test step's kind, target, tolerance and unit.
        'lot_protocols', 'protocol_date', 'protocol_result', 'protocol_note', 'protocol_order', 'protocol_steps',
        'step_instruction', 'step_ok', 'step_value', 'step_unit', 'step_firmware',
        'test_kind', 'test_target', 'test_tolerance', 'test_unit',
        // D-1624: the test time per board, added when the board passes its test.
        'calc_test_minutes',
        // D-1726: the solder joints per board and the flat consumables amount of the calculation.
        'calc_joints', 'calc_consumables',
        // Plan 2.0 N7: a material's sources («Quellen») and of a source its category, address, file, version and date of issue —
        // the conformity documents on the material page.
        'thing_documents', 'document_category', 'document_web', 'document_file', 'document_version', 'document_issued',
    ];

    private const VALUES = ['kind_receipt', 'kind_consumption', 'kind_count', 'source_manual', 'status_partial', 'status_received', 'location_default'];

    /** D-1001: draft and cancelled orders stand in no stage of the goods receipt cockpit. */
    private const OPTIONAL_VALUES = [
        'currency_default', 'status_draft', 'status_cancelled', 'status_ordered',
        // D-1038: «versendet» and «zugestellt», set by the stock process on the inbox's event.
        'status_shipped', 'status_delivered',
        'test_ok', 'test_partial', 'test_maintenance', 'test_defect', 'condition_new', 'condition_untested',
        // D-1039 «Umbuchung», D-1083 «Reservierung»: kinds of Vorgang.
        'kind_transfer', 'kind_reservation',
        // D-1091: a box moved with its content, no lot rebooked.
        'kind_relocation',
        // D-1260: the Vorgang «Verkauf», booked by the sales module.
        'kind_sale',
        // D-1297: the kind «Verlust/Schwund» under «Verbrauch», booked by the Ersatzversand (D-1168).
        'kind_loss',
        // D-1302: «Defekt/Ausschuss» under «Verbrauch», booked for scrap from a build.
        'kind_scrap',
        // 2.0 act 894660 (item 36): a receipt from taking a device apart.
        'kind_dismantle',
        // D-1330: «Projekt» under «Verbrauch», booked for what a build takes.
        'kind_build',
        // D-1303: the stages of a lot from production, in their order.
        ...self::STAGES,
        // D-1169: a place type's fit calculation and how loudly a misfit is said.
        'fit_volume', 'fit_sides', 'fit_none', 'level_info', 'level_warning', 'level_error',
        // D-1528 (W6), D-1544: the place functions, «Packplatz» too; «Test» and «Klärung» are read since D-1503.
        'function_storage', 'function_inbound', 'function_outbound', 'function_test', 'function_clarify', 'function_pack',
        // D-1721: «Verkauf» — a place reserved for selling; what comes in there is reserved for a sale.
        'function_sale',
        // N10 (2.0, value = model act): «Arbeitsplatz» — where a build order is worked on.
        'function_workplace',
        // Plan 2.0 B3 (value = model act): «Ressource» — a person, cart or terminal that carries what is taken until it is put down.
        'function_resource',
        // D-1541: the one operator of a test filter built so far, «gleich».
        'operator_equals',
        // D-1425: where a part's price came from, and the unit the calculation's times are kept in.
        'price_source_lot', 'price_source_last_purchase', 'unit_second',
        // D-1656: «Stück», the unit of a quantity whose material names no Lager unit.
        'unit_piece',
        // D-1535 (P4): «Rundkontakt» in «Kontaktarten».
        'contact_round',
        // B25 (2.0, model act pending): the kinds of a test step — ok/not ok, measuring point with tolerance, measured value, firmware.
        'test_kind_check', 'test_kind_point', 'test_kind_measure', 'test_kind_firmware',
        // Plan 2.0 N7: the source categories of the conformity documents.
        'document_ce', 'document_rohs', 'document_fcc',
    ];

    /**
     * The keys of a structure pasted before 0.2.0, when the Lager view was still a material of its own (D-967).
     * The ids stay the same: «Material» of a lot was retargeted to the thing, not replaced (D-995).
     */
    private const FORMER_KEYS = [
        'nodes'  => ['material' => 'lager', 'material_use' => 'lager_use'],
        'fields' => [
            'material_ref_record' => 'lager_thing', 'material_single' => 'lager_single', 'material_min' => 'lager_min',
            'material_use' => 'lager_use', 'material_location' => 'lager_location', 'lot_material' => 'lot_thing',
        ],
    ];

    /**
     * D-1097: the lists of positions that may be compositions — then the positions are parts of their head. Which kind a
     * list has is read from the model ({@see withComposed()}), never stored here, so the module works before and after the
     * switch. Field key → the key of the head node that declares it.
     */
    private const POSITION_LISTS = ['transaction_lines' => 'transaction', 'order_lines' => 'order'];

    /**
     * @param array<string, int>  $nodes
     * @param array<string, int>  $fields
     * @param array<string, int>  $values
     * @param array<string, true> $composed field keys of position lists that are compositions in the model
     * @param array<int, true>    $consumptionTree D-1297: «Verbrauch» and every kind below it, as the model said
     */
    private function __construct(
        private readonly array $nodes,
        private readonly array $fields,
        private readonly array $values,
        private readonly array $composed = [],
        private readonly array $consumptionTree = [],
    ) {
    }

    /** @param array<string, mixed> $raw The decoded JSON or the stored option. */
    public static function fromArray(array $raw): self
    {
        return new self(
            self::ids($raw, 'nodes', self::NODES, self::OPTIONAL_NODES),
            self::ids($raw, 'fields', self::FIELDS, self::OPTIONAL_FIELDS),
            self::ids($raw, 'values', self::VALUES, self::OPTIONAL_VALUES),
        );
    }

    /**
     * The stored ids, completed by the bundled ones (`structure-live.json`) where the stored structure is that one. A new release
     * then reads the ids it added without pasting the JSON again; a structure of another site stays as it is.
     *
     * «That one» is told by the ids both name: all the same, or — Prüftor 05.12. (Earth copy, 0 instead of 24 in the consistency
     * check) — at least {@see self::SAME_SITE_SHARED} shared and at most one in {@see self::SAME_SITE_RATIO} different: a copy of
     * the site whose few newest keys got other ids (a test run made them itself) is still the site. A key the stored structure
     * names keeps its own id; only keys it lacks come from the bundle.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $bundled
     * @return array<string, mixed>
     */
    public static function completed(array $stored, array $bundled): array
    {
        $shared = 0;
        $differ = 0;

        foreach (['nodes', 'fields', 'values'] as $group) {
            foreach (is_array($stored[$group] ?? null) ? $stored[$group] : [] as $key => $id) {
                if (isset($bundled[$group][$key])) {
                    ++$shared;
                    $differ += (int) $bundled[$group][$key] !== (int) $id ? 1 : 0;
                }
            }
        }

        $same = $shared > 0 && ($differ === 0 || ($shared >= self::SAME_SITE_SHARED && $differ * self::SAME_SITE_RATIO <= $shared));

        if (! $same) {
            return $stored;
        }

        foreach (['nodes', 'fields', 'values'] as $group) {
            $stored[$group] = (is_array($stored[$group] ?? null) ? $stored[$group] : []) + (is_array($bundled[$group] ?? null) ? $bundled[$group] : []);
        }

        return $stored;
    }

    /** {@see self::completed()}: shared ids from which a few different ones still mean the same site, and the share allowed. */
    private const SAME_SITE_SHARED = 20;
    private const SAME_SITE_RATIO  = 10;

    public function node(string $key): int
    {
        return $this->nodes[$key] ?? throw StockError::notConfigured('nodes.' . $key);
    }

    public function field(string $key): int
    {
        return $this->fields[$key] ?? throw StockError::notConfigured('fields.' . $key);
    }

    public function value(string $key): int
    {
        return $this->values[$key] ?? throw StockError::notConfigured('values.' . $key);
    }

    public function hasNode(string $key): bool
    {
        return isset($this->nodes[$key]);
    }

    /**
     * The field a lot's value per piece is written to — D-1627: «Wert eingegeben» where the model has it, since «Wert je Stück» is
     * then calculated (Einstandspreis of the purchase, otherwise the entered value) and a value written to it would be overwritten.
     */
    public function lotValueInput(): int
    {
        return $this->fields['lot_value_entered'] ?? $this->field('lot_value');
    }

    public function hasField(string $key): bool
    {
        return isset($this->fields[$key]);
    }

    public function hasValue(string $key): bool
    {
        return isset($this->values[$key]);
    }

    /**
     * The kinds of Vorgang that take goods out for a Bezug: «Verbrauch», and «Verkauf» where the model has it (D-1260).
     * They lower a reservation alike (D-1088) and are cancelled alike (D-1036).
     *
     * @return list<int>
     */
    public function consumptionKinds(): array
    {
        return array_values(array_unique(array_filter([$this->values['kind_consumption'] ?? null, ...array_keys($this->consumptionTree), $this->values['kind_sale'] ?? null])));
    }

    /**
     * The same ids, told which position lists the model holds as compositions (D-1097): their positions are written as
     * parts of the head, moved with `move_part` (D-1098) and go with the head (D-1099).
     *
     * @param list<string> $keys field keys, e.g. «order_lines»
     */
    public function withComposed(array $keys): self
    {
        return new self($this->nodes, $this->fields, $this->values, array_fill_keys(array_values(array_intersect(array_keys(self::POSITION_LISTS), $keys)), true), $this->consumptionTree);
    }

    /**
     * D-1297: the same ids, told which kinds stand below «Verbrauch» in the model — each of them is a consumption.
     *
     * @param list<int> $kinds the kinds below «Verbrauch», read once per request
     */
    public function withConsumptionTree(array $kinds): self
    {
        $tree = $this->hasValue('kind_consumption') ? [$this->value('kind_consumption') => true] : [];
        foreach ($kinds as $kind) {
            $tree[(int) $kind] = true;
        }

        return new self($this->nodes, $this->fields, $this->values, $this->composed, $tree);
    }

    /** D-1297: whether a Vorgang of this kind is a consumption — «Verbrauch» itself (as before) or a kind below it. */
    public function isConsumption(int $kind): bool
    {
        return $kind > 0 && ($kind === ($this->values['kind_consumption'] ?? 0) || isset($this->consumptionTree[$kind]));
    }

    /** Whether the positions of this list are parts of their head (D-1097), as the model said when it was read. */
    public function composes(string $key): bool
    {
        return isset($this->composed[$key]);
    }

    /** @return array<string, string> the position lists that may be compositions: field key → key of its head node */
    public static function positionLists(): array
    {
        return self::POSITION_LISTS;
    }

    /** @return array{nodes: array<string, int>, fields: array<string, int>, values: array<string, int>} */
    public function toArray(): array
    {
        return ['nodes' => $this->nodes, 'fields' => $this->fields, 'values' => $this->values];
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string>         $required
     * @param list<string>         $optional
     * @return array<string, int>
     */
    private static function ids(array $raw, string $group, array $required, array $optional): array
    {
        $given = is_array($raw[$group] ?? null) ? $raw[$group] : [];
        $ids   = [];

        foreach (self::FORMER_KEYS[$group] ?? [] as $former => $key) {
            $given[$key] ??= $given[$former] ?? null;
        }

        foreach ([...$required, ...$optional] as $key) {
            $id = filter_var($given[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

            if ($id !== false) {
                $ids[$key] = $id;
            } elseif (in_array($key, $required, true)) {
                throw StockError::notConfigured($group . '.' . $key);
            }
        }

        return $ids;
    }
}
