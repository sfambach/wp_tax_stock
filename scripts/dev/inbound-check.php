<?php declare(strict_types=1);

/**
 * The goods receipt cockpit end to end against a local WordPress (D-1001): stages from what the inbox wrote, the buttons.
 *
 *     php scripts/dev/inbound-check.php [path/to/wordpress]
 *
 * Builds orders with the fields the modeller's import targets name, points both options at them, fakes the DHL module's
 * filter, renders the page and presses its buttons through the service. The modeller's no-write bracket undoes it all.
 *
 * D-1097: runs twice, with «Positionen» of Vorgänge and Bestellungen as aggregation and, switched with `set_kind` after the
 * records are written, as composition — then «Zurück» from «Eingebucht» lets the cascade take the lines (D-1099) and is
 * refused while another record points at one. TAXMOD_STOCK_KIND=aggregation|composition runs one of them.
 */

$kind = getenv('TAXMOD_STOCK_KIND') ?: '';

if ($kind === '') {
    $rot = 0;

    foreach (['aggregation', 'composition'] as $each) {
        echo "«Positionen» as {$each}:\n";
        passthru('TAXMOD_STOCK_KIND=' . $each . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . implode(' ', array_map('escapeshellarg', array_slice($argv, 1))), $code);
        $rot += $code === 0 ? 0 : 1;
    }

    exit($rot === 0 ? 0 : 1);
}

if (! in_array($kind, ['aggregation', 'composition'], true)) {
    echo "TAXMOD_STOCK_KIND is aggregation or composition\n";
    exit(1);
}

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';

// Prüftor 01.12.: on a fresh test WordPress the page's REST set-up created the modeller's print job table inside the bracket,
// and a CREATE TABLE commits it — 30 fields of the run stayed. The table is made here, before the bracket opens.
if (class_exists(\Taxmod\WordPress\Printing\PrintJobSchema::class)) {
    \Taxmod\WordPress\Printing\PrintJobSchema::upgrade();
}

require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InboundStage;
use TaxmodStock\Core\StockError;
use Taxmod\WordPress\Printing\PrintService;
use TaxmodStock\WordPress\Admin\InboundPage;
use TaxmodStock\WordPress\Admin\PurchasePage;
use TaxmodStock\WordPress\Admin\SettingsPage;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\Admin\Messages;
use TaxmodStock\WordPress\InboundService;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

[$text, $bool, $date, $money] = [1175, 1179, 1183, 4232];
$field = static fn (string $ref, int|string $node, string $name, int|string $target, string $kind, string $mult): array
    => ['op' => 'add_field', 'ref' => $ref, 'node' => $node, 'name' => $name, 'target' => $target, 'kind' => $kind, 'multiplicity' => $mult];
$order = static fn (string $ref, string $label, array $values): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => '@ord'],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => ['@label' => $label] + $values],
];

// Prüftor 2026-11-19: the run left its nodes behind on another database. A second connection sees only what is committed, so it
// counts the run's own names before and after: more after means something in the run committed the bracket (a DDL, a COMMIT).
$draussen = static function (): int {
    global $wpdb;
    $zweite = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $zahl   = (int) $zweite->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_nodes_named WHERE name IN ('__Stock', '__Grafikkarten', '__Kabel')");
    $zweite->close();

    return $zahl;
};
$vorher = $draussen();

$aufbau = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'stock', 'name' => '__Stock', 'parent' => 402],
    $field('label', 402, 'Bezeichnung', $text, 'composition', '0..1'),
    $field('bilder', 402, '__Bilder', $text, 'composition', '0..*'),
    ['op' => 'create_node', 'ref' => 'mat', 'name' => 'Lager', 'parent' => '@stock'],
    ['op' => 'create_node', 'ref' => 'lot', 'name' => 'Bestandsposten', 'parent' => '@stock'],
    ['op' => 'create_node', 'ref' => 'vg', 'name' => 'Vorgänge', 'parent' => '@stock'],
    ['op' => 'create_node', 'ref' => 'vp', 'name' => 'Vorgänge Pos', 'parent' => '@stock'],
    ['op' => 'create_node', 'ref' => 'lo', 'name' => 'Lagerorte', 'parent' => '@stock'],
    ['op' => 'create_node', 'ref' => 'ord', 'name' => 'Bestellungen', 'parent' => '@stock'],
    ['op' => 'create_node', 'ref' => 'pur', 'name' => 'Käufe', 'parent' => '@stock'],
    ['op' => 'create_node', 'ref' => 'stat', 'name' => '__Bestellstatus', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 's_entw', 'name' => 'Entwurf', 'parent' => '@stat'],
    ['op' => 'create_node', 'ref' => 's_teil', 'name' => 'teilweise eingegangen', 'parent' => '@stat'],
    ['op' => 'create_node', 'ref' => 's_ganz', 'name' => 'eingegangen', 'parent' => '@stat'],
    $field('l_mat', '@lot', 'Material', 402, 'aggregation', '1..1'),
    $field('l_kauf', '@lot', 'Kauf', '@pur', 'aggregation', '0..1'),
    $field('o_stat', '@ord', 'Status', '@stat', 'aggregation', '0..1'),
    $field('o_pos', '@ord', 'Positionen', '@pur', 'aggregation', '0..*'),
    $field('o_best', '@ord', 'Bestellt am', $date, 'composition', '0..1'),
    $field('o_ein', '@ord', 'Eingegangen am', $date, 'composition', '0..1'),
    $field('o_sn', '@ord', 'Sendungsnummer', $text, 'composition', '0..*'),
    $field('o_plat', '@ord', 'Plattform', $text, 'composition', '0..1'),
    $field('o_hand', '@ord', 'Händler', $text, 'composition', '0..1'),
    $field('o_nr', '@ord', 'Bestellnummer', $text, 'composition', '0..1'),
    $field('k_offen', '@pur', 'Noch nicht näher bestimmt', $bool, 'composition', '1..1'),
    // D-1009: a receipt Vorgang as the Lager writes it, so «Zurück» from «Eingebucht» has something to take back.
    ['op' => 'create_node', 'ref' => 'art', 'name' => '__Vorgangsart', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'a_we', 'name' => 'Wareneingang', 'parent' => '@art'],
    $field('v_art', '@vg', 'Art', '@art', 'aggregation', '0..1'),
    $field('v_best', '@vg', 'Bestellung', '@ord', 'aggregation', '0..1'),
    $field('v_pos', '@vg', 'Positionen', '@vp', 'aggregation', '0..*'),
    // D-1639: the day of a receipt Vorgang, read only by the archive guard below.
    $field('v_dat', '@vg', 'Datum', $date, 'composition', '0..1'),
    // W1-01: the Storno of a receipt is a Vorgang the Lager writes whole — with its day and «Quelle: manuell».
    ['op' => 'create_node', 'ref' => 'quelle', 'name' => '__Vorgangsquelle', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'q_man', 'name' => 'manuell', 'parent' => '@quelle'],
    $field('v_quelle', '@vg', 'Quelle', '@quelle', 'aggregation', '0..1'),
    // D-1002: a group that is tested, two used lots in it and a new one, each with a rest.
    ['op' => 'create_node', 'ref' => 'gk', 'name' => '__Grafikkarten', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'zust', 'name' => '__Zustaende', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'z_neu', 'name' => 'neu', 'parent' => '@zust'],
    ['op' => 'create_node', 'ref' => 'z_unget', 'name' => 'ungetestet', 'parent' => '@zust'],
    ['op' => 'create_node', 'ref' => 't_ok', 'name' => 'funktioniert', 'parent' => '@zust'],
    ['op' => 'create_node', 'ref' => 't_teil', 'name' => 'teilweise OK', 'parent' => '@zust'],
    ['op' => 'create_node', 'ref' => 't_wart', 'name' => 'Wartung nötig', 'parent' => '@zust'],
    ['op' => 'create_node', 'ref' => 't_def', 'name' => 'defekt', 'parent' => '@zust'],
    $field('l_tdat', '@lot', 'Getestet am', $date, 'composition', '0..1'),
    $field('l_tbef', '@lot', 'Testbefund', $text, 'composition', '0..1'),
    $field('l_zust', '@lot', 'Zustand', '@zust', 'aggregation', '0..1'),
    $field('l_dat', '@lot', 'Eingegangen am', $date, 'composition', '0..1'),
    $field('p_lot', '@vp', 'Bestandsposten', '@lot', 'aggregation', '1..1'),
    $field('p_menge', '@vp', 'Menge', 1173, 'composition', '1..1'),
    // D-1099: a record outside the receipt that points at one of its lines.
    $field('p_storno', '@vp', 'Storno von', '@vp', 'aggregation', '0..1'),
    ['op' => 'create_record', 'ref' => 'et4000', 'node' => '@gk'],
    ['op' => 'set_values', 'record' => '@et4000', 'values' => ['@label' => 'ET4000']],
    ['op' => 'create_record', 'ref' => 'lotA', 'node' => '@lot'],
    ['op' => 'set_values', 'record' => '@lotA', 'values' => ['@l_mat' => '@et4000', '@l_dat' => '2026-10-27', '@l_zust' => '@z_unget']],
    ['op' => 'create_record', 'ref' => 'lotN', 'node' => '@lot'],
    ['op' => 'create_record', 'ref' => 'kauf5', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kauf5', 'values' => ['@label' => 'Ladegerät']],
    ['op' => 'set_values', 'record' => '@lotN', 'values' => ['@l_mat' => '@et4000', '@l_dat' => '2026-10-27', '@l_zust' => '@z_neu', '@l_kauf' => '@kauf5']],
    ['op' => 'create_record', 'ref' => 'posA', 'node' => '@vp'],
    ['op' => 'set_values', 'record' => '@posA', 'values' => ['@p_lot' => '@lotA', '@p_menge' => '1']],
    ['op' => 'create_record', 'ref' => 'posN', 'node' => '@vp'],
    ['op' => 'set_values', 'record' => '@posN', 'values' => ['@p_lot' => '@lotN', '@p_menge' => '1']],
    ['op' => 'create_record', 'ref' => 'kauf', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kauf', 'values' => ['@label' => 'ISA FDC', '@k_offen' => '1']],
    ...$order('o1', 'Bestellt', ['@o_best' => '2026-10-01', '@o_plat' => 'eBay', '@o_hand' => 'retro-shop', '@o_nr' => '12-345']),
    // INF-116: a purchase that says more than its name — description and article number, shown before it arrives.
    $field('k_desc', '@pur', 'Beschreibung', $text, 'composition', '0..1'),
    $field('k_nr', '@pur', 'Artikelnummer', $text, 'composition', '0..1'),
    ['op' => 'create_record', 'ref' => 'kaufE', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kaufE', 'values' => ['@label' => 'Edge Card Connector S...', '@k_desc' => 'Variante: Right Angle, 62P', '@k_nr' => '1005003647067417']],
    // D-1249: a firm with its link templates, named by the order's «Plattform».
    // D-1487: firms are records of the model, as «Organisation» on fambach.net — a field pointing at them holds records.
    ['op' => 'create_node', 'ref' => 'firm', 'name' => '__Firmen', 'parent' => 402],
    $field('f_name', '@firm', 'Name', $text, 'composition', '0..1'),
    $field('f_ol', '@firm', 'Bestell-Link', $text, 'composition', '0..1'),
    $field('f_pl', '@firm', 'Produkt-Link', $text, 'composition', '0..1'),
    ['op' => 'create_record', 'ref' => 'ali', 'node' => '@firm'],
    ['op' => 'set_values', 'record' => '@ali', 'values' => ['@f_name' => '__Ali', '@f_ol' => 'https://shop.test/order?id={nr}', '@f_pl' => 'https://shop.test/item/{nr}.html']],
    ...$order('o2', 'Unterwegs', ['@o_best' => '2026-10-20', '@o_plat' => '__ali', '@o_nr' => '8199', '@o_sn' => ['values' => ['00340434AA']], '@o_pos' => ['values' => ['@kaufE']]]),
    ...$order('o3', 'DHL zugestellt', ['@o_sn' => ['values' => ['00340434BB']]]),
    ...$order('o4', 'Per Mail zugestellt', ['@o_ein' => '2026-10-25', '@o_pos' => ['values' => ['@kauf']]]),
    ...$order('o5', 'Eingebucht', ['@o_stat' => '@s_ganz', '@o_pos' => ['values' => ['@kauf5']]]),
    ...$order('o6', 'Entwurf', ['@o_stat' => '@s_entw']),
    ...$order('o7', 'Amazon-Historie 2004', ['@o_best' => '2004-05-01']),
    ['op' => 'create_record', 'ref' => 'kauf8', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kauf8', 'values' => ['@label' => 'Netzteil']],
    ...$order('o8', 'Zum Zurückbuchen', ['@o_ein' => '2026-10-26', '@o_stat' => '@s_ganz', '@o_pos' => ['values' => ['@kauf8']]]),
    ['op' => 'create_record', 'ref' => 'lot8', 'node' => '@lot'],
    ['op' => 'set_values', 'record' => '@lot8', 'values' => ['@l_mat' => '@et4000', '@l_dat' => '2026-10-28', '@l_zust' => '@z_neu', '@l_kauf' => '@kauf8']],
    ['op' => 'create_record', 'ref' => 'pos8', 'node' => '@vp'],
    ['op' => 'set_values', 'record' => '@pos8', 'values' => ['@p_lot' => '@lot8', '@p_menge' => '1']],
    ['op' => 'create_record', 'ref' => 'vg8', 'node' => '@vg'],
    ['op' => 'set_values', 'record' => '@vg8', 'values' => ['@v_art' => '@a_we', '@v_best' => '@o8', '@v_pos' => ['values' => ['@pos8']]]],
    // D-1639: a history order fully booked, its receipt Vorgang dated by the guard.
    ['op' => 'create_record', 'ref' => 'kauf11', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kauf11', 'values' => ['@label' => 'Hebelklemme']],
    ...$order('o11', 'Historie heute eingebucht', ['@o_best' => '2019-10-22', '@o_ein' => '2019-10-22', '@o_stat' => '@s_ganz', '@o_pos' => ['values' => ['@kauf11']]]),
    ['op' => 'create_record', 'ref' => 'lot11', 'node' => '@lot'],
    ['op' => 'set_values', 'record' => '@lot11', 'values' => ['@l_mat' => '@et4000', '@l_dat' => '2019-10-22', '@l_zust' => '@z_neu', '@l_kauf' => '@kauf11']],
    ['op' => 'create_record', 'ref' => 'pos11', 'node' => '@vp'],
    ['op' => 'set_values', 'record' => '@pos11', 'values' => ['@p_lot' => '@lot11', '@p_menge' => '12']],
    ['op' => 'create_record', 'ref' => 'vg11', 'node' => '@vg'],
    ['op' => 'set_values', 'record' => '@vg11', 'values' => ['@v_art' => '@a_we', '@v_best' => '@o11', '@v_pos' => ['values' => ['@pos11']]]],
    // D-1111: an arrived order with a used purchase from the tested group and one from an untested group, two places.
    $field('k_mod', '@pur', 'Modell', 402, 'aggregation', '0..1'),
    ['op' => 'create_node', 'ref' => 'misc', 'name' => '__Kabel', 'parent' => 402],
    ['op' => 'create_record', 'ref' => 'kabel', 'node' => '@misc'],
    ['op' => 'set_values', 'record' => '@kabel', 'values' => ['@label' => 'IDE-Kabel']],
    ['op' => 'create_record', 'ref' => 'ortTest', 'node' => '@lo'],
    ['op' => 'set_values', 'record' => '@ortTest', 'values' => ['@label' => '__Test']],
    ['op' => 'create_record', 'ref' => 'ortRegal', 'node' => '@lo'],
    ['op' => 'set_values', 'record' => '@ortRegal', 'values' => ['@label' => '__Regal']],
    ['op' => 'create_record', 'ref' => 'kaufT', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kaufT', 'values' => ['@label' => 'IDE-SATA-Adapterkarte', '@k_mod' => '@et4000']],
    ['op' => 'create_record', 'ref' => 'kaufU', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kaufU', 'values' => ['@label' => 'Kabel', '@k_mod' => '@kabel']],
    ...$order('o9', 'Einlagern mit Test', ['@o_ein' => '2026-11-03', '@o_pos' => ['values' => ['@kaufT', '@kaufU']]]),
    // D-1411: each purchase its own «Angekommen am»; an order on its way whose purchases come one by one.
    $field('k_ank', '@pur', 'Angekommen am', $date, 'composition', '0..1'),
    ['op' => 'create_record', 'ref' => 'kaufP1', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kaufP1', 'values' => ['@label' => 'HDMI-Adapter', '@k_mod' => '@kabel']],
    ['op' => 'create_record', 'ref' => 'kaufP2', 'node' => '@pur'],
    ['op' => 'set_values', 'record' => '@kaufP2', 'values' => ['@label' => 'OLED-Anzeige', '@k_mod' => '@et4000']],
    ...$order('o10', 'Teillieferung', ['@o_best' => '2026-11-13', '@o_sn' => ['values' => ['00340434DD']], '@o_pos' => ['values' => ['@kaufP1', '@kaufP2']]]),
]]);

if (is_wp_error($aufbau)) {
    echo 'setup: ', $aufbau->get_error_message(), "\n";
    exit(1);
}

$r = $aufbau['refs'];

// D-1097: the switch as it will be made live — the records stand, only the kind of the two lists changes (D-587).
if ($kind === 'composition') {
    $wechsel = wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'set_kind', 'node' => $r['vg'], 'field' => $r['v_pos'], 'kind' => 'composition'],
        ['op' => 'set_kind', 'node' => $r['ord'], 'field' => $r['o_pos'], 'kind' => 'composition'],
    ]]);

    if (is_wp_error($wechsel)) {
        echo 'set_kind: ', $wechsel->get_error_message(), "\n";
        exit(1);
    }
}

// Only what the cockpit reads; the rest of the structure is required by the reader and points at unused fields.
update_option(StockService::OPTION, [
    'nodes'  => ['lager' => $r['mat'], 'lot' => $r['lot'], 'transaction' => $r['vg'], 'line' => $r['vp'], 'location' => $r['lo'], 'order' => $r['ord'], 'purchase' => $r['pur'], 'money' => $money, 'firm' => $r['firm']],
    'fields' => array_fill_keys(['lager_thing', 'lager_single', 'lager_min', 'lot_location', 'lot_value', 'line_counted', 'purchase_quantity',
        'purchase_landed_price', 'purchase_unit_price'], 1) + [
        'lot_date' => $r['l_dat'], 'line_lot' => $r['p_lot'], 'line_quantity' => $r['p_menge'],
        // W1-01: «Zurück» from «Eingebucht» is a Storno, its lines name the line they cancel.
        'line_reverses' => $r['p_storno'], 'transaction_date' => $r['v_dat'], 'transaction_source' => $r['v_quelle'],
        'transaction_kind' => $r['v_art'], 'transaction_order' => $r['v_best'], 'transaction_lines' => $r['v_pos'],
        'lot_tested_on' => $r['l_tdat'], 'lot_test_note' => $r['l_tbef'], 'lot_condition' => $r['l_zust'],
        'label' => $r['label'], 'images' => $r['bilder'], 'lot_thing' => $r['l_mat'], 'lot_purchase' => $r['l_kauf'], 'order_status' => $r['o_stat'], 'order_lines' => $r['o_pos'],
        'purchase_undetermined' => $r['k_offen'], 'purchase_model' => $r['k_mod'], 'money_amount' => 4234, 'money_unit' => 4236,
        'description' => $r['k_desc'], 'purchase_number' => $r['k_nr'], 'purchase_arrived_on' => $r['k_ank'],
        'firm_name' => $r['f_name'], 'firm_order_link' => $r['f_ol'], 'firm_product_link' => $r['f_pl'],
        // D-1487: set on fambach.net to the import's «Plattform» (measured 2026-11-19).
        'order_platform' => $r['o_plat'],
    ],
    'values' => ['kind_receipt' => $r['a_we'], 'kind_consumption' => 1, 'kind_count' => 1, 'source_manual' => $r['q_man'], 'location_default' => $r['ortRegal'],
        'status_partial' => $r['s_teil'], 'status_received' => $r['s_ganz'], 'status_draft' => $r['s_entw'],
        'test_ok' => $r['t_ok'], 'test_partial' => $r['t_teil'], 'test_maintenance' => $r['t_wart'], 'test_defect' => $r['t_def'], 'condition_new' => $r['z_neu'], 'condition_untested' => $r['z_unget']],
]);
update_option('taxmod_import_targets', ['order_fields' => [
    'ordered_at' => $r['o_best'], 'received_at' => $r['o_ein'], 'tracking' => $r['o_sn'],
    'platform' => $r['o_plat'], 'merchant' => $r['o_hand'], 'order_number' => $r['o_nr'],
]]);

// The DHL module's filter: its last answer, and a count of the calls that asked DHL.
$asked = 0;
add_filter(InboundService::DHL_FILTER, static function (mixed $previous, string $number, string $mode = 'stored') use (&$asked): ?array {
    $asked += $mode === 'refresh' ? 1 : 0;

    return match ($number) {
        '00340434AA' => ['tracking_number' => $number, 'stage' => 'shipped', 'events' => [['at' => '2026-10-21T10:00', 'description' => 'Im Paketzentrum bearbeitet', 'place' => 'Köln']]],
        '00340434BB' => ['tracking_number' => $number, 'stage' => 'delivered', 'events' => []],
        default      => null,
    };
}, 10, 3);

// D-1132: the GLS module's filter, asked when DHL has no answer.
$askedGls = 0;
add_filter(InboundService::GLS_FILTER, static function (mixed $previous, string $number, string $mode = 'stored') use (&$askedGls): ?array {
    $askedGls += $mode === 'refresh' ? 1 : 0;

    return $number === 'ZQ123GLS' ? ['tracking_number' => $number, 'stage' => 'delivered', 'events' => [['at' => '2026-10-22T09:00', 'description' => 'Zugestellt im Paketshop', 'place' => 'Bonn']]] : null;
}, 10, 3);

$s      = (new StockService())->structure();
$orders = (new InboundService())->orders();
$stage  = static fn (string $ref): InboundStage => $orders[$r[$ref]]->stage($s);
$pruefe($stage('o1') === InboundStage::Ordered, 'an order without tracking number is «Bestellt»');
$pruefe($stage('o2') === InboundStage::Shipped, 'a tracking number makes it «Versendet»');
$pruefe($stage('o3') === InboundStage::Arrived, 'DHL «delivered» makes it «Angekommen»');
$pruefe($stage('o4') === InboundStage::Arrived, '«Eingegangen am» from a delivery mail makes it «Angekommen»');
$pruefe($stage('o5') === InboundStage::Booked, 'status «eingegangen» is «Eingebucht»');
$pruefe($stage('o6') === InboundStage::None, 'a draft stands in no stage');
$pruefe($orders[$r['o1']]->overdue($s, '2026-10-28'), 'ordered four weeks ago without a number is overdue');

// BAU-4 (Stefan 17.12., bugfixes before 1.0). Private parts reached by reflection, the page's own words checked as drawn.
$privat = static function (object $on, string $method, mixed ...$args): mixed {
    $m = new ReflectionMethod($on, $method);
    $m->setAccessible(true);

    return $m->invoke($on, ...$args);
};
$hinweis = static function (): string {
    $n = get_transient(StockPage::NOTICE . get_current_user_id());
    delete_transient(StockPage::NOTICE . get_current_user_id());

    return is_array($n) ? $n['type'] . ': ' . $n['text'] : '';
};

// F32 «Rückfrage von Mouser … mit 'nem Ausrufezeichen bei 'ner Bestellung»: an open shop question of the order's number marks it.
$fragen = [];
add_filter('taxmod_inbox_questions', static function () use (&$fragen): array { return $fragen; }, 99, 2);
$pruefe($privat(new InboundPage(), 'questionMark', $r['o1']) === '', 'F32: no open shop question, no «!»');
$fragen = ['12-345' => [['id' => 7, 'platform' => 'Mouser', 'received' => '2026-12-16']]];
$zeichen = (string) $privat(new InboundPage(), 'questionMark', $r['o1']);
$pruefe(str_contains($zeichen, '>!') && str_contains($zeichen, 'page=taxmod-inbox') && str_contains($zeichen, 'Mouser'), 'F32: an open shop question of the order\'s number shows «!» linked to the inbox, naming the shop');
$pruefe($privat(new InboundPage(), 'questionMark', $r['o2']) === '', 'F32: another order\'s question marks nothing here');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'ordered'];
$seite = (new InboundPage())->render();
$pruefe(str_contains($seite, 'page=taxmod-inbox'), 'F32: the «!» stands at the order in the list «Bestellt» too, not only in its cell on «Angekommen»');
$fragen = [];

