<?php declare(strict_types=1);

/**
 * D-1656: «Menge» becomes a unit value and every stock stays as it was.
 *
 * Builds the shared test structure with plain numbers, books a material counted in pieces and one counted in millilitres, then
 * converts through `taxmod-stock/convert-quantities`: dry_run writes nothing; the real run gives each line its material's unit and
 * prefix, «Stück» otherwise, and every stock reads the same; a new booking writes a part; the inventory dialog preselects the unit;
 * a second run (D-1667) takes the Käufe-«Anzahl» in Stück and reads every purchase as before; a third is refused; undo_act brings
 * back the numbers.
 *
 *     php scripts/dev/quantity-conversion-check.php [path/to/wordpress]
 */

$kind      = 'composition';
$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Persistence\UnitScaffold;
use TaxmodStock\Core\InventoryRow;
use TaxmodStock\Core\NewThing;
use TaxmodStock\Core\Purpose;
use TaxmodStock\WordPress\QuantityConversionAbility;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

putenv('TAXMOD_STOCK_QUANTITY');
require __DIR__ . '/lib/struktur.php';

$door     = ModelDoor::shared();
$units    = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'base_units', 0);
$prefixes = (int) get_option(UnitScaffold::NODE_OPTION_PREFIX . 'prefixes', 0);
$milli    = 0;

foreach ($door->factorsOf(array_keys($door->children($prefixes))) as $id => $factor) {
    $milli = abs($factor - 0.001) < 1e-12 ? $id : $milli;
}

$einheiten = $apply([
    ['op' => 'create_node', 'ref' => 'st', 'name' => '__qc Stück', 'parent' => $units, 'class' => 'Unit'],
    ['op' => 'create_node', 'ref' => 'l', 'name' => '__qc Liter', 'parent' => $units, 'class' => 'Unit'],
    $field('m_einh', $r['mat'], 'Basiseinheit', $units, 'aggregation', '0..1'),
    $field('m_vors', $r['mat'], 'Basiseinheit-Vorsatz', $prefixes, 'aggregation', '0..1'),
]);
$pruefe($milli > 0 && isset($einheiten['refs']['l']), 'test units and the Lager unit fields are there');

$struktur['fields']['lager_unit']   = (int) $einheiten['refs']['m_einh'];
$struktur['fields']['lager_prefix'] = (int) $einheiten['refs']['m_vors'];
$struktur['values']['unit_piece']   = (int) $einheiten['refs']['st'];
update_option(StockService::OPTION, $struktur);

$antwort = (new StockService())->bookInventory([
    new InventoryRow(null, new NewThing($r['teile'], '__qc Widerstand'), '__qc Widerstand', '40', null, ''),
    new InventoryRow(null, new NewThing($r['teile'], '__qc Flussmittel'), '__qc Flussmittel', '500', null, ''),
], '2026-12-02', 'Inventur');
$neu = array_values(array_filter($antwort['refs'] ?? [], static fn (string $ref): bool => $ref[0] === 'd', ARRAY_FILTER_USE_KEY));
[$stueck, $fluss] = [(int) ($neu[0] ?? 0), (int) ($neu[1] ?? 0)];
$lager = $apply([['op' => 'create_record', 'ref' => 'v', 'node' => $r['mat'], 'values' => [
    (string) $r['m_ding'] => (string) $fluss, (string) $einheiten['refs']['m_einh'] => (string) $einheiten['refs']['l'], (string) $einheiten['refs']['m_vors'] => (string) $milli,
]]]);
(new StockService())->bookConsumption($stueck, null, '15', Purpose::none(), '2026-12-02', 'Verbrauch');
(new StockService())->bookConsumption($fluss, null, '120', Purpose::none(), '2026-12-02', 'Verbrauch');

$s = new StockService();
$pruefe($stueck > 0 && $fluss > 0 && isset($lager['refs']['v']) && $s->ledger()->stockOf($stueck) === 25.0 && $s->ledger()->stockOf($fluss) === 380.0, 'before: 25 pieces and 380 ml, as plain numbers');

