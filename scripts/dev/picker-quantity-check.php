<?php declare(strict_types=1);

/**
 * Stefan 30.12.2026 (Fertigung › Bau, FS1 «später bestücken»): «Wie viel Stück würde er hier denn ins Gebinde buchen? … Da sollten
 * wir eine Zahl angeben» — a picker asked with a quantity sends `{name}[quantity]`, prefilled, from the modeller whose tree dialog
 * shows it; below that modeller no amount field. «du hast recht ist die falsche sicherung» — a hit of another Bauform than the
 * wanted material carries a `note`, one of the same Bauform none.
 *
 *     php scripts/dev/picker-quantity-check.php [path/to/wordpress]
 *
 * Against a real WordPress; runs inside the modeller's no-write clamp: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InventoryRow;
use TaxmodStock\WordPress\Admin\MaterialPicker;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

/**
 * @param list<string> $chips
 * @param list<int>    $preferred
 * @return list<array<string, mixed>> the picker's hits
 */
$search = static function (array $chips, array $preferred): array {
    $_GET = ['term' => '', 'chips' => $chips, 'preferred' => implode(',', $preferred), 'stock' => '1', 'where' => '1', '_ajax_nonce' => wp_create_nonce(StockPage::THING_SEARCH)];
    $_REQUEST = $_GET;
    add_filter('wp_doing_ajax', '__return_true');
    add_filter('wp_die_ajax_handler', static fn (): callable => static function (): void { throw new RuntimeException('die'); });
    ob_start();

    try {
        (new StockPage())->thingSearch();
    } catch (RuntimeException) {
    }

    $answer = json_decode((string) ob_get_clean(), true);
    remove_all_filters('wp_die_ajax_handler');
    remove_filter('wp_doing_ajax', '__return_true');

    return array_values((array) ($answer['data'] ?? []));
};

$teile = (int) $r['teile'];
$bf    = $apply([
    ['op' => 'create_node', 'ref' => 'root', 'name' => '__Bauformen', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'smd', 'name' => '__1812', 'parent' => '@root'],
    ['op' => 'create_node', 'ref' => 'tht', 'name' => '__radial RM 5 mm', 'parent' => '@root'],
])['refs'] ?? [];
$feld  = (int) ($apply([['op' => 'add_field', 'ref' => 'f', 'node' => (string) $teile, 'name' => '__Bauform', 'target' => (int) $bf['root'], 'kind' => 'aggregation', 'multiplicity' => '0..1']])['refs']['f'] ?? 0);
$opt   = get_option('taxmod_stock_structure');
if (is_array($opt)) {
    $opt['fields']['thing_form'] = $feld;
    update_option('taxmod_stock_structure', $opt);
}

$s      = new StockService();
$wanted = $s->createThing('__PTC · 500 mA · 1812', $teile);
$same   = $s->createThing('__PTC · 500 mA · 1812 · Probe', $teile);
$other  = $s->createThing('__PTC · 500 mA · radial', $teile);
$apply([
    ['op' => 'set_values', 'record' => (string) $wanted, 'values' => [(string) $feld => (string) $bf['smd']]],
    ['op' => 'set_values', 'record' => (string) $same, 'values' => [(string) $feld => (string) $bf['smd']]],
    ['op' => 'set_values', 'record' => (string) $other, 'values' => [(string) $feld => (string) $bf['tht']]],
]);
(new StockService())->bookInventory([
    new InventoryRow($same, null, '__PTC gleich', '5', null, ''),
    new InventoryRow($other, null, '__PTC radial', '40', null, ''),
], '2026-12-30', 'Inventur');

echo "Another Bauform says so\n";
$hits = [];
foreach ($search(['__PTC', '500 mA'], [$wanted]) as $hit) {
    $hits[(int) $hit['id']] = $hit;
}
$pruefe(isset($hits[$other]) && str_contains((string) ($hits[$other]['note'] ?? ''), '__radial RM 5 mm') && str_contains((string) ($hits[$other]['note'] ?? ''), '__1812'),
    'a hit of another Bauform than the wanted material carries «note» naming both');
$pruefe(isset($hits[$same]) && ! isset($hits[$same]['note']), 'a hit of the same Bauform carries no note');
$pruefe(array_filter($search(['__PTC', '500 mA'], []), static fn (array $hit): bool => isset($hit['note'])) === [], 'without a wanted material no hit carries a note');

echo "The quantity\n";
$pruefe(! MaterialPicker::takesQuantity('1.9.28') && MaterialPicker::takesQuantity(TaxmodStock\WordPress\Plugin::BROWSE_QUANTITY_MODELLER),
    'below BROWSE_QUANTITY_MODELLER the tree dialog takes no quantity, from it on it does');
$with    = (string) apply_filters('taxmod_stock_material_picker', '', ['key' => 'q1', 'name' => 'assign', 'preferred' => [$wanted], 'quantity' => 1.0, 'unit' => 'Stück']);
$without = (string) apply_filters('taxmod_stock_material_picker', '', ['key' => 'q2', 'name' => 'wahl']);
if (MaterialPicker::takesQuantity((string) \Taxmod\WordPress\Plugin::VERSION)) {
    $pruefe(str_contains($with, 'name="assign[quantity]" value="1"') && str_contains($with, 'data-browse-quantity="1"') && str_contains($with, 'data-browse-unit="Stück"'),
        'a picker asked with a quantity sends {name}[quantity] prefilled and shows it in the tree dialog');
} else {
    $pruefe(! str_contains($with, '[quantity]') && ! str_contains($with, 'data-browse-quantity'), 'with a modeller below the minimum the picker has no amount field');
}
$pruefe(! str_contains($without, '[quantity]') && ! str_contains($without, 'data-browse-quantity'), 'a picker asked without a quantity has none');

echo $fehler === 0 ? "picker-quantity-check: green\n" : "picker-quantity-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