// Stefan 2026-12-26: an open later payment marks the order too, with its own title; an older modeller sends no kind.
$fragen = ['12-345' => [['id' => 8, 'platform' => 'JLCPCB', 'received' => '2026-12-23', 'kind' => 'surcharge']]];
$zeichen = (string) $privat(new InboundPage(), 'questionMark', $r['o1']);
// Language-neutral: the page may already speak German here (the render before switches to the user's locale).
$nachTitel = esc_attr(sprintf(__('Later payment to %1$s (%2$s) waits in the inbox. Take it there so it counts in the order.', 'taxmod-stock'), 'JLCPCB', \Taxmod\WordPress\Admin\ListPage::date('2026-12-23')));
$pruefe(str_contains($zeichen, '>!') && str_contains($zeichen, $nachTitel), 'an open later payment marks the order with «!» and the later-payment title');
$fragen = ['12-345' => [['id' => 7, 'platform' => 'Mouser', 'received' => '2026-12-16']]];
$frageTitel = esc_attr(sprintf(__('%1$s asked something (mail of %2$s); it waits in the inbox. Discard it there once answered.', 'taxmod-stock'), 'Mouser', \Taxmod\WordPress\Admin\ListPage::date('2026-12-16')));
$pruefe(str_contains((string) $privat(new InboundPage(), 'questionMark', $r['o1']), $frageTitel), 'without a kind (older modeller) the question title stays');
$fragen = [];

// Stefan 2026-12-26 «dass der Request dafür irgendwo erscheint»: the order page lists the shop's questions, whatever became of them.
$gefragt = [];
add_filter('taxmod_order_questions', static function () use (&$gefragt): array { return $gefragt; }, 99, 2);
$pruefe($privat(new PurchasePage(), 'questions', '12-345') === '', 'no question from the filter: the order page shows none');
$gefragt = [['day' => '2026-12-05', 'total' => '7.94', 'currency' => 'USD', 'status' => 'imported'], ['day' => '2026-12-23', 'total' => '', 'currency' => '', 'status' => 'open']];
$liste = (string) $privat(new PurchasePage(), 'questions', '12-345');
[$abgelegt, $offen] = array_pad(explode('<br>', $liste), 2, '');
$pruefe(! str_contains($abgelegt, '<a') && str_contains($abgelegt, '7,94') && $abgelegt !== '', 'a filed question is plain text with its amount');
$pruefe(str_contains($offen, '<a') && str_contains($offen, 'page=taxmod-inbox'), 'an open question links to the inbox');
$gefragt = [['day' => '2026-12-05', 'total' => '', 'currency' => '', 'status' => 'discarded', 'reopen' => 'https://example.test/wp-admin/admin-post.php?action=taxmod_inbox_reopen&row=9']];
$pruefe(str_contains((string) $privat(new PurchasePage(), 'questions', '12-345'), 'action=taxmod_inbox_reopen'), 'a discarded question has its way back at the order (D-1611)');
$pruefe($privat(new PurchasePage(), 'questions', '') === '', 'an order without number asks nothing');
$gefragt = [];

// F33 «ein Häkchen setzen, Etikett drucken»: the tick only with a print service, off unless ticked; ticked, the new lots go out.
$druckdienst = get_option(PrintService::OPTION, []);
update_option(PrintService::OPTION, [], false);
$pruefe($privat(new StockPage(), 'printTick', 'f1') === '', 'F33: without a print service the booking dialog has no tick');
set_transient(StockPage::NOTICE . get_current_user_id(), ['type' => 'success', 'text' => 'Booked.'], 60);
$privat(new StockPage(new StockService()), 'printReceivedLabels', [$r['kauf8']]);
$pruefe(str_starts_with($gesagt = $hinweis(), 'warning: Booked. ') && strlen($gesagt) > 17, 'F33: without a print service the booking\'s notice stays and says no label was printed (' . $gesagt . ')');
PrintService::addService('__bau4');
$haken = (string) $privat(new StockPage(), 'printTick', 'f1');
$pruefe(str_contains($haken, 'name="print_labels"') && str_contains($haken, 'form="f1"') && ! str_contains($haken, 'checked'), 'F33: with a print service the tick «Etikett drucken» joins the booking form, off unless ticked');
$gerendert = null;
add_filter('taxmod_label_render', static function (mixed $answer, array $labels) use (&$gerendert): array {
    $gerendert = $labels;

    return ['labels' => count($labels)];
}, 1, 2);
$privat(new StockPage(new StockService()), 'printReceivedLabels', [$r['kauf8'], $r['kauf11']]);
$gesagt = $hinweis();
$regeln = array_filter([$r['lot8'], $r['lot11']], static fn (int $lot): bool => (new StockService())->labelRule('lot', (int) $r['et4000'], 0, $lot) !== null);
$pruefe($regeln === [] ? $gerendert === null && str_contains($gesagt, '2') : array_column((array) $gerendert, 'code') === array_map(static fn (int $l): string => 'P-' . $l, array_values($regeln)),
    'F33: the lots of the booked order items go out as P-<lot> by their print rule; those without one are counted (' . $gesagt . ')');
update_option(PrintService::OPTION, $druckdienst, false);

// F34 (design night check 18.12.): every settings section, «Purchasing» too, through the one section() helper.
$pruefe($privat(new SettingsPage(), 'section', 'Purchasing', 'taxmod_stock_standard_shops_sent', '<p>x</p>') === '<h2>Purchasing</h2><input type="hidden" name="taxmod_stock_standard_shops_sent" value="1"><p>x</p>'
    && substr_count($quelle0 = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/SettingsPage.php'), '<h2>') === 0 && substr_count($quelle0, 'Screen::title(') === 1
    // Stefan 28.12.2026 (Prozesse): the demand's archive is a section of its own on Einkauf — six.
    && substr_count($quelle0, 'self::section(') === 6, 'F34: the six settings sections draw heading and sent marker through section(), none by hand');

$_GET = ['page' => InboundPage::PAGE, 'tab' => 'ordered'];
$html = (new InboundPage())->render();
$pruefe(! str_contains($html, 'Amazon-Historie 2004'), 'an order from before the start day is not «Bestellt»');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'archived'];
$pruefe(str_contains((new InboundPage())->render(), 'Amazon-Historie 2004'), 'it stands under «Archiviert»');
// D-1357, his report 2026-11-14 «im Archiv funktioniert der Filter nicht»: the page's search knows «*» like every list.
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'archived', 's' => 'amaz*2004'];
$pruefe(str_contains((new InboundPage())->render(), 'Amazon-Historie 2004'), 'D-1357: the search «amaz*2004» finds the archived order');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'archived', 's' => '2004*amaz'];
$pruefe(! str_contains((new InboundPage())->render(), 'Amazon-Historie 2004'), 'D-1357: «*» keeps the order of the pieces');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'all'];
$pruefe(! str_contains((new InboundPage())->render(), 'Amazon-Historie 2004'), '«Alle» shows what is not archived');
$pruefe(str_contains($bar = (new InboundPage())->render(), 'taxmod-step') && ! str_contains($bar, 'taxmod-steps-all'), 'His word 2026-11-09: the stages are arrows, «Alle» is no arrow any more');

// D-1375, his wish 2026-11-15: a unit price far above the last purchase is marked at goods-in; the share is a Lager setting.
$quelle = static fn (string $file): string => (string) file_get_contents(dirname(__DIR__, 2) . '/src/' . $file);
// D-1400 (his word 2026-11-16 «eine bitte nur mit beiden funktionen»): before arrival the warning stands in the one table.
$pruefe(str_contains($quelle('WordPress/Admin/InboundPage.php'), '$this->inbound->priceWarnings($ids)') && str_contains($quelle('WordPress/Admin/InboundPage.php'), 'self::priceWarning($warned[$purchase] ?? null)')
    // Stefan 10.12.: the receipt rows draw every comparison, the warning hidden below the share, so typing the quantity shows it again.
    && str_contains($quelle('WordPress/Admin/StockPage.php'), 'self::priceLive($purchase, $compared, $limit, InboundPage::priceWarning($compared, abs($compared[\'percent\']) <= $limit))')
    && str_contains($quelle('WordPress/Admin/StockPage.php'), '$inbound->priceComparisons(array_keys($plan))'), 'D-1375: the purchases of an order carry the price warning beside their unit price');
