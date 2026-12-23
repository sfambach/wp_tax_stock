<?php declare(strict_types=1);

/**
 * Ablauf-Test Verkauf 23.12. (VK03 booked 0 of 3, Blocker): a sale books free stock before stock lying in a place reserved
 * for another Bezug. Against a real database, through the stock's filters: an OLDER lot in a box reserved for a project, a
 * NEWER lot on a free place of the same material.
 *
 *     php scripts/dev/sale-lots-order-check.php [path/to/wordpress]
 *
 * - `taxmod_stock_lots_of` answers the free lot first, the reserved one after it; the stock's own lot list (lotsWithRest,
 *   the chooser) keeps oldest first.
 * - The sale books the first lot it is given; the reserved lot itself is still refused with its reason (the lock stays).
 * - Where only reserved stock is left, it is still answered, so the sale says why it cannot book.
 *
 * Uses the modeller's no-write bracket: nothing survives the run (WP_ROOT, TAXMOD_ROOT). Exit 2 «nichts geprüft» where the
 * structure cannot be set up. On main the first check is red.
 */

$kind      = 'composition';
$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InventoryRow;
use TaxmodStock\Core\NewThing;
use TaxmodStock\Core\Purpose;
use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was, string $detail = '') use (&$fehler): void {
    printf("  %s %s%s\n", $gut ? "ok  " : "FAIL", $was, $gut || $detail === "" ? "" : " — " . $detail);
    $fehler += $gut ? 0 : 1;
};

$nichtsGeprueft = static function (string $warum): never {
    echo "NICHTS GEPRÜFT: {$warum}\n";
    exit(2);
};

require __DIR__ . '/lib/struktur.php';

$extra = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'proj', 'name' => '__Projekte', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'auf', 'name' => '__Aufträge', 'parent' => $r['stock']],
    $field('lo_proj', $r['lo'], 'Projekt', '@proj', 'aggregation', '0..1'),
    $field('lo_res', $r['lo'], 'reserviert für Produktion', $bool, 'composition', '1..1'),
    ['op' => 'create_record', 'ref' => 'atari', 'node' => '@proj'],
    ['op' => 'set_values', 'record' => '@atari', 'values' => [(string) $r['label'] => '__Atari']],
    ['op' => 'create_record', 'ref' => 'andere', 'node' => '@proj'],
    ['op' => 'set_values', 'record' => '@andere', 'values' => [(string) $r['label'] => '__Anderes Projekt']],
    ['op' => 'create_record', 'ref' => 'a1', 'node' => '@auf'],
    ['op' => 'set_values', 'record' => '@a1', 'values' => [(string) $r['label'] => '__Auftrag 1']],
    ['op' => 'create_record', 'ref' => 'a2', 'node' => '@auf'],
    ['op' => 'set_values', 'record' => '@a2', 'values' => [(string) $r['label'] => '__Auftrag 2']],
]]);

if (is_wp_error($extra)) {
    $nichtsGeprueft('project, orders and the flag could not be set up — ' . $extra->get_error_message());
}

$x = (array) ($extra['refs'] ?? []);

foreach (['proj', 'lo_proj', 'lo_res', 'atari', 'andere', 'a1', 'a2'] as $ref) {
    if ((int) ($x[$ref] ?? 0) <= 0) {
        $nichtsGeprueft("the set-up gave no «{$ref}»");
    }
}

// The roles go in by key, over whatever an older stored structure named for them (Prüftor 22.11.: role mismatch on a test database).
$struktur['nodes']['project']            = (int) $x['proj'];
$struktur['fields']['location_project']  = (int) $x['lo_proj'];
$struktur['fields']['location_reserved'] = (int) $x['lo_res'];
update_option(StockService::OPTION, $struktur);
$gelesen = (new StockService())->structure();

foreach (['location_project', 'location_reserved', 'location_parent', 'location_movable', 'transaction_reference', 'line_reverses', 'line_thing'] as $role) {
    if (! $gelesen->hasField($role) || $gelesen->field($role) !== (int) $struktur['fields'][$role]) {
        $nichtsGeprueft("the stock does not read the field role «{$role}» as set up here");
    }
}

foreach (['project', 'location', 'transaction', 'line', 'lot'] as $role) {
    if (! $gelesen->hasNode($role) || $gelesen->node($role) !== (int) $struktur['nodes'][$role]) {
        $nichtsGeprueft("the stock does not read the node role «{$role}» as set up here");
    }
}

if (! $gelesen->hasValue('kind_reservation') || ! $gelesen->hasValue('kind_transfer')) {
    $nichtsGeprueft('the stock knows no kind «Reservierung» or «Umbuchung»');
}