$ability = new QuantityConversionAbility();
$probe   = $ability->answer(['dry_run' => true, 'backup' => false]);
$pruefe(is_array($probe) && $probe['fits'] === true && ($probe['fields']['line_quantity']['values'] ?? 0) === 4 && ($probe['fields']['line_quantity']['prefix'] ?? 0) === 2, 'dry_run fits and counts four quantities, two in millilitres' . (is_wp_error($probe) ? ': ' . $probe->get_error_message() : ' ' . json_encode($probe)));
$pruefe(! (new StockService())->quantityParts()->isAmount($r['p_menge']), 'and writes nothing');

$lauf = $ability->run(['dry_run' => false, 'backup' => false]);
$last = $ability->run(['last' => true]);
$pruefe(is_array($last) && ($last['state'] ?? '') === 'done' && ($last['answer']['act'] ?? -1) === ($lauf['act'] ?? -2), 'the answer is kept: «last» reads it without running (a connector that gave up at 60 s)');
$pruefe(is_array($lauf) && $lauf['act'] > 0 && ($lauf['stock_equal'] ?? false) === true, 'the conversion is one act and every stock reads the same' . (is_wp_error($lauf) ? ': ' . $lauf->get_error_message() : ' ' . json_encode($lauf)));

$s     = new StockService();
$lines = $s->table('line');
$pruefe($s->quantityParts()->isAmount($r['p_menge']) && $s->ledger()->stockOf($stueck) === 25.0 && $s->ledger()->stockOf($fluss) === 380.0, 'after: still 25 pieces and 380 ml');

$raw   = $door->valuesOf($lines->ids());
$parts = $door->unitValueParts(array_map(static fn (array $values): int => (int) ($values[$r['p_menge']][0] ?? 0), $raw));
$units = [];

foreach ($parts as $part) {
    $units[$part['unit'] . '/' . $part['prefix']] = ($units[$part['unit'] . '/' . $part['prefix']] ?? 0) + 1;
}

$pruefe($units === [$einheiten['refs']['st'] . '/0' => 2, $einheiten['refs']['l'] . '/' . $milli => 2], 'each line has its material\'s unit — Stück without one, ml for the flux ' . json_encode($units));

(new StockService())->bookConsumption($fluss, null, '80', Purpose::none(), '2026-12-02', 'Verbrauch');
$s = new StockService();
$pruefe($s->ledger()->stockOf($fluss) === 300.0, 'a booking after the act writes a part: 300 ml left');

// Live 04.12. (book-transfer/book-correction refused, «already holds part … write it with part key "0"»): a new line's quantity part
// already holds the default unit of the unit value (D-541); the booking writes into that part instead of a second one.
[, $einheitFeld] = $door->unitValueFields();
$vorgabe = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_record', 'ref' => 'vg', 'node' => $door->targetOf($r['p_menge']), 'record_type' => 'default',
    'values' => [(string) $einheitFeld => (string) $einheiten['refs']['st']]]]]);
$fehlerText = '';

try {
    (new StockService())->bookConsumption($fluss, null, '50', Purpose::none(), '2026-12-02', 'Verbrauch');
} catch (\Throwable $e) {
    $fehlerText = $e->getMessage();
}

$s = new StockService();
$pruefe(! is_wp_error($vorgabe) && $fehlerText === '' && $s->ledger()->stockOf($fluss) === 250.0,
    'Live 04.12.: with a default unit on the unit value a booking still writes its line — 250 ml left' . (is_wp_error($vorgabe) ? ' (default: ' . $vorgabe->get_error_message() . ')' : '') . ($fehlerText === '' ? '' : ' (' . $fehlerText . ')'));
if (! is_wp_error($vorgabe)) {
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'delete_record', 'record' => (int) ($vorgabe['refs']['vg'] ?? 0)]]]);
}

$_GET = ['page' => 'taxmod-stock'];
$controls = $s->countControls('zaehl', null, $fluss);
$pruefe(str_contains($controls['quantity'], 'value="' . $einheiten['refs']['l'] . '" selected') || str_contains($controls['quantity'], "value='" . $einheiten['refs']['l'] . "' selected"), 'the inventory dialog preselects the material\'s unit');