$pruefe(str_contains($quelle('WordPress/Admin/SettingsPage.php'), 'taxmod_stock_price_warn_percent') && str_contains($quelle('WordPress/Admin/SettingsPage.php'), 'StockService::PRICE_WARN_PERCENT'), 'D-1375: the share is set and saved in the Lager settings');
delete_option(StockService::PRICE_WARN_PERCENT);
// His choice 2026-12-03 «50 % nach oben und unten»: the default moved from 20 to 50.
$pruefe((new StockService())->priceWarnPercent() === 50, 'D-1375: 50 % unless changed');
// His choice 2026-12-03: both bookings of a purchase wait for «Preis stimmt» when its price is warned of.
$lager = $quelle('WordPress/Admin/StockPage.php');
// Stefan 22.12. (error log of a bulk action): «Put away ticked» leaves a warned row out and names it, the rest goes in; one row alone
// and a put-away with nothing else ticked are still refused.
$pruefe(substr_count($lager, '$this->requirePriceConfirmed(') === 1 && str_contains($lager, '$this->priceLeftOut = $this->unconfirmedPrices(array_keys($choices));')
    && str_contains($lager, 'throw StockError::priceUnconfirmed($this->priceLeftOut);') && str_contains($lager, "'price_ok['") && str_contains($quelle('WordPress/Admin/Messages.php'), "'price_unconfirmed'"),
    'D-1375: «Einbuchen» and «Einlagern» refuse a warned price until «Preis stimmt» is ticked');
$pruefe(str_contains($lager, 'Notice::report(') && str_contains($quelle('WordPress/Admin/Notice.php'), 'ListPage::reportDialog('),
    'Stefan 22.12.: rows «Put away ticked» left behind are shown in the error log with link and reason');
$pruefe((new InboundService())->priceWarnings(array_values(array_map('intval', (new StockService())->table('purchase')->ids()))) === [], 'D-1375: without unit prices nothing warns, and nothing breaks');

// His word 2026-11-05: no rows to open any more — a click on an order opens its own view with its purchases.
$details = static function (string $tab): string {
    $html = '';

    foreach (array_keys((new InboundService())->orders()) as $id) {
        $_GET = ['page' => InboundPage::PAGE, 'tab' => $tab, 'order' => $id];
        $html .= (new InboundPage())->render();
    }

    $_GET = ['page' => InboundPage::PAGE, 'tab' => $tab];

    return $html;
};
// Stefan 30.12.2026 (card «Ja, je Bestellung», changes D-1452): «Eingebucht» lists orders; their booked items stand in each order's
// details. What the old list of items showed is the list and every booked order's details together.
$eingebucht = static function (): string {
    $_GET  = ['page' => InboundPage::PAGE, 'tab' => 'booked'];
    $html  = (new InboundPage())->render();
    $map   = (new InboundService())->stageMap(current_time('Y-m-d'));

    foreach (array_keys(array_filter($map, static fn (array $at): bool => in_array(InboundStage::Booked, $at[1], true))) as $order) {
        $_GET  = ['page' => InboundPage::PAGE, 'tab' => 'booked', 'order' => $order];
        $html .= (new InboundPage())->render();
    }

    $_GET = ['page' => InboundPage::PAGE, 'tab' => 'booked'];

    return $html;
};
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'booked'];
$liste = (new InboundPage())->render();
$html  = $eingebucht();
$pruefe(! str_contains($liste, 'name="order_of[') && ! str_contains($liste, 'id="taxmod-stock-receipt-all"') && str_contains($liste, 'tab=booked') && str_contains($html, 'name="order_of[') && str_contains($html, 'Zurück zu «Eingebucht»'),
    'Stefan 30.12. (changes D-1452): «Eingebucht» lists orders, each opening under «Eingebucht» with its booked order items');
// His wish 2026-11-09: «bei eingebucht auch die materialbilder anzeigen … rechts neben der box oben» — a real picture of the library.
$png  = wp_upload_bits('taxmod-check-' . wp_generate_password(6, false) . '.png', null, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$bild = (int) wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'taxmod check', 'post_status' => 'inherit'], $png['file']);
require_once ABSPATH . 'wp-admin/includes/image.php';
wp_update_attachment_metadata($bild, wp_generate_attachment_metadata($bild, $png['file']));
(new StockService())->write([['op' => 'set_values', 'record' => (string) $r['et4000'], 'values' => [(string) $r['bilder'] => ['values' => ['media:' . $bild]]]]]);
$html .= (new InboundPage())->render() . $details('booked');
$pruefe(! \Taxmod\WordPress\Admin\ListPage::showsImages() || (str_contains($html, 'taxmod-stock-material-pictures') && str_contains($html, basename($png['file']) . '" class="taxmod-list-thumb"')), 'D-1452: «Eingebucht»: the material\'s title picture stands in its row, linked to the material');
// Stefan 2026-12-28 «bilder sollten in der ersten spalte der zeile sein und nicht oben gesammelt»: the order's own page shows the
// material's picture in the rows' leading column, not as a row of pictures above them; the head holds only the supplier's logo.
$einzeln = $details('booked');
$pruefe(! str_contains($einzeln, 'taxmod-pictures-row') && (! \Taxmod\WordPress\Admin\ListPage::showsImages() || (str_contains($einzeln, '>Bild</th>') && str_contains($einzeln, basename($png['file']) . '" class="taxmod-list-thumb"'))), '2026-12-28: an order\'s page shows each picture in its row\'s first column, none collected above');
wp_delete_attachment($bild, true);
$pruefe(str_contains($html, 'Ladegerät') && str_contains($html, 'thing=' . $r['et4000']) && str_contains($html, 'view=bestand'), '«Eingebucht» shows where each purchase went, linked to its material');
// His wish 2026-11-09, his choice «Als Spalten in der Käufe-Tabelle»: material, place and day as columns, the purchase named by its number only.
$pruefe(str_contains($html, '>Material</th>') && str_contains($html, '>Lagerort</th>') && str_contains($html, '>Eingebucht am</th>')
    && preg_match('/thing=\\d+&(amp;|#038;)?view=daten/', $html) === 1 && str_contains($html, '#taxmod-stock-lot-'), '«Eingebucht»: Material, Lagerort and «Eingebucht am» as columns; the material links to the material, the day to the lot');
// Beta 1.0.1 (S13): «Ausbuchen» at the booked order item — one lot at one place opens its dialog (lot and place fixed), else the material's stock.
$pruefe(preg_match('/taxmod-stock-receipt-acts.*?(id="taxmod-stock-bookout-\\d+-\\d+-form"|tab=material&(amp;|#038;)?thing=\\d+&(amp;|#038;)?view=bestand[^"]*"[^>]*(title|aria-label)="(Book out|Ausbuchen)")/s', $html) === 1, 'S13: «Eingebucht» carries «Ausbuchen» at the order item (its dialog, or the material\'s stock where it lies in several places)');
// His report 2026-11-09 «anstatt auf die bestellung geht der link auf das material ?»: under a booked purchase stands the order number, linked to the order.
// Stefan 30.12. («Bild, Material, Lieferantenlink und dann Lagerort»): the order number stands in the order's head only; each row names
// its material, the item's words as the link to the product (supplier link) and its place — at every stage (replaces D-1283's row number).
$inboundSource = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/InboundPage.php');
$pruefe(! str_contains($inboundSource, 'function purchaseNumber(') && preg_match('/function purchaseCell\(.*?TwoWayCell::purchase\(/s', $inboundSource) === 1
    && str_contains($inboundSource, "[[__('Material', 'taxmod-stock'), '14em'], [__('Order item', 'taxmod-stock')], [__('Storage place', 'taxmod-stock'), '12em']]"), 'Order page: columns Material · Order item (intern/Lieferant) · Storage place, the order number only in the head');
// The fixture's lots lie nowhere, so the link is read from the source.
$pruefe(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/InboundPage.php'), "'tab' => 'lagerorte', 'ort' => \$at"), 'his word «weiterhin fehlt der platz auf dem es jetzt liegt mit absprunglink zu platz bestand»: the place links to its stock');

$_GET = ['page' => InboundPage::PAGE, 'tab' => 'shipped'];
$html = (new InboundPage())->render();
$html .= $details('shipped');
$pruefe(str_contains($html, 'Unterwegs') && ! str_contains($html, '>Bestellt</strong>'), 'the tab «Versendet» shows only its orders');
$pruefe(str_contains($html, '00340434AA') && str_contains($html, 'unterwegs') && str_contains($html, 'Köln'), 'it shows the number, DHL\'s stage and its last event');
// D-1400: on its way, the order's purchases stand in the one table of the material choice, loaded with the page.
$html .= (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $r['o2'], InboundPage::BACK, true);
$pruefe(str_contains($html, 'Variante: Right Angle, 62P') && preg_match('#<i>[^<]+</i>(<a [^>]+>)?1005003647067417#', $html) === 1, 'INF-116 (Stefan 30.12.: the number in the order item\'s «Lieferant» line), his word «um zu entscheiden ob etwas angekommen ist ist das wenig info»: a purchase shows its description and article number');
$pruefe($asked === 0, 'drawing the page never asks DHL');
$pruefe(str_contains($html, 'href="https://shop.test/order?id=8199"') && str_contains($html, 'href="https://shop.test/item/1005003647067417.html"'), 'D-1249: the order and the article number link to the platform, from the template of the firm its «Plattform» names');
$pruefe(! str_contains($html, '{nr}'), 'a template is never shown as it stands');
// Stefan 22.12. «Links an externe Anbieter sollten immer in einem externen Fenster passieren … nicht bei angekommen»: every link to
// another site, on every tab and in the purchases of an order, opens a new window (D-1680 L5).
$fremd = static function (string $html): array {
    preg_match_all('#<a\s[^>]*href="(https?://[^"]+)"[^>]*>#i', $html, $m, PREG_SET_ORDER);
    $host = (string) wp_parse_url(admin_url(), PHP_URL_HOST);

    return array_values(array_filter(array_map(static fn (array $a): string => strcasecmp((string) wp_parse_url(html_entity_decode($a[1]), PHP_URL_HOST), $host) !== 0
        && ! str_contains($a[0], 'target="_blank"') ? $a[0] : '', $m)));
};
$aussen = $html;
foreach (['ordered', 'shipped', 'arrived', 'booked', 'archived', 'all'] as $reiter) {
    $_GET    = ['page' => InboundPage::PAGE, 'tab' => $reiter];
    $aussen .= (new InboundPage())->render() . $details($reiter);
}
$ohne = $fremd($aussen);
$pruefe(str_contains($aussen, 'https://shop.test/') && $ohne === [], 'Stefan 22.12.: every link to a supplier opens a new window, on every tab' . ($ohne === [] ? '' : ' — ' . implode(' ', array_slice($ohne, 0, 3))));
// His report 2026-11-09 «habe kein link zur bestellung wie wirs vereinbart hatten»: the material's «Einkauf» links them too.
wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['kaufE'], 'values' => [(string) $r['k_mod'] => (string) $r['kabel']]]]]);
$einkauf = (string) (new ReflectionMethod(StockPage::class, 'purchaseView'))->invoke(new StockPage(), $r['kabel']);
wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['kaufE'], 'values' => [(string) $r['k_mod'] => '']]]]);
$pruefe(str_contains($einkauf, 'href="https://shop.test/order?id=8199"') && str_contains($einkauf, 'href="https://shop.test/item/1005003647067417.html"') && ! str_contains($einkauf, '#' . $r['kaufE']), 'D-1282: a material\'s purchases link the order and the article at the platform (D-1249), no bare record number');
$pruefe(preg_match('/data-order="' . $r['o2'] . '" data-back="' . InboundPage::BACK . '" data-assign="1"/', $html) === 1, 'his choice «Material schon am Kauf wählen»: an order on its way offers the choice of material before it arrives');
$assignForm = (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $r['o2'], InboundPage::BACK, true);
$pruefe(str_contains($assignForm, 'class="taxmod-stock-assign"') && str_contains($assignForm, 'value="zuordnen"') && ! str_contains($assignForm, 'value="Wareneingang buchen"') && str_contains($assignForm, 'thing[' . $r['kaufE'] . ']'), 'it only keeps the choice: nothing can be booked before the order arrives');
// D-1400, his word 2026-11-16 «nicht möglich zu sagen dass einzelne teile angekommen sind»: what arrived is ticked, nothing is ticked for him.
$pruefe(str_contains($assignForm, 'value="angekommen"') && ! preg_match('/name="purchases\[\]" value="\d+" checked/', $assignForm), 'D-1400: on its way the one table says which purchases arrived, none ticked beforehand');
// Stefan 19.12. «suchen von material oder anlegen wie in we maske»: «Als Set einlagern» drawn as he sees it — the set material and
// every row in the receipt's material field (search · tree · «+» in the modeller's tree dialog), no group/name columns of its own,
// and the storage place chosen in the dialog, not a tree standing in the form.
$setForm  = (string) $privat(new StockPage(), 'setForm', (int) $r['o4'], (int) $r['kaufE'], InboundPage::BACK);
// Stefan 20.12. (tablet, «nur einen Button»): one way to create — the chooser's «+» and the tree's «anlegen» open the page's
// «Neues Material» (data-browse-mask), the group chosen there; the mask has no opener of its own.
$setHead = preg_match('/<span class="[^"]*taxmod-record-pick[^"]*"[^>]*>/', (string) substr($setForm, (int) strpos($setForm, 'Set-Material') ?: 0), $kopf) === 1 ? $kopf[0] : '';
$pruefe(str_contains($setHead, 'data-browse-mask="taxmod-stock-set-new-head"') && str_contains($setHead, 'data-browse-mask-name="head_name"') && str_contains($setForm, 'taxmod-record-browse-create'),
    'Stefan 20.12.: the set material\'s «+» and «anlegen» open the page\'s «Neues Material» — ' . $setHead);
$pruefe(preg_match_all('/data-browse-mask="taxmod-stock-set-new-\d+"/', $setForm) >= 5, 'Stefan 20.12.: every set row\'s «+» opens its «Neues Material»');
// The group chooser stays empty where the test tree has no material root (groupChooser); the mask's switch and name field always stand.
$setMask = array_filter(['id="taxmod-stock-set-new-head"', 'name="head_name"'], static fn (string $teil): bool => ! str_contains($setForm, $teil));
$pruefe($setMask === [], 'Stefan 20.12.: the set material\'s «Neues Material» asks the designation' . ($setMask === [] ? '' : ' — missing: ' . implode(', ', $setMask)));
$pruefe(! str_contains($setForm, 'class="button taxmod-square taxmod-dialog-open"'), 'Stefan 20.12. «nur einen Button»: the mask has no opener of its own');
// The modeller wraps only an inline place tree in «taxmod-record-tree»; the dialog chooser stands without it.
$pruefe(str_contains($setForm, 'name="location"') && ! str_contains($setForm, 'class="taxmod-record-tree"'),
    'Stefan 19.12.: «Als Set einlagern» chooses the storage place in the dialog, no tree standing in the form');
$receiptForm = (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $r['o4'], InboundPage::BACK, false, [(int) $r['kaufE']]);
// Earth-e2e 20.12. (WE 85063): «+ «Wort» anlegen» in the receipt row's tree opens its «Neues Material» with the word as designation.
// Earth-e2e 20.12.: the row's «Anlegen» stays grey until a group is chosen.
$pruefe(preg_match('/value="zuordnen" disabled data-taxmod-needs="newgroup\[\d+\]"/', $assignForm . $receiptForm) === 1, 'Earth-e2e 20.12.: the receipt row\'s «Neues Material» creates only with a group');
// Design-Nachtcheck 21.12.: the button comes from the modeller's dialogAction(needs:); the page keeps no script of its own for it.
$pruefe(preg_match('/value="zuordnen" disabled data-taxmod-needs="newgroup\[\d+\]" title="[^"]+"/', $assignForm . $receiptForm) === 1
    && ! str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php'), 'function needs(')
    && ! str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php'), "preg_replace('/<button type=\"submit\""), 'Design-Nachtcheck 21.12.: «Anlegen» off through the modeller\'s building block, no rewritten HTML, no page script');