[$atari, $andere, $a1, $a2] = [(int) ($x['atari'] ?? 0), (int) ($x['andere'] ?? 0), (int) ($x['a1'] ?? 0), (int) ($x['a2'] ?? 0)];
try {
    $box   = (int) ((new StockService())->createPlace('__SL Gebinde', $r['lager'], true, $atari, true)['refs']['ort'] ?? 0);
    $neu   = (new StockService())->bookInventory([new InventoryRow(null, new NewThing($r['teile'], '__SL Riser'), '__SL Riser', '3', null, '')], '2026-11-22', 'Inventur');
    $thing = (int) ($neu['refs']['d1'] ?? 0);
    $s     = new StockService();
    $lot   = (int) ($s->ledger()->lotsOf($thing)[0] ?? 0);
    $from  = (int) array_key_first($s->ledger()->placesOf($lot));
    $s->moveLot($lot, $from, $box, '3', '2026-11-22', 'Umbuchung ins Gebinde');
} catch (StockError $e) {
    $nichtsGeprueft('the box could not be set up — ' . $e->reason . ' ' . $e->getMessage());
} catch (\Throwable $e) {
    $nichtsGeprueft('the box could not be set up — ' . $e->getMessage());
}

$s     = new StockService();

if ($box <= 0 || $thing <= 0 || $lot <= 0) {
    $nichtsGeprueft('the box or its 3 pieces could not be set up');
}


// The newer lot, free on the store's place.
try {
    (new StockService())->bookInventory([new InventoryRow($thing, null, '__SL', '2', null, '')], '2026-11-23', 'Inventur');
} catch (\Throwable $e) {
    $nichtsGeprueft('the free lot could not be set up — ' . $e->getMessage());
}

$s    = new StockService();
$frei = (int) max(array_diff($s->ledger()->lotsOf($thing), [$lot]));
$platzFrei = (int) array_key_first($s->ledger()->placesOf($frei));

if ($frei <= 0 || $s->reservedPlaces()->reservingPlaceOf($platzFrei) !== null) {
    $nichtsGeprueft('the free lot is not on a free place');
}

$pruefe($s->reservedPlaces()->reservingPlaceOf($box) === $box && $s->ledger()->restAt($lot, $box) === 3.0 && $lot < $frei, 'set-up: older lot #' . $lot . ' (3) in the reserved box, newer lot #' . $frei . ' (2) free');

$antwort = apply_filters(Plugin::LOTS_OF, null, ['materials' => [$thing]]);
$pruefe(is_array($antwort) && array_keys($antwort[$thing] ?? []) === [$frei, $lot], 'lots_of: the free lot first, the reserved one after it', wp_json_encode($antwort));
$pruefe(is_array($antwort) && ($antwort[$thing][$lot] ?? 0.0) === 3.0 && ($antwort[$thing][$frei] ?? 0.0) === 2.0, 'lots_of: the rests are unchanged');
$pruefe(array_keys((new StockService())->lotsWithRest([$thing])[$thing] ?? []) === [$lot, $frei], 'lotsWithRest (the stock\'s own lists) stays oldest first');

// The sample's sales are its parts (rolled back with the rest).
$verkauf = (int) (wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'v', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@v', 'values' => [(string) $r['label'] => '__SL Verkauf']],
]])['refs']['v'] ?? 0);
update_option(StockService::OPTION, array_replace_recursive((array) get_option(StockService::OPTION, []), ['nodes' => ['sale' => $r['teile']]]));

$erster = is_array($antwort) ? (int) array_key_first($antwort[$thing] ?? []) : 0;
$gebucht = apply_filters(Plugin::BOOK_SALE, null, ['sale' => $verkauf, 'lines' => [$erster => '1'], 'date' => '2026-11-24', 'title' => '__SL Verkauf']);
$s = new StockService();
$pruefe(is_int($gebucht) && $s->ledger()->restOf($frei) === 1.0 && $s->ledger()->restAt($lot, $box) === 3.0, 'the sale books the first lot it is given: the free one, the box keeps its 3', is_wp_error($gebucht) ? $gebucht->get_error_message() : '');

$gesperrt = apply_filters(Plugin::BOOK_SALE, null, ['sale' => $verkauf, 'lines' => [$lot => '1'], 'date' => '2026-11-24', 'title' => '__SL Verkauf']);
$pruefe($gesperrt instanceof WP_Error && (new StockService())->ledger()->restAt($lot, $box) === 3.0, 'the lock stays: the reserved lot itself is refused with its reason', $gesperrt instanceof WP_Error ? $gesperrt->get_error_code() . ' «' . $gesperrt->get_error_message() . '»' : 'accepted');

// Only reserved stock left: still answered, so the sale names its reason instead of «no stock».
apply_filters(Plugin::BOOK_SALE, null, ['sale' => $verkauf, 'lines' => [$frei => '1'], 'date' => '2026-11-24', 'title' => '__SL Verkauf']);
$nur = apply_filters(Plugin::LOTS_OF, null, ['materials' => [$thing]]);
$pruefe(is_array($nur) && array_keys($nur[$thing] ?? []) === [$lot], 'only reserved stock left: lots_of still answers it (the sale refuses with the reason)', wp_json_encode($nur));

echo $fehler === 0 ? "green\n" : "{$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