// Live-Check 03.12.: the inventory's bulk table drew its empty row with «Gramm» and «Australian Dollar» — the first entries of the sorted
// lists (D-1658) — because nothing was offered: «Stück» and the site's currency stand preselected.
$selected = static fn (string $html, int $id): bool => preg_match('/value=["\']' . $id . '["\'][^>]*selected/', $html) === 1;
$waehrungen = array_keys($door->children($door->targetOf(4236)));
$waehrung   = (int) (end($waehrungen) ?: 0);
$struktur['values']['currency_default'] = $waehrung;
update_option(StockService::OPTION, $struktur);
$leer     = (new StockService())->countControls('rows[0]');
$pruefe($selected($leer['quantity'], (int) $einheiten['refs']['st']) && ($waehrung === 0 || ($selected($leer['value'], (int) $waehrung) && $selected($leer['total'], (int) $waehrung))),
    'an empty inventory row offers «Stück» and the site\'s currency, not the first of the list' . ($waehrung === 0 ? ' (no currency in the test structure)' : ''));

// D-1667: a second run takes the Käufe-«Anzahl» into the same element, every number as «Stück»; a third is refused.
$k_anz   = (int) $struktur['fields']['purchase_quantity'];
$vorher  = array_filter(array_map(static fn (array $v): ?string => $v[$k_anz][0] ?? null, $door->valuesOf((new StockService())->table('purchase')->ids())));
$zweit   = $ability->answer(['dry_run' => true, 'backup' => false]);
$pruefe(is_array($zweit) && $zweit['fits'] === true && ($zweit['fields']['purchase_quantity']['values'] ?? 0) === count($vorher) && ! isset($zweit['fields']['line_quantity']),
    'a second dry_run takes only the purchase quantities (' . count($vorher) . ')' . (is_wp_error($zweit) ? ': ' . $zweit->get_error_message() : ' ' . json_encode($zweit)));
$zweitLauf = $ability->run(['dry_run' => false, 'backup' => false]);
$pruefe(is_array($zweitLauf) && ($zweitLauf['act'] ?? 0) > 0 && ($zweitLauf['stock_equal'] ?? false) === true && isset($zweitLauf['read_equal']['purchase_quantity']),
    'the second run is one act; stock, purchase quantities and landed prices read the same' . (is_wp_error($zweitLauf) ? ': ' . $zweitLauf->get_error_message() : ' ' . json_encode($zweitLauf)));
$s         = new StockService();
$nachher   = $s->table('purchase');
$gleich    = true;

foreach ($vorher as $kauf => $zahl) {
    $gleich = $gleich && (float) $nachher->first((int) $kauf, $k_anz) === (float) $zahl;
}

$teile = $door->unitValueParts(array_map(static fn (array $v): int => (int) ($v[$k_anz][0] ?? 0), $door->valuesOf(array_keys($vorher))));
$pruefe($s->quantityParts()->isAmount($k_anz) && $gleich && array_unique(array_column($teile, 'unit')) === [(int) $einheiten['refs']['st']], 'each purchase quantity reads as before, as a part in Stück');

$wieder = $ability->answer(['dry_run' => true, 'backup' => false]);
$pruefe(is_wp_error($wieder), 'a third conversion is refused');

$zurueck2 = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => (int) ($zweitLauf['act'] ?? 0)]]]);
$s        = new StockService();
$pruefe(! is_wp_error($zurueck2) && ! $s->quantityParts()->isAmount($k_anz) && (float) $s->table('purchase')->first((int) array_key_first($vorher), $k_anz) === (float) reset($vorher),
    'D-1611: undo_act of the second run brings back the purchase numbers' . (is_wp_error($zurueck2) ? ' (' . $zurueck2->get_error_message() . ')' : ''));

$zurueck = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => (int) ($lauf['act'] ?? 0)]]]);
$s       = new StockService();
$pruefe(is_wp_error($zurueck) || ! $s->quantityParts()->isAmount($r['p_menge']), 'undo_act refuses while a later booking stands on the parts, or brings back the numbers' . (is_wp_error($zurueck) ? ' (' . $zurueck->get_error_message() . ')' : ''));

echo $fehler === 0 ? "\nAll checks passed.\n" : "\n$fehler check(s) FAILED.\n";
exit($fehler === 0 ? 0 : 1);