$weMask = array_filter(['data-browse-mask="taxmod-stock-new-', 'data-browse-mask-name="newname[', 'name="newname['], static fn (string $teil): bool => ! str_contains($assignForm . $receiptForm, $teil));
$pruefe($weMask === [], 'Earth-e2e 20.12.: the receipt row\'s «anlegen» keeps the typed word in its «Neues Material»' . ($weMask === [] ? '' : ' — missing: ' . implode(', ', $weMask)));
$pruefe(! (new StockService())->canCloseWithoutStock() || str_contains($receiptForm, 'value="sammelnichteinlagern"'), 'D-1400: «Angehakte nicht einlagern …» with one reason for all');
// His word 2026-11-29 «mal private vorbelegen»: the reason opens as «privat», in the bulk dialog as in each row's.
$pruefe(! (new StockService())->canCloseWithoutStock() || (preg_match('/<input[^>]*name="bulk_reason"[^>]*value="privat"|<input[^>]*value="privat"[^>]*name="bulk_reason"/', $receiptForm) === 1
    && (! str_contains($receiptForm, 'name="reason[') || preg_match('/<input[^>]*name="reason\[\d+\]"[^>]*value="privat"|<input[^>]*value="privat"[^>]*name="reason\[\d+\]"/', $receiptForm) === 1)), '«Nicht einlagern» opens with the reason «privat»');
// D-1403, his words 2026-11-16 «wir haben bulk funktionen und du machst zwei buttons dahin», «alles in eine zeile»: one bar.
$receiptBar = substr($receiptForm, 0, (int) strpos($receiptForm, 'id="taxmod-stock-receipt-' . $r['o4'] . '"'));
// D-1462: the bar is «tablenav top taxmod-list-bar» since the modeller 0.2.146, so the class is counted by its start.
$pruefe(substr_count($receiptForm, 'class="tablenav top') === 1 && substr_count($receiptForm, 'class="taxmod-toolbar"') === 1 && str_contains($receiptBar, 'class="taxmod-toolbar"')
    && str_contains($receiptBar, 'value="wareneingang" form="taxmod-stock-receipt-' . $r['o4'] . '"') && (! (new StockService())->canCloseWithoutStock() || str_contains($receiptBar, 'value="ask:taxmod-stock-close-all-' . $r['o4'] . '"')), 'D-1403: the receipt has one bar: the bulk choice, saving and booking in one row before the form');
// His word 2026-11-29 «der Angekommen-Button ist ja pro Position»: on its way each purchase has its own «Angekommen», the bulk stays.
$pruefe(preg_match('/name="booking" value="angekommen-\d+"/', $assignForm) === 1 && preg_match('/value="angekommen-\d+"/', $receiptForm) === 0
    && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php'), "if (in_array(\$kind, ['angekommen', 'nichtangekommen'], true) && \$rowPurchase > 0) {"),
    'each purchase on its way has its own «Angekommen», moving just that purchase; none once arrived');
$pruefe(str_contains($assignForm, 'value="ask:taxmod-stock-arrive-') && ! str_contains($assignForm, '>Angehakte angekommen</button>'), 'D-1403: «Angehakte angekommen …» is a choice of the bulk bar, not a button of its own');
wp_dequeue_script('taxmod-stock-store-ask');
// Earth 30.12. (Runde 5): with the orders read whole already (labels('order'), as the receipt of «Angekommen» does), one order's
// goods receipt reads only that order — not every order of the book and their purchases, lots and lines.
$warm = new StockService();
$warm->labels('order');
$oneTables = $warm->inboundTablesOf([$r['o4']]);
$pruefe($oneTables === null || $oneTables['order']->ids() === [$r['o4']], 'Earth 30.12.: one order\'s receipt tables hold only that order, though the order node was read whole');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'arrived', 'order' => $r['o4']];
$oneView = (new InboundPage())->render();
// Earth r68 (30.12.): the receipt in the details is loaded afterwards — the page itself must bring store-ask.js (print question).
$pruefe(wp_script_is('taxmod-stock-store-ask', 'enqueued'), 'Earth r68: the details under «Angekommen» enqueue store-ask.js for the receipt loaded afterwards');
$_GET = [];
// Stefan 30.12.2026 (changes D-1448): an arrived order opens its own view under «Angekommen» — its items load there with the receipt.
$pruefe(str_contains($oneView, 'Zurück zu «Angekommen»') && str_contains($oneView, 'class="taxmod-stock-positions" id="taxmod-stock-positions-' . $r['o4'] . '" data-order="' . $r['o4'] . '"') && str_contains($oneView, 'data-stage="arrived"') && ! str_contains($oneView, 'id="taxmod-stock-receipt-all"'),
    'Stefan 30.12.: a link to an arrived order opens its view under «Angekommen», its order items loaded there to book in');
$pruefe(substr_count($receiptForm, '" checked') <= 1, 'D-1400: the receipt opened after «Angehakte angekommen» ticks only those purchases');
$pruefe(str_contains($assignForm, 'data-taxmod-fill="location"') && strpos($assignForm, 'taxmod-stock-receipt-bulk-') < strpos($assignForm, 'class="taxmod-stock-assign"'), 'his wish «bulk funktion platz für alle wählen»: the bar before the form sets the place of every ticked purchase');
$pruefe(str_contains(InboundPage::orderUrl($r['o4'], 'ordered'), 'tab=arrived'), 'his word «sollte dann auf eingebucht oben springen … sollte generell so sein»: after an action the order opens at the stage it stands in now');
$plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Plugin.php');
$pruefe(str_contains($plugin, "'admin_post_' . StockPage::ASSIGN"), 'the choice is saved without a reload, under its own action');
$stockPage = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php');
// Stefan 01.01.2027: the fifth reader is Einkauf «Position hinzufügen» (StockPage::postedNewThing), the mask drawn by newThingFields.
$pruefe(substr_count($stockPage, '$this->manufacturerControl(') === 2 && substr_count($stockPage, '$this->stock->manufacturerTyped(') === 5 && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Plugin.php'), "'admin_post_' . StockPage::MAKER"), 'D-1255, D-1256: both «Neues Material» dialogs ask the manufacturer of the chosen group with the modeller\'s control and pass it into the new material');
// D-1681: split rows make a «Neues Material» under «Material»; inventory and set form through the one dialog (Stefan 20.12.).
$pruefe(substr_count($stockPage, "[group]', 0, '', '', true)") === 1 && str_contains($stockPage, "groupChooser(\$group, \$groupValue, '', '', true)") && str_contains($stockPage, "groupChooser('newgroup[' . \$purchase . ']', 0, \$formId, '', true, true)"), 'D-1257: every «Neues Material» chooses its group under «Material»');
// D-1254: no act ends on an empty page.
preg_match_all("/add_action\('admin_post_' \. [A-Za-z]+::[A-Z_]+, (.*)\);/", $plugin, $handlers);
$pruefe($handlers[1] !== [] && array_filter($handlers[1], static fn (string $h): bool => ! str_starts_with($h, 'static fn () => Acts::run(') && ! str_starts_with($h, 'static fn () => Acts::json(')) === [], 'D-1254: every handler runs through Acts, a failure becomes a message on the page it came from');
$admin = implode('', array_map('file_get_contents', glob(dirname(__DIR__, 2) . '/src/WordPress/Admin/*.php')));
$pruefe(! preg_match('/\bwp_die\(|check_admin_referer\(|check_ajax_referer\(/', str_replace((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/Acts.php'), '', $admin)), 'refusals (capability, nonce) say why and lead back, no empty page');

$_GET = ['page' => InboundPage::PAGE, 'tab' => 'arrived', 'order' => $r['o4']];
$html = (new InboundPage())->render();
$pruefe(str_contains($html, 'Zurück zu «Angekommen»') && str_contains($html, 'taxmod-order-head'), 'Stefan 30.12.: an arrived order opens a view of its own, like the orders of the other stages');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'ordered', 'order' => $r['o4']];
$html = (new InboundPage())->render();
$pruefe(preg_match('/is-active[^"]*" href="[^"]*tab=arrived[^"]*" aria-current="step"/', $html) === 1, 'his word «der blaue Pfeil ist immer noch bei bestellt»: an opened order stands at its own stage');
$pruefe(! str_contains($html, 'data-assign') && str_contains($html, 'data-stage="arrived"'), 'an arrived order has the booking form, not the choice alone');
// D-1448: the order's line with its counts stands in the lists of orders, not on «Angekommen».
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'all'];
$html = (new InboundPage())->render();
$pruefe(str_contains($html, '1 unbestimmt'), 'it counts the purchases not yet determined (R1)');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'arrived'];
$html = (new InboundPage())->render();
// Stefan 30.12.: the order items of «Angekommen» stand in the order's details, loaded as the receipt of that order.
$angekommen = $html . (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $r['o4'], InboundPage::BACK, false, [], 'arrived');
$pruefe(! str_contains($html, 'id="taxmod-stock-receipt-all"') && ! str_contains($html, 'name="order_of[') && str_contains($html, '>Bestellung</th>') && str_contains($html, 'value="' . $r['o4'] . '"')
    && preg_match('/tab=arrived(?:&amp;|&#038;|&)order=' . $r['o4'] . '\b/', $html) === 1 && str_contains($html, '>Angekommen zurücknehmen</option>') && ! str_contains($html, '<option value="arrived"'),
    'Stefan 30.12. (changes D-1448): «Angekommen» is a list of orders like Bedarf … Unterwegs — a tick per order, the order opens under «Angekommen», «Angekommen zurücknehmen» in the bulk bar');
$weSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/InboundPage.php');
$pruefe(str_contains($weSrc, "\$op === 'fetch' || (\$op === 'arrived' && ! empty(\$_POST['detail'])) ? InboundStage::Arrived->value : \$tab"),
    'Stefan 30.12.: «Angekommen» in an order\'s details (e.g. under «Unterwegs») opens it under «Angekommen» with its order items');
$html = $eingebucht();
$_GET = [];
$pruefe(str_contains($html, 'id="taxmod-stock-receipt-all"') && str_contains($html, '>Bestellung</th>')
    && ! str_contains($html, 'Angehakte einlagern …') && ! str_contains($html, 'Lagerort für alle …'), 'D-1452: the booked order items stand in the receipt table, its bar without the acts of booking');
// D-1461, his wishes 2026-11-18 18:41/19:00: «Eingebucht» shows only what was booked, each lot with its label button.
$marke = static fn (string $html, string $code, int $lot): string => '<span class="taxmod-check-label" data-lot="' . $lot . '"></span>';
// After the labels module's own answer (priority 20), which draws its button whatever came before.
add_filter('taxmod_label_button', $marke, 99, 3);
$html = $eingebucht();
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'test'];
$test = (new InboundPage())->render();
$_GET = [];
remove_filter('taxmod_label_button', $marke, 99);
$pruefe(str_contains($html, 'class="taxmod-check-label"') && ! str_contains($html, '(nicht eingelagert)') && ! str_contains($html, 'value="einlagern-'), 'D-1461: «Eingebucht» holds the lot label button and none of the purchases decided without stock');
$pruefe(! str_contains($test, 'taxmod-row-actions') || str_contains($test, 'class="taxmod-check-label"'), 'D-1461: «Test» holds the lot label button');
// His word 2026-11-29 «bitte lass doch mal die konsistenz des ganzen we prüfen»: what the bulk bar does, each position does too —
// «Rückgängig» once booked, back to «Versendet» once arrived; «Bild übernehmen» is a square with its icon like the others.
$wePage = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php');
$pruefe(! str_contains($html, 'name="purchases[]"') || preg_match('/value="wareneingangzurueck-\d+"/', $html) === 1, '«Eingebucht»: «Rückgängig» per position as in the bulk bar');
$pruefe((! preg_match('/value="positioneinlagern-\d+"/', $angekommen) || preg_match('/value="nichtangekommen-\d+"/', $angekommen) === 1) && preg_match('/value="nichtangekommen-\d+"/', $assignForm) === 0, '«Angekommen»: «Auf Versendet zurückstellen» per position, not before arrival');
$pruefe(str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php'), "in_array(\$lock, ['purchase_undetermined', 'purchase_without_thing'], true) ? \$this->arrivedButton(\$assign, \$purchase) . \$this->notArrivedButton(\$assign, \$purchase)")
    && preg_match('/value="nichtangekommen-\d+"[^>]*(?:title|aria-label)="Nicht angekommen \(zurück zu Unterwegs bzw\. Bestellt\)"/', $angekommen) === 1, 'Live-Check 43 (Stefan 12.12.): «Nicht angekommen» names where it goes, also on a lot or a purchase without material');
$pruefe(str_contains($wePage, "\$to   = InboundPage::orderUrl(absint(\$_POST['order'] ?? 0), \\TaxmodStock\\Core\\InboundStage::tryFrom(\$stay) !== null ? \$stay :") && ! str_contains($wePage, "\$kind === 'wareneingang' && ! (\$failed ?? false) ? 'booked' : 'arrived'"),
    'after every act the order stays in the stage its form stood in; no act jumps on by itself');
// D-1661: the square is the shared icon button.
$pruefe(str_contains($wePage, "ListPage::iconButton('format-image', __('Take over image', 'taxmod-stock')"), '«Bild übernehmen» is a square with its icon');

$_GET = ['page' => InboundPage::PAGE, 'tab' => 'ordered', 'filter' => 'overdue', 's' => 'retro'];
$html = (new InboundPage())->render();
$pruefe(str_contains($html, 'eBay · retro-shop · 12-345') && str_contains($html, 'überfällig'), 'search and the filter «Überfällig» find the late order with platform, seller and number');

// D-1411, his word 2026-11-16 «Ich glaube hier fehlt ein status auf positionsebene»: a status per purchase.
$tabsOf = static fn (): array => array_map(static fn (InboundStage $st): string => $st->value, (new InboundService())->orders()[$r['o10']]->stages($s));
$pruefe($tabsOf() === ['shipped'], 'D-1411: an order on its way stands under «Versendet» with all its purchases');
(new InboundService())->markPurchasesArrived($r['o10'], [(int) $r['kaufP1']], '2026-11-16');
$kaeufe = (new StockService())->table('purchase');
$pruefe($tabsOf() === ['shipped', 'arrived'] && substr((string) $kaeufe->first($r['kaufP1'], $r['k_ank']), 0, 10) === '2026-11-16' && in_array($kaeufe->first($r['kaufP2'], $r['k_ank']), [null, ''], true)
    && substr((string) (new StockService())->table('order')->first($r['o10'], $r['o_ein']), 0, 10) === '2026-11-16', 'D-1411: one purchase arrived — it carries the day, the order stands under «Versendet» and «Angekommen»');
// F46 (D9, Stefan 18.12.): an order opened without a tab stands under «Alle» — every purchase with its own status, the search beside.
$_GET = ['page' => InboundPage::PAGE, 'order' => $r['o10']];
$alle = (new InboundPage())->render();
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'arrived'];
$pruefe(str_contains($alle, 'HDMI-Adapter') && str_contains($alle, 'OLED-Anzeige') && preg_match('#taxmod-steps-total"><a class="taxmod-step is-active#', $alle) === 1
    && str_contains($alle, '#taxmod-stock-purchase-' . $r['kaufP1'] . '">Angekommen</a>') && str_contains($alle, '#taxmod-stock-purchase-' . $r['kaufP2'] . '">Unterwegs</a>')
    && str_contains($alle, 'taxmod-stock-order-search'), 'F46: «Alle» shows the order partly arrived with both purchases, each with its status, and the search for the next order');
$hier = (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $r['o10'], InboundPage::BACK, false, [], 'arrived');
$weg  = (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $r['o10'], InboundPage::BACK, true, [], 'shipped');
$pruefe(str_contains($hier, 'value="' . $r['kaufP1'] . '" checked') && ! str_contains($hier, 'HDMI') === false && ! str_contains($hier, 'OLED-Anzeige') && str_contains($weg, 'OLED-Anzeige') && ! str_contains($weg, 'HDMI-Adapter'),
    'D-1411: «Angekommen» shows the arrived purchase ticked, «Versendet» the other one alone');
$pruefe(str_contains($hier, 'value="ask:taxmod-stock-book-' . $r['o10'] . '"') && ! str_contains($hier, '>Wareneingang buchen</button>') && str_contains($hier, 'value="nichtangekommen"'),
    'D-1411: «Wareneingang buchen …» and «Nicht angekommen …» are choices of the bulk bar for the ticked purchases');
// D-1661: the shared icon button carries the word as title and aria-label, the text button shows it.
$einlagern = static fn (string $html): bool => preg_match('#(>Einlagern</button>|<button type="submit"[^>]* title="Einlagern"[^>]* aria-label="Einlagern">)#', $html) === 1;
$pruefe($einlagern($hier) && ! $einlagern($weg), 'his finding 2026-11-18 17:19: «Einlagern» per row in the order view under «Angekommen», none while assigning under «Versendet»');
// D-1451: the row acts of the receipt are icon squares with the word as tooltip, the material's name wraps (D-1448, 17:57).
$pruefe(! defined(\Taxmod\WordPress\Admin\ListPage::class . '::ICON_STORE') || (str_contains($hier, 'taxmod-row-actions') && preg_match('#<button type="submit" class="button (button-primary )?taxmod-square" title="Einlagern"#', $hier) === 1), 'D-1451, his finding 18:24/18:25: «Einlagern» is a framed square like its neighbours, the tooltip on the button itself');
// D-1683 (Stefan 03.12., «nur auf Positionsebene»): «Einlagern» is the row's main function — blue, with a modeller that draws it.
$pruefe((new \ReflectionMethod(\Taxmod\WordPress\Admin\ListPage::class, 'iconButton'))->getNumberOfParameters() < 11
    || preg_match('#<button type="submit" class="button button-primary taxmod-square" title="Einlagern"#', $hier) === 1, 'D-1683: «Einlagern» is the main function of its row, blue');
$pruefe(str_contains($hier, 'taxmod-record-wrap'), 'D-1448, his word 17:57 «Material … könnte ja auch ruhig umbrechen»: the receipt\'s material chooser wraps its name');
$pruefe(str_contains($hier, 'thing[' . $r['kaufP1'] . ']" value="' . $r['kabel'] . '" checked'), 'his report 2026-11-16: the material chosen on its way stands chosen at the receipt');
foreach (['shipped', 'arrived'] as $reiter) {
    $_GET = ['page' => InboundPage::PAGE, 'tab' => $reiter];
    $pruefe(str_contains((new InboundPage())->render(), 'Teillieferung'), 'D-1411: the list «' . $reiter . '» holds the order partly here');
}
// 10.12. (9,3 s on «Bestellt» for one row): the kept stage map and the orders read along their references answer as the whole read.
$heute  = current_time('Y-m-d');
$ganz   = new InboundService();
$archiv = (new StockService())->inboundArchive($heute);
$soll   = array_map(static fn ($o): array => [$o->stage($s, $archiv), $o->stages($s, $archiv)], $ganz->orders());
$pruefe((new InboundService())->stageMap($heute) == $soll && (new InboundService())->stageMap($heute) == $soll, 'stage map: every order\'s stage and tabs as read whole, kept and read again alike');
$einzeln = (new InboundService())->ordersOf([$r['o10'], 999999999]);
$pruefe(array_keys($einzeln) === [$r['o10']] && $einzeln[$r['o10']] == $ganz->orders()[$r['o10']], 'ordersOf: one order read along its references is the order read whole; an unknown id is left out');
$einer = new InboundService();
$einer->ordersOf([$r['o10']]);
$pruefe($einer->purchaseCounts($r['o10']) === $ganz->purchaseCounts($r['o10']) && $einer->about($r['o10']) === $ganz->about($r['o10']) && $einer->labelsOf([$r['o10']]) === [$r['o10'] => (new StockService())->labels('order')[$r['o10']]], 'ordersOf: counts, words and label of the order from the tables read along the references');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'shipped', 'order' => $r['o10']];
$pruefe(str_contains((new InboundPage())->render(), 'data-stage="shipped"'), 'D-1411: opened under «Versendet», the order stays there');
$_GET = [];
$pruefe(str_contains(InboundPage::orderUrl($r['o10'], 'shipped'), 'tab=shipped') && str_contains(InboundPage::orderUrl($r['o10'], 'booked'), 'tab=arrived'), 'D-1411: after an act the order stays in the tab asked for while it is still there, else its furthest stage');
$_POST = ['thing' => [$r['kaufP1'] => '', $r['kaufP2'] => ''], 'model' => [$r['kaufP1'] => '', $r['kaufP2'] => (string) $r['et4000']]];
$pruefe((new \ReflectionMethod(StockPage::class, 'assignedThings'))->invoke(new StockPage()) === [(int) $r['kaufP2'] => 0], 'his report «materialien … sind nicht mehr gesetzt»: an empty row of an older form clears nothing, only a material taken away in the row');
$_POST = [];
(new InboundService())->markPurchasesNotArrived($r['o10'], [(int) $r['kaufP1']]);
$pruefe($tabsOf() === ['shipped'] && in_array((new StockService())->table('purchase')->first($r['kaufP1'], $r['k_ank']), [null, ''], true), 'D-1411: «Nicht angekommen …» takes the day back, the order is on its way again');

// e2e 12.12. (85063): «zugestellt» by the delivery message speaks for every purchase; «Nicht angekommen» of them all steps it back.
$st10 = (new StockService())->structure();
if ($st10->hasValue('status_delivered') && $st10->hasValue('status_shipped')) {
    $vorher = (new StockService())->table('order')->first($r['o10'], $r['o_stat']);
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o10'], 'values' => [(string) $r['o_stat'] => (string) $st10->value('status_delivered')]]]]);
    $zugestellt = $tabsOf();
    (new InboundService())->markPurchasesNotArrived($r['o10'], [(int) $r['kaufP1'], (int) $r['kaufP2']]);
    $pruefe($zugestellt === ['arrived'] && $tabsOf() === ['shipped'] && (int) (new StockService())->table('order')->first($r['o10'], $r['o_stat']) === $st10->value('status_shipped'),
        'e2e 12.12.: «Nicht angekommen» of every purchase of a «zugestellt» order steps the status back to «versendet»');
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o10'], 'values' => [(string) $r['o_stat'] => (string) ($vorher ?? '')]]]]);
} else {
    echo "  skip Status «zugestellt»/«versendet» nicht im Modell\n";
}

// D-1927 (Amazon 2026-12-31): a delivery message naming some purchases marks only those arrived; the order is «zugestellt»
// once none is left open. Without lines the report stays as it was (the checks above and 19.12. below).
$karte10 = get_option(StockService::OPTION);
if (! $st10->hasValue('status_delivered') || ! $st10->hasValue('status_shipped')) {
    $neu = wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'create_node', 'ref' => 'vers', 'name' => '__versendet', 'parent' => (string) $r['stat']],
        ['op' => 'create_node', 'ref' => 'zug', 'name' => '__zugestellt10', 'parent' => (string) $r['stat']],
    ]]);
    update_option(StockService::OPTION, array_replace_recursive($karte10, ['values' => ['status_shipped' => (int) ($neu['refs']['vers'] ?? 0), 'status_delivered' => (int) ($neu['refs']['zug'] ?? 0)]]));
    $st10 = (new StockService())->structure();
}
if ($st10->hasValue('status_delivered') && $st10->hasValue('status_shipped')) {
    $status10 = static fn (): int => (int) (new StockService())->table('order')->first($r['o10'], $r['o_stat']);
    $tag      = static fn (string $kauf): string => substr((string) (new StockService())->table('purchase')->first($r[$kauf], $r['k_ank']), 0, 10);
    $vorher10 = (new StockService())->table('order')->first($r['o10'], $r['o_stat']);
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o10'], 'values' => [(string) $r['o_stat'] => (string) $st10->value('status_shipped')]]]]);
    \TaxmodStock\WordPress\Plugin::orderEvent($r['o10'], 'delivered', [(int) $r['kaufP1']], '2026-12-31');
    $pruefe($tag('kaufP1') === '2026-12-31' && $tag('kaufP2') === '' && $status10() === $st10->value('status_shipped') && $tabsOf() === ['shipped', 'arrived'],
        'D-1927: «zugestellt» for one purchase gives only it the day; the order stays «versendet», partly arrived');
    \TaxmodStock\WordPress\Plugin::orderEvent($r['o10'], 'delivered', [(int) $r['kaufP2']], '2027-01-07');
    $pruefe($tag('kaufP1') === '2026-12-31' && $tag('kaufP2') === '2027-01-07' && $status10() === $st10->value('status_delivered'),
        'D-1927: the second purchase reported too — now the order is «zugestellt»');
    (new InboundService())->markPurchasesNotArrived($r['o10'], [(int) $r['kaufP1'], (int) $r['kaufP2']]);
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o10'], 'values' => [(string) $r['o_stat'] => (string) ($vorher10 ?? ''), (string) $r['o_ein'] => '']]]]);
}
update_option(StockService::OPTION, $karte10);

$inbound = new InboundService();
$inbound->markArrived([$r['o1'], $r['o4']], '2026-10-28');
$t = (new StockService())->table('order');
$pruefe(substr((string) $t->first($r['o1'], $r['o_ein']), 0, 10) === '2026-10-28', '«Angekommen» writes today into «Eingegangen am»');
$pruefe(substr((string) $t->first($r['o4'], $r['o_ein']), 0, 10) === '2026-10-25', 'a date the mail wrote stays');

(new InboundService())->markNotArrived($r['o1']);
$pruefe(in_array((new StockService())->table('order')->first($r['o1'], $r['o_ein']), [null, ''], true), '«Zurück» empties «Eingegangen am» again');

(new InboundService())->addTracking($r['o1'], '0034 0434 CC');
$pruefe((new StockService())->table('order')->all($r['o1'], $r['o_sn']) === ['00340434CC'], 'a tracking number typed by hand is added');
(new InboundService())->removeTracking($r['o1'], '00340434CC');
$pruefe((new StockService())->table('order')->all($r['o1'], $r['o_sn']) === [], '«Entfernen» takes the number off again (D-1009)');
(new InboundService())->addTracking($r['o2'], '00340434-aa');
$pruefe((new StockService())->table('order')->all($r['o2'], $r['o_sn']) === ['00340434AA'], 'the same number again adds nothing');

$pruefe((new InboundService())->refreshTracking([$r['o2'], $r['o3']]) === 2 && $asked === 2 && $askedGls === 0, '«Sendungsstatus aktualisieren» asks DHL once per number it knows, GLS not');

(new InboundService())->addTracking($r['o1'], 'ZQ123GLS');
$gls = (new InboundService())->trackingAnswer('ZQ123GLS');
$pruefe(($gls['carrier'] ?? '') === 'GLS' && ($gls['stage'] ?? '') === 'delivered', 'D-1132: a number DHL does not know is answered by GLS');
$pruefe((new InboundService())->orders()[$r['o1']]->stage($s) === InboundStage::Arrived, 'GLS «delivered» makes it «Angekommen»');
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'all'];
$html = (new InboundPage())->render();
$pruefe(str_contains($html, 'ZQ123GLS</code> <span class="description">GLS zugestellt'), 'the page names the carrier GLS with its stage');
$asked = 0;
$pruefe((new InboundService())->refreshTracking([$r['o1']]) === 1 && $asked === 0 && $askedGls === 1, 'refreshing a GLS number asks GLS only');
(new InboundService())->removeTracking($r['o1'], 'ZQ123GLS');

// D-1002 · the test after the goods receipt.
// D-1419/D-1420: without a tested group only a lot marked «ungetestet» waits — the lots the block holds (D-1342).
$pruefe((new InboundService())->lotsToTest() === [$r['lotA']], 'no tested group: only the lot marked «ungetestet» waits');
// D-1259: «Nach Wareneingang testen» is a group property, set at the group, inherited below.
(new StockService())->setGroupProperty($r['gk'], StockService::TEST_PROPERTY, true);
$pruefe(((new StockService())->groupProperty(StockService::TEST_PROPERTY, [$r['gk']])[$r['gk']] ?? null) === true, 'D-1259: the group carries «Nach Wareneingang testen»');
$pruefe((new InboundService())->lotsToTest() === [$r['lotA']], 'the «ungetestet» lot of a tested group waits; the new one does not');

$_GET = ['page' => InboundPage::PAGE, 'tab' => 'test'];
$html = (new InboundPage())->render();
// His word 2026-11-20 «massen aktionen fehlen im zu testen nenne das mal in test um»: the tab is «Test», its rows take bulk results.
$pruefe(str_contains($html, '>Test<') && ! str_contains($html, 'Zu testen') && str_contains($html, 'ET4000') && str_contains($html, 'name="result"'), 'the tab «Test» lists it with the result form');
$pruefe(str_contains($html, 'name="bulk" id="taxmod-stock-inbound-bulk-action"') && str_contains($html, 'value="test_ok"') && str_contains($html, 'value="test_defect"')
    && ! str_contains($html, 'value="test_partial">') && str_contains($html, 'name="selected[]" value="' . $r['lotA'] . '" form="taxmod-stock-inbound-bulk"'), '«Test» has the bulk choice OK / Defekt for the ticked lots, no result that needs a reason');
$pruefe(str_contains($html, 'href="' . esc_url(\TaxmodStock\WordPress\Admin\StockPage::lotUrl((int) (new StockService())->ledger()->thingOf($r['lotA']), $r['lotA'])) . '"'), '«Test»: the material links to its lot on the stock page');
$pruefe(str_contains($html, 'href="' . esc_url(\TaxmodStock\WordPress\Admin\StockPage::thingUrl((int) (new StockService())->ledger()->thingOf($r['lotA']), '')) . '"') && str_contains($html, 'Dort steht «Nach Wareneingang testen».'), '«Test»: the material links to its page and its group, where the test is switched');
$akt = (new InboundService())->recordTests([$r['lotA'], 999999999], \TaxmodStock\Core\TestResult::Ok, '2026-11-20');
$pruefe((new StockService())->table('lot')->first($r['lotA'], $r['l_zust']) === (string) $r['t_ok'] && (int) ($akt['act'] ?? 0) > 0, 'a bulk result stands at every ticked lot, as one act; an id that is no lot is left out');

try {
    (new InboundService())->recordTest($r['lotA'], \TaxmodStock\Core\TestResult::Partial, '', '2026-10-28');
    $pruefe(false, '«Teilweise OK» without a reason is refused');
} catch (StockError $e) {
    $pruefe($e->reason === 'test_without_reason', '«Teilweise OK» without a reason is refused');
}

(new InboundService())->recordTest($r['lotA'], \TaxmodStock\Core\TestResult::Maintenance, 'Elkos tauschen', '2026-10-28');
$t = (new StockService())->table('lot');
$pruefe($t->first($r['lotA'], $r['l_zust']) === (string) $r['t_wart'] && $t->first($r['lotA'], $r['l_tbef']) === 'Elkos tauschen' && substr((string) $t->first($r['lotA'], $r['l_tdat']), 0, 10) === '2026-10-28', 'the result, its reason and the day stand at the lot');
$pruefe((new InboundService())->lotsToTest() === [], 'a tested lot waits no more');

// D-1111 · «Lagerort für Test» is proposed at the receipt for what will wait for its test.
$stock = new StockService();
$plan  = $stock->receiptPlan($r['o9']);
$pruefe($stock->receiptLocations($plan) === [$r['kaufT'] => $r['ortRegal'], $r['kaufU'] => $r['ortRegal']], 'without a test place both purchases keep the usual proposal');

$settings = new \TaxmodStock\WordPress\Admin\SettingsPage();
$_GET     = ['page' => \TaxmodStock\WordPress\Admin\SettingsPage::PAGE];
// Stefan 28.12.2026: the goods-in settings stand on Einstellungen › Prozesse › Wareneingang (an older modeller: Grundeinstellungen).
$wareneingang = static fn (): string => \TaxmodStock\WordPress\Admin\ProcessSettings::active() ? $settings->inboundSection() : $settings->render();
$pruefe(str_contains($wareneingang(), 'name="taxmod_stock_test_place"'), 'Prozesse › Wareneingang offers «Lagerort für Test»');
$pruefe(! str_contains($settings->render(), 'taxmod_stock_tests[') && ! str_contains($settings->render(), 'taxmod_stock_branch['), 'D-1259: no table of node ids in the Grundeinstellungen any more');
$settings->save(['taxmod_stock_tests_sent' => '1', 'taxmod_stock_test_place' => (string) $r['ortTest']]);
$pruefe(get_option(StockService::TESTS) === ['place' => $r['ortTest']] && (new StockService())->testSettings([$r['gk']])->toArray() === ['branches' => [$r['gk']], 'place' => $r['ortTest']], 'the test place is stored in ' . StockService::TESTS . ', the tested groups come from the group property');
$pruefe(str_contains($wareneingang(), 'value="' . $r['ortTest'] . '" selected'), 'the page shows the chosen test place');
// Stefan 20.11. 07:08: a place chooser in a <p> or a <label> broke apart — the browser shut the <p> before the tree, so it stood
// open on the page and «OK» did nothing (the outer label hands every click to the dialog switch). Outside a dialog it is a dialog.
$einstellungen = $quelle('WordPress/Admin/SettingsPage.php');
$pruefe(preg_match('#<(?:p|label)>\' \. esc_html__\(\'[^\']*\', \'taxmod-stock\'\) \. \' \' \. \$stock->placeChooser#', $einstellungen) === 0 && substr_count($einstellungen, '$stock->placeChooser(') >= 4, 'Grundeinstellungen: no place chooser inside a <p> or a <label>');
// G7 (2026-12-03, D-1068): the block label is a class now, no longer style="display:block" (PR-9, named).
$pruefe(! str_contains($stockPage, "'<label>' . esc_html__('liegt in'") && ! str_contains($stockPage, "'<label class=\"taxmod-block\">' . esc_html__('Nach'"), 'Lagerstruktur: «liegt in» and «Nach» are no <label> around a chooser');

$stock = new StockService();
$pruefe($stock->receiptLocations($plan) === [$r['kaufT'] => $r['ortTest'], $r['kaufU'] => $r['ortRegal']], 'the used purchase of the tested group is proposed for the test place, the other keeps its proposal');

// D-1440: the receipt is the one table of «Angekommen».
$html = (new \TaxmodStock\WordPress\Admin\StockPage())->receiptTable([$r['o9'] => 'o9'], InboundPage::BACK, '');
// 2026-11-18, measured on «Angekommen» (7 MB and 880 statements for 30 purchases): a row's choosers ask for the shared tree, and
// both receipt tables hand the trees out once, after their form.
$pruefe(substr_count($stockPage, "'</form>' . \$this->stock->sharedTrees()") === 2
    && str_contains($stockPage, "\$model === null ? [] : (\$look['preferred'][\$model] ?? []), false, true)")
    && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/StockService.php'), "apply_filters('taxmod_shared_templates', '')"),
    'the receipt draws the tree of places and of groups once per table, not once per purchase');

// ⚠️ *Measured 2026-11-18 on «Eingebucht» (1000 orders with their receipts): every order row asked which purchases are booked,
// and each answer walked every lot — 38 % of the page. The answer is held for the table it was read from.*
$einmal = new StockService();
$lose   = (string) file_get_contents(__DIR__ . '/../../src/WordPress/StockService.php');
$pruefe($einmal->receivedPurchases() === $einmal->receivedPurchases() && substr_count($lose, 'Ledger::receivedPurchases(') === 2 && str_contains($lose, '$this->received[0] !== $lots'),
    'the booked purchases are worked out once per table of lots, not once per order row');
// Load time 11.12.: an order's purchases asked along the references give the same answer as the whole book.
$alle    = (new StockService())->receivedPurchases();
$gefragt = (new StockService())->table('purchase')->ids();
$pruefe((new StockService())->receivedAmong($gefragt) == array_intersect_key($alle, array_flip($gefragt)) && (new StockService())->receivedAmong([]) === [],
    'receivedAmong reads only the asked purchases and agrees with the whole book');
// 2026-11-18: the row's chooser names the receipt form, so the rows can share one tree of places ({@see StockService::sharedTrees()}).
$pruefe(preg_match('/name="location\[' . $r['kaufT'] . '\]" form="taxmod-stock-receipt-all"[^>]*>(.*?)<\/select>/s', $html, $select) === 1
    && str_contains($select[1], 'value="' . $r['ortTest'] . '" selected') && str_contains($select[1], 'value="' . $r['ortRegal'] . '"'), 'the Einlagern row preselects the test place and still offers the others');
$pruefe(str_contains($html, 'id="taxmod-stock-material-' . $r['kaufT'] . '"')
    && preg_match('/class="[^"]*taxmod-record-opens[^"]*" for="taxmod-stock-material-' . $r['kaufT'] . '"[^>]*>ET4000<\/label>/', $html) === 1, 'the material text opens the same dialog as the row\'s «Material» button');
// D-1488: one chooser, the modeller's — the stock draws no copy of its markup.
$seite = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/StockPage.php');
$pruefe(! str_contains($seite, 'taxmod-record-quick') && ! str_contains($seite, 'taxmod-record-choices') && str_contains($seite, 'RecordPick::remote('), 'the material chooser is the modeller\'s, not a copy of its markup (D-1488)');

$stock->planPlaces([$r['kaufT'] => $r['ortRegal']]);
$pruefe((new StockService())->receiptLocations($plan)[$r['kaufT']] === $r['ortRegal'], 'a place saved with «Zuordnung speichern» stays his choice');
$stock->planPlaces([$r['kaufT'] => 0]);

update_option(StockService::TESTS, ['place' => 999999999]);
$pruefe((new StockService())->receiptLocations($plan)[$r['kaufT']] === $r['ortRegal'], 'a test place that is no place proposes nothing');
// Grenzlauf 2026-11-17 (modeller D-1427, PR-9): since D-1187 the setting is registered only where it is written or read — options.php
// or REST. The REST server is started first, so the write below goes through its sanitizer as it would there.
rest_get_server();
update_option(StockService::TESTS, ['branches' => [(string) $r['gk']], 'place' => (string) $r['ortTest']]);
$rest = rest_do_request(new WP_REST_Request('GET', '/wp/v2/settings'))->get_data();
$pruefe(get_option(StockService::TESTS) === ['place' => $r['ortTest']] && ($rest[StockService::TESTS] ?? null) === ['place' => $r['ortTest']], 'the option is cleaned on write and readable over REST (/wp/v2/settings)');

// D-1259 · the old branch rows move to the groups once.
(new StockService())->setGroupProperty($r['gk'], StockService::TEST_PROPERTY, null);
update_option(StockService::TESTS, ['place' => $r['ortTest']]);
update_option(StockService::LOCATIONS, ['branches' => [$r['gk'] => $r['ortRegal']], 'unreferenced' => null]);
(new StockService())->moveBranchSettingsToGroups();
$pruefe(((new StockService())->groupProperty(StockService::PLACE_PROPERTY, [$r['gk']])[$r['gk']] ?? null) === $r['ortRegal'] && ! array_key_exists('branches', (array) get_option(StockService::LOCATIONS)), 'D-1259: a branch → place row of the old option becomes the group\'s «Standard-Lagerort» and leaves the option');
// The option as an older version stored it, past today's sanitizer, which no longer keeps branch rows.
$GLOBALS['wpdb']->update($GLOBALS['wpdb']->options, ['option_value' => maybe_serialize(['branches' => [(string) $r['gk']]])], ['option_name' => StockService::TESTS]);
wp_cache_delete('alloptions', 'options');
wp_cache_delete(StockService::TESTS, 'options');
(new StockService())->moveBranchSettingsToGroups();
$pruefe(get_option(StockService::TESTS, 'gone') === 'gone' && ((new StockService())->ownGroupProperty($r['gk'], StockService::TEST_PROPERTY)) === true, 'D-1259: an option the move empties is deleted, the group holds its own «Ja»');
(new StockService())->moveBranchSettingsToGroups();
$pruefe(get_option(StockService::TESTS, 'gone') === 'gone' && ((new StockService())->ownGroupProperty($r['gk'], StockService::TEST_PROPERTY)) === true, 'D-1259: a second run of the move changes nothing');
update_option(StockService::TESTS, ['place' => $r['ortTest']]);
(new StockService())->setGroupProperty($r['gk'], StockService::PLACE_PROPERTY, null);
(new StockService())->setGroupProperty($r['gk'], StockService::TEST_PROPERTY, true);

// D-1009 · back from «Eingebucht».
$pruefe((new InboundService())->orders()[$r['o8']]->stage((new StockService())->structure()) === InboundStage::Booked, 'a booked order stands under «Eingebucht»');
$pruefe(str_contains($eingebucht(), 'wieder aus dem Bestand'), 'D-1452: its «Wareneingang rückgängig …» warns that the stock goes out again');
$pruefe((new InboundService())->stock()->structureWithKinds()->composes('transaction_lines') === ($kind === 'composition'), "the module reads «Positionen» as {$kind} from the model");

if ($kind === 'composition') {
    // W1-01: a stray line that already names the receipt line as cancelled leaves nothing to take back — refused, nothing written.
    $fremd = wp_get_ability('taxmod/write-data')->execute(['changes' => [
        ['op' => 'create_record', 'ref' => 'storno', 'node' => $r['vp']],
        ['op' => 'set_values', 'record' => '@storno', 'values' => [(string) $r['p_storno'] => (string) $r['pos8'], (string) $r['p_menge'] => '0']],
    ]]);
    $zahl  = count((new StockService())->table('line')->ids());

    try {
        (new InboundService())->unbook($r['o8']);
        $pruefe(false, 'a receipt whose line is already named as cancelled is refused');
    } catch (StockError $e) {
        $pruefe(count((new StockService())->table('line')->ids()) === $zahl, 'a receipt whose line is already named as cancelled is refused and nothing is written: ' . $e->reason);
    }

    // Modeller D-1884 (1.9.17): remove_record must state dry_run; older modellers refuse the key.
    wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'remove_record', 'record' => (int) ($fremd['refs']['storno'] ?? 0)]]]
        + (version_compare(\Taxmod\WordPress\Plugin::VERSION, '1.9.17', '>=') ? ['dry_run' => false] : []));
}

// W1-01 (D-1036 instead of D-1009): «Zurück» is a Storno — the receipt and its line stay, a counter line names it, nothing is removed.
$vorStorno = new StockService();
$lot8      = (int) $vorStorno->table('line')->first($r['pos8'], $r['p_lot']);
(new InboundService())->unbook($r['o8']);
$nach      = new StockService();
$gegen     = array_values(array_filter($nach->table('line')->ids(), static fn (int $l): bool => (int) $nach->table('line')->first($l, $r['p_storno']) === $r['pos8']));
$pruefe($nach->table('line')->has($r['pos8']) && $nach->table('transaction')->has($r['vg8']) && $nach->table('lot')->has($lot8), 'W1-01: the receipt, its line and the lot stay — nothing is removed');
$pruefe(count($gegen) === 1 && (float) $nach->table('line')->first($gegen[0], $r['p_menge']) === -1.0 && abs($nach->ledger()->restOf($lot8)) < 1e-9, 'W1-01: one counter line «Storno von» the receipt line, the lot stands at net 0');
$after = new InboundService();
$pruefe($after->orders()[$r['o8']]->stage($after->stock()->structure()) === InboundStage::Arrived && $after->lotsOf($r['kauf8']) === [], '«Zurück» takes the lot out and the order stands under «Angekommen» again');

try {
    (new InboundService())->unbook($r['o5']);
    $pruefe(false, 'a lot with another line keeps its receipt');
} catch (StockError $e) {
    $pruefe(in_array($e->reason, ['lot_already_used', 'follow_up_bookings'], true), 'a lot with another line keeps its receipt');
}

// D-1638, his words 2026-12-02 «zurück in den wareneingang holen … vorher geprüft werden, ob … schon irgendwas verbraucht wurde».
$vor5 = [(new InboundService())->lotsOf($r['kauf5']), count((new StockService())->table('line')->ids())];

try {
    (new InboundService())->fetchBack($r['o5'], [], current_time('Y-m-d'));
    $pruefe(false, 'D-1638: «Zurück in Wareneingang» refuses a purchase whose lot was used');
} catch (StockError $e) {
    $pruefe(in_array($e->reason, ['lot_already_used', 'follow_up_bookings'], true) && [(new InboundService())->lotsOf($r['kauf5']), count((new StockService())->table('line')->ids())] === $vor5,
        'D-1638: «Zurück in Wareneingang» refuses a purchase whose lot was used, and writes nothing');
}

$seit = get_option(StockService::INBOUND_SINCE);
update_option(StockService::INBOUND_SINCE, '2026-10-01');
wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o8'], 'values' => [(string) $r['o_best'] => '2019-10-22']]]]);
$stufe = static function () use ($r): InboundStage {
    $svc = new InboundService();

    return $svc->orders()[$r['o8']]->stage($svc->stock()->structure(), $svc->stock()->inboundArchive(current_time('Y-m-d')));
};
$pruefe($stufe() === InboundStage::Archived, 'D-1638: an order from before the start day stands under «Archiviert», though nothing of it is booked');
// Prüftor 02.12. (D-1638, 2): only the deliberate act gives a purchase its own day — every other order stays where it was.
$stufen = static function () use ($r): array {
    $svc = new InboundService();
    $out = [];

    foreach ($svc->orders() as $id => $one) {
        $out[$id] = $one->stage($svc->stock()->structure(), $svc->stock()->inboundArchive(current_time('Y-m-d')))->value;
    }

    unset($out[$r['o8']]);

    return $out;
};
$vorStufen = $stufen();
$geholt = (new InboundService())->fetchBack($r['o8'], [], current_time('Y-m-d'));
$pruefe($stufen() === $vorStufen, 'D-1638: fetching one order back moves no other order (' . count($vorStufen) . ' compared)');
$pruefe($geholt['done'] === [$r['kauf8']] && $stufe() === InboundStage::Arrived
    && substr((string) (new StockService())->table('purchase')->first($r['kauf8'], $r['k_ank']), 0, 10) === current_time('Y-m-d'), 'D-1638: «Zurück in Wareneingang» gives the purchase its own day, the order stands under «Angekommen»');
(new InboundService())->markNotArrived($r['o8']);
$pruefe($stufe() === InboundStage::Archived && substr((string) (new StockService())->table('order')->first($r['o8'], $r['o_ein']), 0, 10) === '2026-10-26'
    && in_array((new StockService())->table('purchase')->first($r['kauf8'], $r['k_ank']), [null, ''], true), 'D-1638: «Zurück» from there takes only the purchase\'s day, the order is history again with its «Eingegangen am»');
// Stefan 13.12. (AliExpress 47797, 2025, «eingegangen», nothing booked): the status «eingegangen» must not hold a fetched purchase in the archive.
wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o8'], 'values' => [(string) $r['o_stat'] => (string) $r['s_ganz']]]]]);
$pruefe($stufe() === InboundStage::Archived, '13.12.: a history order «eingegangen» with nothing booked stands under «Archiviert»');
(new InboundService())->fetchBack($r['o8'], [], current_time('Y-m-d'));
$pruefe($stufe() === InboundStage::Arrived, '13.12.: «Zurück in Wareneingang» brings a history order «eingegangen» under «Angekommen», not the archive');
(new InboundService())->markNotArrived($r['o8']);
wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o8'], 'values' => [(string) $r['o_stat'] => '']]]]);
$pruefe($stufe() === InboundStage::Archived, '13.12.: and back again, history as before');
// Stefan 19.12. (Amazon 302-1841943-4257117 of 2014): an old order reported delivered now — taken from the import inbox —
// stands under «Angekommen», not in the archive; reported once more, nothing changes.
$karte8 = get_option(StockService::OPTION);
if (! (new StockService())->structure()->hasValue('status_delivered')) {
    $zug = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_node', 'ref' => 'zug', 'name' => '__zugestellt', 'parent' => (string) $r['stat']]]]);
    update_option(StockService::OPTION, array_replace_recursive($karte8, ['values' => ['status_delivered' => (int) ($zug['refs']['zug'] ?? 0)]]));
}
wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o8'], 'values' => [(string) $r['o_stat'] => '']]]]);
\TaxmodStock\WordPress\Plugin::orderEvent($r['o8'], 'delivered');
$pruefe($stufe() === InboundStage::Arrived && substr((string) (new StockService())->table('purchase')->first($r['kauf8'], $r['k_ank']), 0, 10) === current_time('Y-m-d'),
    '19.12.: an order from before the start day taken now as delivered stands under «Angekommen»');
(new InboundService())->markNotArrived($r['o8']);
\TaxmodStock\WordPress\Plugin::orderEvent($r['o8'], 'delivered');
$pruefe($stufe() === InboundStage::Archived, '19.12.: the same report again for an order already delivered leaves it in the archive');
wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['o8'], 'values' => [(string) $r['o_stat'] => '']]]]);
update_option(StockService::OPTION, $karte8);
// D-1639 (Prüftor 02.12.): the archive days run from the latest receipt Vorgang a Storno did not take back.
$karte = get_option(StockService::OPTION);
update_option(StockService::OPTION, array_replace_recursive($karte, ['fields' => ['transaction_date' => $r['v_dat'], 'line_reverses' => $r['p_storno']]]));
$stufe11 = static function () use ($r): InboundStage {
    $svc = new InboundService();

    return $svc->orders()[$r['o11']]->stage($svc->stock()->structure(), $svc->stock()->inboundArchive(current_time('Y-m-d')));
};
$datum = static fn (string $day) => wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['vg11'], 'values' => [(string) $r['v_dat'] => $day]]]]);
$datum(current_time('Y-m-d'));
$pruefe($stufe11() === InboundStage::Booked, 'D-1639: a history order booked today stands under «Eingebucht»');
$datum('2019-10-22');
$pruefe($stufe11() === InboundStage::Archived, 'D-1639: an old import booking stays under «Archiviert»');
$datum(current_time('Y-m-d'));
$storno = wp_get_ability('taxmod/write-data')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'st11', 'node' => $r['vp']],
    ['op' => 'set_values', 'record' => '@st11', 'values' => [(string) $r['p_storno'] => (string) $r['pos11'], (string) $r['p_lot'] => (string) $r['lot11'], (string) $r['p_menge'] => '-12']],
]]);
$pruefe(is_array($storno) && $stufe11() === InboundStage::Archived, 'D-1639: a receipt taken back by a Storno dates nothing — the order stays archived by its «Eingegangen am»');
update_option(StockService::OPTION, $karte);

$seit === false ? delete_option(StockService::INBOUND_SINCE) : update_option(StockService::INBOUND_SINCE, $seit);

// ⚠️ **Ceilings for «Angekommen» ([D-1447](../../../wp-taxonomy-modeler/docs/NewConcept/90-decision-log.md), a ratchet as in D-1424).**
// *Measured 2026-11-18: every purchase row drew a whole place tree and a whole group tree and asked the database anew —
// 7 MB and 880 statements for 33 rows. What a further purchase row may cost is held here: ten more rows, then ten more,
// and the difference per row. Above a ceiling is red; below, the ceiling may follow. **A ceiling rises only with a decision.***
// *Measured with the trees shared: 3 statements and 4562 bytes a row (24337 bytes with a tree per row). The bytes have some room
// because record ids of another length move them; the three statements a row are what is left to take out (`CD-7`).*
// *D-1592 (Stefan 29.11.): «Zurückstellen» und «Rückgängig» je Position heben die Bytes auf 5194; die Decke steigt auf 5200, die Abfragen bleiben.*
// *D-1593 (Live-Check 43): «Zurück zu Versendet» ausgeschrieben, 5206 Bytes; die Decke steigt auf 5210.*
// *D-1681 (Stefan 03.12.): der Zeilen-Knopf «Als Set einlagern» am Wareneingang, 5435 Bytes gemessen (Prüftor); die Decke steigt auf 5440.*
// *D-1680/D-1684 (Prüftor 03.12.): Lager-Links über Link::to (+18) und «Neues Material» neben dem Material-Feld (+4), 5459 Bytes gemessen; die Decke steigt auf 5460.*
// *D-1680/D-1684/D-1685 (Prüftor 03.12. 23:15): Material-Verweisfeld (Baum · Anlegen · Ansehen), Link::to und Ort an Boxen, zusammen 5485 Bytes gemessen; die Decke steigt auf 5490.*
// *Stefan 12.12. («Versendet» nicht wählbar): der Zeilen-Knopf heißt «Nicht angekommen (zurück zu Versendet bzw. Bestellt)», +27 Zeichen in Titel und Beschriftung; die Decke steigt auf 5550; Prüftor 12.12. misst 5578, die Decke steigt auf 5580.*
// *Stefan 20.12. (Tablet, «nur einen Button»): das Material-Feld der Zeile trägt «+»/«anlegen» mit der Maske «Neues Material» (Worte, Knopf, Maske), 5858 Bytes gemessen (ohne Modeller #876, der die Maske als data-browse-mask anhängt, ≈ +45); die Decke steigt auf 5950.*
// *Earth-e2e 20.12. (WE 85063): «Neues Material» der Zeile fragt die Bezeichnung (Feld, Wort der Wahl als mask-name, Ähnliche am Feld), 6187 Bytes gemessen; die Decke steigt auf 6200.*
// *Earth-e2e 20.12.: «Anlegen» der Zeilen-Maske grau bis zur Gruppe (disabled, data-taxmod-needs, Tooltip), ≈ +110 Bytes; die Decke steigt auf 6320.*
// F59 (22.12.): a row without a material names the field its grey «Einlagern» waits for and says what is missing (6362 measured), and
// «Angehakte einlagern …» names it as not put away (6381 measured).
// Stefan 22.12. («Knöpfe verteilt»): material and action cells carry their class for the one-line look (6453 measured).
// D-1876 (scan field in the head): the row's place chooser is a scan target (wrapper span with data-taxmod-scan-target), 6596 measured.
const RECEIPT_CEILINGS = ['statements per further purchase row' => 3, 'bytes per further purchase row' => 6600];

$baum = [['op' => 'add_field', 'ref' => 'lo_parent', 'node' => $r['lo'], 'name' => 'Übergeordneter Ort', 'target' => $r['lo'], 'kind' => 'aggregation', 'multiplicity' => '0..1']];

for ($i = 0; $i < 40; $i++) {
    $baum[] = ['op' => 'create_record', 'ref' => 'pl' . $i, 'node' => $r['lo']];
    $baum[] = ['op' => 'set_values', 'record' => '@pl' . $i, 'values' => [$r['label'] => '__Platz ' . $i] + ($i < 4 ? [] : ['@lo_parent' => '@pl' . intdiv($i, 4)])];
}

for ($i = 0; $i < 60; $i++) {
    $baum[] = ['op' => 'create_node', 'ref' => 'g' . $i, 'name' => '__Gruppe ' . $i, 'parent' => $i < 4 ? 402 : '@g' . intdiv($i, 4)];
}

$gebaut = wp_get_ability('taxmod/apply')->execute(['changes' => $baum]);
$pruefe(is_array($gebaut), 'ceilings: a tree of forty places and sixty groups' . (is_wp_error($gebaut) ? ' — ' . $gebaut->get_error_message() : ''));

// Drawing does not depend on the kind of «Positionen»; measured once, in the aggregation run.
if (is_array($gebaut) && $kind === 'aggregation') {
    $opt = get_option(StockService::OPTION);
    $opt['fields']['location_parent'] = $gebaut['refs']['lo_parent'];
    update_option(StockService::OPTION, $opt);
    update_option('taxmod_import_targets', ['order_fields' => ['ordered_at' => $r['o_best'], 'received_at' => $r['o_ein'], 'tracking' => $r['o_sn'],
        'platform' => $r['o_plat'], 'merchant' => $r['o_hand'], 'order_number' => $r['o_nr']]]);

    // Ten purchases without a material — the dearest row: it draws the place chooser and the group chooser of «Neues Material».
    $zehnMehr = static function (string $ref) use ($r): void {
        $mehr = [];

        for ($p = 0; $p < 10; $p++) {
            $mehr[] = ['op' => 'create_record', 'ref' => $ref . $p, 'node' => $r['pur']];
            $mehr[] = ['op' => 'set_values', 'record' => '@' . $ref . $p, 'values' => [$r['label'] => '__Kauf ' . $ref . $p]];
        }

        $mehr[] = ['op' => 'create_record', 'ref' => $ref, 'node' => $r['ord']];
        $mehr[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [$r['label'] => '__Angekommen ' . $ref, $r['o_best'] => '2026-11-10', $r['o_ein'] => '2026-11-17',
            $r['o_pos'] => ['values' => array_map(static fn (int $p): string => '@' . $ref . $p, range(0, 9))]]];
        wp_get_ability('taxmod/apply')->execute(['changes' => $mehr]);
    };
    $messen = static function (): array {
        global $wpdb;
        // Stefan 30.12.: «Angekommen» lists orders; the purchase rows are the receipt of every arrived order, as the old list drew them.
        $heads  = array_map(static fn (): string => 'x', array_filter((new InboundService())->stageMap(current_time('Y-m-d')), static fn (array $at): bool => in_array(\TaxmodStock\Core\InboundStage::Arrived, $at[1], true)));
        $vorher = $wpdb->num_queries;
        $html   = (new StockPage())->receiptTable($heads, InboundPage::BACK, 'arrived');

        return [$wpdb->num_queries - $vorher, strlen($html), substr_count($html, 'taxmod-stock-purchase-')];
    };

    $zehnMehr('ca');
    $messen();
    // *D-1644 S1 (Prüftor 02.12.): the request's one door keeps the records it read until a write. The second measure follows the
    // write of ten purchases; the first one starts from the same state through a write to the records that changes nothing. Not a
    // further render: every render of the request numbers its dialogs on, and longer numbers cost bytes per row.*
    $GLOBALS['wpdb']->query('UPDATE ' . \Taxmod\WordPress\Persistence\Schema::table('node_records') . ' SET id = id WHERE 1 = 0');
    $eins = $messen();
    $zehnMehr('cb');
    $zwei = $messen();
    $pruefe($zwei[2] > $eins[2], 'ceilings: the second measure draws more purchase rows than the first');
    $jetzt = ['statements per further purchase row' => (int) ceil(($zwei[0] - $eins[0]) / 10), 'bytes per further purchase row' => (int) ceil(($zwei[1] - $eins[1]) / 10)];

    foreach (RECEIPT_CEILINGS as $was => $decke) {
        printf("       %-40s %6d  (ceiling %d)%s\n", $was, $jetzt[$was], $decke, $jetzt[$was] > $decke ? '  ← ROSE' : ($jetzt[$was] < $decke ? '  ← fell, the ceiling may follow' : ''));
        $pruefe($jetzt[$was] <= $decke, 'ceilings: ' . $was . ' at or under the ceiling');
    }

    printf("       «Angekommen» with %d purchase rows: %d statements, %d KB\n", $zwei[2], $zwei[0], intdiv($zwei[1], 1024));
}

// Load time 22.12. (Stefan «Ja, vor 1.0 umbauen»): «Eingebucht» and «Archiviert» build only the orders of the page shown. The page must
// read exactly as when the whole tab was built — the same rows in the same order, the same count, the same pages, the opened order first.
$viele = [];
foreach (range(1, 23) as $n) {
    // Some share a day: the higher id first, as the built list sorts them.
    $viele[] = ['op' => 'create_record', 'ref' => 'a' . $n, 'node' => (string) $r['ord']];
    $viele[] = ['op' => 'set_values', 'record' => '@a' . $n, 'values' => [(string) $r['label'] => '__Archiv ' . $n] + ($n === 7 ? [] : [(string) $r['o_best'] => sprintf('2003-%02d-%02d', 1 + $n % 5, 1 + $n % 3)])];
}
foreach (range(1, 12) as $n) {
    $viele[] = ['op' => 'create_record', 'ref' => 'b' . $n, 'node' => (string) $r['ord']];
    $viele[] = ['op' => 'set_values', 'record' => '@b' . $n, 'values' => [(string) $r['label'] => '__Gebucht ' . $n, (string) $r['o_stat'] => (string) $r['s_ganz'], (string) $r['o_ein'] => '2026-11-0' . (1 + $n % 4)] + ($n === 5 ? [] : [(string) $r['o_best'] => '2026-10-' . (10 + $n % 3)])];
}
$mehr = wp_get_ability('taxmod/apply')->execute(['changes' => $viele]);
$pruefe(is_array($mehr), 'load time: 23 more archived and 12 more booked orders' . (is_wp_error($mehr) ? ' — ' . $mehr->get_error_message() : ''));
$seiteMit = static function (array $get, string $switch): array {
    global $wpdb;
    update_option(InboundPage::PAGE_FIRST, $switch, false);
    $_GET = ['page' => InboundPage::PAGE] + $get;
    $vor  = (int) $wpdb->num_queries;
    // A dialog's and a form field's id count what the request drew before, so they are read without their number.
    $html = (string) preg_replace(['/(taxmod-dialog-[\w-]+?)-\d+"/', '/taxmod-form-field-\d+"/'], ['$1"', 'taxmod-form-field"'], (new InboundPage())->render());

    return [$html, (int) $wpdb->num_queries - $vor];
};
$gebucht = array_keys(array_filter((new InboundService())->stageMap(current_time('Y-m-d')), static fn (array $at): bool => in_array(InboundStage::Booked, $at[1], true)));
foreach ([['tab' => 'archived'], ['tab' => 'archived', 'paged' => '2'], ['tab' => 'archived', 'paged' => '3'], ['tab' => 'booked'], ['tab' => 'booked', 'paged' => '2'],
    ['tab' => 'booked', 'order' => (string) max($gebucht === [] ? [0] : $gebucht)], ['tab' => 'booked', 'order' => (string) min($gebucht === [] ? [0] : $gebucht), 'paged' => '2'],
    ['tab' => 'archived', 's' => 'Archiv 1'], ['tab' => 'archived', 'filter' => 'x']] as $get) {
    $get += ['per_page' => '10'];
    [$alt, $qAlt] = $seiteMit($get, '0');
    [$neu, $qNeu] = $seiteMit($get, '1');
    $was = http_build_query($get);
    if ($alt !== $neu && getenv('L1_DIFF')) {
        file_put_contents('/tmp/l1-alt.html', $alt);
        file_put_contents('/tmp/l1-neu.html', $neu);
    }
    $pruefe($alt === $neu && $alt !== '', "load time: «{$was}» reads the same when only its page is built ({$qAlt} → {$qNeu} statements)");
}
[$alle] = $seiteMit(['tab' => 'archived', 'per_page' => '50'], '1');
preg_match_all('/__Archiv (\d+)</', $alle, $folge);
// 2003-05-03 is the newest day; 19 and 4 share 2003-05-02, the later made first. «__Archiv 7» has no day and is not archived.
$pruefe(count($folge[1]) === 22 && $folge[1][0] === '14' && array_search('19', $folge[1], true) === array_search('4', $folge[1], true) - 1, 'load time: newest first, the later made first on the same day (' . implode(' ', $folge[1]) . ')');
delete_option(InboundPage::PAGE_FIRST);

// F59 (Earth 22.12., «Einlagern» without a material came back without a word): the row's «Einlagern» stays grey and says what is
// missing until a material is chosen in the row; the server refuses it with the notice — the real handler, its redirect caught.
// The row is drawn alike for both kinds of «Positionen»; checked once, in the aggregation run.
if ($kind === 'aggregation') {
    final class F59Redirect extends RuntimeException
    {
    }

    $ohne = wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'create_record', 'ref' => 'f59k', 'node' => (string) $r['pur']],
        ['op' => 'set_values', 'record' => '@f59k', 'values' => [(string) $r['label'] => '__Kauf ohne Material']],
        ['op' => 'create_record', 'ref' => 'f59o', 'node' => (string) $r['ord']],
        ['op' => 'set_values', 'record' => '@f59o', 'values' => [(string) $r['label'] => '__F59', (string) $r['o_best'] => '2026-12-20', (string) $r['o_ein'] => '2026-12-22',
            (string) $r['o_pos'] => ['values' => ['@f59k']]]],
    ]]);
    $f59k = (int) ($ohne['refs']['f59k'] ?? 0);
    $f59o = (int) ($ohne['refs']['f59o'] ?? 0);
    update_option(StockService::RECEIPT_INBOUND, (int) $r['ortRegal']);
    $zeile = (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $f59o, InboundPage::BACK, false, [], 'arrived');
    $pruefe($f59k > 0 && preg_match('#<button type="submit"[^>]*disabled data-taxmod-needs="thing\[' . $f59k . '\]"[^>]*value="positioneinlagern-' . $f59k . '"|<button type="submit"[^>]*value="positioneinlagern-' . $f59k . '"[^>]*disabled data-taxmod-needs="thing\[' . $f59k . '\]"#', $zeile) === 1
        && str_contains($zeile, 'erst Material'),
        'F59: without a material the row\'s «Einlagern» is grey until «thing[' . $f59k . ']» holds one, and its tooltip says what is missing');

    delete_transient(StockPage::NOTICE . get_current_user_id());
    $_POST = $_REQUEST = ['action' => StockPage::ACTION, '_wpnonce' => wp_create_nonce(StockPage::ACTION), 'booking' => 'positioneinlagern-' . $f59k,
        'order' => '0', 'stage' => 'arrived', 'order_of' => [$f59k => (string) $f59o], 'thing' => [$f59k => ''], 'model' => [$f59k => ''], 'quantity' => [$f59k => '1']];
    $weg = static fn (string $to): never => throw new F59Redirect($to);
    add_filter('wp_redirect', $weg, 1);
    $zurueck = '';

    try {
        (new StockPage())->handle();
    } catch (F59Redirect $redirect) {
        $zurueck = $redirect->getMessage();
    }

    remove_filter('wp_redirect', $weg, 1);
    $_POST = $_REQUEST = [];
    $gesagt = get_transient(StockPage::NOTICE . get_current_user_id());
    $pruefe(is_array($gesagt) && ($gesagt['type'] ?? '') === 'error' && str_contains((string) ($gesagt['text'] ?? ''), '#' . $f59k),
        'F59: the server refuses «Einlagern» without a material with an error naming the order item (' . (is_array($gesagt) ? (string) $gesagt['text'] : 'no notice') . ')');
    $_GET = $_REQUEST = [];
    wp_parse_str((string) wp_parse_url($zurueck, PHP_URL_QUERY), $_GET);
    $seite = $zurueck === '' ? '' : (str_contains($zurueck, 'page=' . InboundPage::PAGE) ? (new InboundPage())->render() : (string) (new StockPage())->render());
    $pruefe(str_contains($seite, 'notice-error') && str_contains($seite, '#' . $f59k), 'F59: the page it comes back to shows that notice (' . ($zurueck === '' ? 'no redirect' : (string) wp_parse_url($zurueck, PHP_URL_QUERY)) . ')');

    // F59 rest (coordinator 22.12.): «Angehakte einlagern …» with a ticked row without a material — the dialog names the row, the
    // booking takes the others and says which it left out; with only such rows ticked the refusal names them.
    $mit = wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'create_record', 'ref' => 'f59m', 'node' => (string) $r['pur']],
        ['op' => 'set_values', 'record' => '@f59m', 'values' => [(string) $r['label'] => '__Kauf mit Material', (string) $r['k_mod'] => (string) $r['kabel']]],
        ['op' => 'set_values', 'record' => (string) $f59o, 'values' => [(string) $r['o_pos'] => ['values' => [(string) $f59k, '@f59m']]]],
    ]]);
    $f59m = (int) ($mit['refs']['f59m'] ?? 0);
    $angekommen59 = (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $f59o, InboundPage::BACK, false, [], 'arrived');
    $pruefe($f59m > 0 && str_contains($angekommen59, 'Ohne Material nicht eingelagert: #' . $f59k . ' __Kauf ohne Material'),
        'F59: «Angehakte einlagern …» names the row still without a material as not put away');
    // The booking itself (the rest put away, the left-out named) runs in stock-check, whose fields book for real.

    // Stefan 30.12. («beim Einlagern … nicht die Frage nach dem Druck»): with a print service the row's «Put away» is a dialog with
    // its own print tick; without one it books straight away. A stand-in print service only — nothing is printed.
    $druckdienst = get_option(PrintService::OPTION, []);
    update_option(PrintService::OPTION, [], false);
    $direkt = (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $f59o, InboundPage::BACK, false, [], 'arrived');
    PrintService::addService('__bau30');
    $gefragt30 = (string) (new \ReflectionMethod(StockPage::class, 'receiptPositions'))->invoke(new StockPage(), $f59o, InboundPage::BACK, false, [], 'arrived');
    $pruefe(str_contains($direkt, 'value="positioneinlagern-' . $f59m . '"') && ! str_contains($direkt, 'taxmod-stock-store-ask-') && ! str_contains($direkt, 'name="print_store"'),
        'Stefan 30.12.: without a print service the row\'s «Put away» books straight away, no question');
    // Prüftor 30.12. (Earth r65): one question per form, not a dialog per row — store-ask.js opens it for the row.
    $pruefe(str_contains($gefragt30, 'value="positioneinlagern-' . $f59m . '"') && substr_count($gefragt30, 'id="taxmod-stock-store-ask-') === 1
        && substr_count($gefragt30, 'name="print_store"') === 1 && preg_match('/name="print_store"[^>]*checked/', $gefragt30) === 0,
        'Stefan 30.12.: with a print service the row\'s «Put away» opens the form\'s one question with the tick «Etikett drucken», off unless ticked');

    // The order item's own page: arrived, the overview's row with its acts; before it arrives only the jump to goods in.
    $vorher30 = wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'create_record', 'ref' => 'v30k', 'node' => (string) $r['pur']],
        ['op' => 'set_values', 'record' => '@v30k', 'values' => [(string) $r['label'] => '__Kauf unterwegs', (string) $r['k_mod'] => (string) $r['kabel']]],
        ['op' => 'create_record', 'ref' => 'v30o', 'node' => (string) $r['ord']],
        ['op' => 'set_values', 'record' => '@v30o', 'values' => [(string) $r['label'] => '__V30', (string) $r['o_best'] => '2026-12-20', (string) $r['o_pos'] => ['values' => ['@v30k']]]],
    ]]);
    $v30k = (int) ($vorher30['refs']['v30k'] ?? 0);
    $_GET = $_REQUEST = [];
    $angekommen30 = (array) $privat(new PurchasePage(), 'purchaseView', $f59m);
    $unterwegs30  = (array) $privat(new PurchasePage(), 'purchaseView', $v30k);
    $pruefe(str_contains((string) ($angekommen30['details'] ?? ''), 'value="positioneinlagern-' . $f59m . '"') && str_contains((string) ($angekommen30['details'] ?? ''), 'name="purchase_return"')
        && ! str_contains((string) ($angekommen30['bar'] ?? ''), 'Im Wareneingang einbuchen'),
        'Stefan 30.12.: an arrived order item\'s page shows its goods-in row with the overview\'s acts');
    $pruefe($v30k > 0 && ! str_contains((string) ($unterwegs30['details'] ?? ''), 'positioneinlagern-') && str_contains((string) ($unterwegs30['bar'] ?? ''), 'Im Wareneingang einbuchen'),
        'Stefan 30.12.: before it arrives the order item\'s page keeps only «Im Wareneingang einbuchen»');

    // A booking from that page goes back there; a tick left in another row's dialog prints nothing.
    $gerendert30 = null;
    $fang30 = static function (mixed $answer, array $labels) use (&$gerendert30): array {
        $gerendert30 = $labels;

        return ['labels' => count($labels)];
    };
    add_filter('taxmod_label_render', $fang30, 1, 2);
    $hier30 = PurchasePage::url(['kauf' => (string) $f59m]);
    $_POST = $_REQUEST = ['action' => StockPage::ACTION, '_wpnonce' => wp_create_nonce(StockPage::ACTION), 'booking' => 'positioneinlagern-' . $f59m,
        'order' => '0', 'multi' => '1', 'stage' => 'arrived', 'order_of' => [$f59m => (string) $f59o, $f59k => (string) $f59o],
        'thing' => [$f59m => (string) $r['kabel']], 'model' => [$f59m => (string) $r['kabel']], 'quantity' => [$f59m => '1'],
        'print_labels' => '1', 'purchase_return' => rawurlencode($hier30)];
    add_filter('wp_redirect', $weg, 1);
    $zurueck = '';

    try {
        (new StockPage())->handle();
    } catch (F59Redirect $redirect) {
        $zurueck = $redirect->getMessage();
    }

    remove_filter('wp_redirect', $weg, 1);
    remove_filter('taxmod_label_render', $fang30, 1);
    $_POST = $_REQUEST = [];
    delete_transient(StockPage::NOTICE . get_current_user_id());
    $pruefe($zurueck !== '' && str_contains($zurueck, 'kauf=' . $f59m) && str_contains($zurueck, 'page=' . (string) (wp_parse_url($hier30, PHP_URL_QUERY) ? (wp_parse_args((string) wp_parse_url($hier30, PHP_URL_QUERY))['page'] ?? '') : '')), 'Stefan 30.12.: a booking from the order item\'s page comes back there (' . ($zurueck === '' ? 'no redirect' : $zurueck) . ')');
    $pruefe($gerendert30 === null, 'Prüftor 30.12.: the row\'s booking prints only with its question\'s tick, never with the bulk one');
    update_option(PrintService::OPTION, $druckdienst, false);
    delete_option(StockService::RECEIPT_INBOUND);
}

// D-1487: «Plattform» becomes a reference to the firm — the code goes live first, the data after; both must read alike.
$vorText = (new InboundService())->orderFacts($r['o2']);
$umbau   = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'set_kind', 'node' => $r['ord'], 'field' => $r['o_plat'], 'kind' => 'aggregation'],
    ['op' => 'retarget_field', 'node' => $r['ord'], 'field' => $r['o_plat'], 'target' => $r['firm'], 'drop_values' => true],
    ['op' => 'set_values', 'record' => (string) $r['o2'], 'values' => [(string) $r['o_plat'] => (string) $r['ali']]],
]]);
$pruefe(is_array($umbau), 'D-1487: «Plattform» points at the firm' . (is_wp_error($umbau) ? ' — ' . $umbau->get_error_message() : ''));
$verweis = new StockService();
$alsVerweis = (new InboundService($verweis))->orderFacts($r['o2']);
$pruefe($vorText['link'] !== null && $alsVerweis['link'] === $vorText['link'], 'D-1487: the order link stays the same once the platform is the firm (' . ($alsVerweis['link'] ?? 'none') . ')');
$pruefe($alsVerweis['platform'] === '__Ali', 'D-1487: the order names the firm by its word, not its id (' . $alsVerweis['platform'] . ')');
$pruefe($verweis->platformValue('__ALI') === (string) $r['ali'] && $verweis->platformValue('__nobody') === null, 'D-1487: «Als bestellt» writes the firm\'s id, and nothing for a name no firm has');

// Stefan 22.12. (card «Kopieren jetzt, KI nach 1.0», buzzer 5 V bought as 3 V): a similar material copied and assigned in the row.
$pruefe(str_contains($receiptForm, 'value="ask:taxmod-stock-copy-assign-') && preg_match('/value="kopiezuweisen" form="[^"]+" disabled data-taxmod-needs="copyfrom"/', $receiptForm) === 1
    && substr_count($receiptForm, 'name="copyname"') === 1, 'Stefan 22.12.: «Copy similar material …» is one choice of the receipt\'s bulk bar, grey until a material is chosen');

// Stefan 22.12. (Aktionen-Matrix 1–3): the bulk acts of «Eingebucht» do what each row does, on the ticked order items only.
// o9's two order items booked in by one receipt Vorgang, as o8's (the reduced model here has no place on a line).
$teile = ['posT' => [(string) $r['p_lot'] => '@lotT', (string) $r['p_menge'] => '1'], 'posU' => [(string) $r['p_lot'] => '@lotU', (string) $r['p_menge'] => '1']];
$beide = wp_get_ability('taxmod/write-data')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'lotT', 'node' => (string) $r['lot']],
    ['op' => 'set_values', 'record' => '@lotT', 'values' => [(string) $r['l_mat'] => (string) $r['et4000'], (string) $r['l_dat'] => '2026-12-22', (string) $r['l_zust'] => (string) $r['z_neu'], (string) $r['l_kauf'] => (string) $r['kaufT']]],
    ['op' => 'create_record', 'ref' => 'lotU', 'node' => (string) $r['lot']],
    ['op' => 'set_values', 'record' => '@lotU', 'values' => [(string) $r['l_mat'] => (string) $r['kabel'], (string) $r['l_dat'] => '2026-12-22', (string) $r['l_zust'] => (string) $r['z_neu'], (string) $r['l_kauf'] => (string) $r['kaufU']]],
    // D-1097: as a composition the Vorgang holds its lines as parts, otherwise it names line records.
    ...($kind === 'composition' ? [] : array_merge(...array_map(static fn (string $ref, array $values): array => [
        ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $r['vp']],
        ['op' => 'set_values', 'record' => '@' . $ref, 'values' => $values],
    ], array_keys($teile), $teile))),
    ['op' => 'create_record', 'ref' => 'vg9', 'node' => (string) $r['vg']],
    ['op' => 'set_values', 'record' => '@vg9', 'values' => [(string) $r['v_art'] => (string) $r['a_we'], (string) $r['v_best'] => (string) $r['o9'],
        (string) $r['v_pos'] => $kind === 'composition' ? $teile : ['values' => ['@posT', '@posU']]]],
]]);
$gebucht = is_array($beide);
$pruefe($gebucht, 'Stefan 22.12.: «Eingebucht» bulk acts — o9 booked in for the test' . (is_wp_error($beide) ? ' (' . $beide->get_error_message() . ')' : ''));

if ($gebucht) {
    $seite = $eingebucht();
    $pruefe(str_contains($seite, 'value="eingangsammelumbuchen"') && str_contains($seite, 'value="eingangetiketten"') && str_contains($seite, 'wieder aus dem Bestand'),
        'Stefan 22.12.: «Eingebucht» offers «Umbuchen nach …» and «Etiketten drucken …» for the ticked order items, «Wareneingang rückgängig …» still warns');

    // «Umbuchen nach …» (one Vorgang, never a reserved lot) is checked in stock-check, whose model books places; the guard in ReservedPlacesTest.
    $pruefe(str_contains($quelle('WordPress/StockService.php'), '$this->reservedPlaces()->checkBulkTransfer($lotsAt, $this->boundLots());'),
        'Stefan 22.12.: bulk «Umbuchen nach …» goes through the guard against project boxes and reservations');

    // «Etiketten drucken …»: by print rule; without a print service nothing goes out and the notice says so — never «Booked in».
    $druckdienst = get_option(PrintService::OPTION, []);
    update_option(PrintService::OPTION, [], false);
    $gerendert = null;
    set_transient(StockPage::NOTICE . get_current_user_id(), ['type' => 'success', 'text' => 'Labels.'], 60);
    $privat(new StockPage(new StockService()), 'printReceivedLabels', [$r['kaufU']], false);
    $gesagt = $hinweis();
    $pruefe($gerendert === null && str_contains($gesagt, 'Kein Etikett gedruckt') && ! str_contains($gesagt, 'Eingebucht, aber'),
        'Stefan 22.12.: bulk «Etiketten drucken …» without a print service prints nothing and says so (' . $gesagt . ')');
    update_option(PrintService::OPTION, $druckdienst, false);

    // «Wareneingang rückgängig …» on «Eingebucht»: only the ticked order item; its order's other one stays booked.
    $_POST = ['purchases' => [$r['kaufT']], 'order_of' => [$r['kaufT'] => $r['o9'], $r['kaufU'] => $r['o9']], 'stage' => InboundStage::Booked->value];
    $zurueck = $privat(new StockPage(new StockService()), 'unbookOrders');
    $nach9   = new InboundService();
    $pruefe(in_array($r['kaufT'], $zurueck['done'], true) && ! in_array($r['kaufU'], $zurueck['done'], true) && $nach9->lotsOf($r['kaufU']) !== [],
        'Stefan 22.12.: bulk «Wareneingang rückgängig …» on «Eingebucht» takes back only the ticked order item, the other stays booked');
    $_POST = [];
}

update_option('taxmod_import_targets', ['order_fields' => ['received_at' => 0]]);

try {
    (new InboundService())->orders();
    // The defaults of the modeller fill a role the stored map leaves out; only a zero is missing on purpose.
    $pruefe(false, 'a missing order field is named');
} catch (StockError $e) {
    $pruefe($e->reason === 'no_import_targets' && $e->detail === 'received_at', 'a missing order field is named');
}

$nachher = $draussen();
$pruefe($nachher === $vorher, "nothing of this run is visible outside it ({$vorher} before, {$nachher} after) — the bracket held");

echo $fehler === 0 ? "inbound-check: all green ({$kind})\n" : "inbound-check: {$fehler} FAILED ({$kind})\n";
exit($fehler === 0 ? 0 : 1);
