<?php declare(strict_types=1);

/**
 * D-1613 (Prüftor 4): the workplace's rows «Platz · Funktion» choose the places for a function; without a matching row
 * everything stays as it was. A row without a function stands for the place's first one.
 *
 *     php scripts/dev/workplace-places-check.php [path/to/wordpress]
 *
 * Two places with «Warenausgang»; the label module's answer is stood in by a filter. Uses the modeller's no-write
 * bracket: nothing survives the run (WP_ROOT, TAXMOD_ROOT).
 */

$kind      = 'composition';
$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

if (! method_exists(ModelDoor::class, 'roles') || ! method_exists(ModelDoor::class, 'adoptRoles')) {
    echo "NICHTS GEPRÜFT: the modeller has no role table (D-1394)\n";
    exit(2);
}

require __DIR__ . '/lib/struktur.php';

$roh = $apply([
    ['op' => 'create_node', 'ref' => 'pf', 'name' => '__Platzfunktionen', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'pf_wa', 'name' => '__Warenausgang', 'parent' => '@pf', 'class' => 'Constant'],
    $field('lo_fn', $r['lo'], '__Platzfunktion', '@pf', 'aggregation', '0..*'),
]);
$pf = (array) ($roh['refs'] ?? []);

if (! isset($pf['lo_fn'], $pf['pf_wa'])) {
    echo "NICHTS GEPRÜFT: the Platzfunktion list could not be built\n";
    exit(2);
}

$ort = (int) ((new StockService())->createPlace('__Warenausgang', 0, false, 0, false, 0)['refs']['ort'] ?? 0);
$apply([['op' => 'set_values', 'record' => (string) $ort, 'values' => [(string) $pf['lo_fn'] => (string) $pf['pf_wa']]]]);

$zwei = (int) ((new StockService())->createPlace('__Warenausgang 2', 0, false, 0, false, 0)['refs']['ort'] ?? 0);
$apply([['op' => 'set_values', 'record' => (string) $zwei, 'values' => [(string) $pf['lo_fn'] => (string) $pf['pf_wa']]]]);

// The module reads a role kept only in the modeller's table where that table names the module's ids (Structure::completed).
// Whatever the database held before (another site's roles, an earlier check) would make it look like another site: start
// the table from this structure, inside the clamp.
update_option('taxmod_roles', [], true);
ModelDoor::adoptRoles(array_replace_recursive($struktur, ['fields' => ['place_function' => (int) $pf['lo_fn']], 'values' => ['function_outbound' => (int) $pf['pf_wa']]]));

$frage = static fn (): mixed => apply_filters('taxmod_stock_places_with_function', null, ['function' => 'outbound']);
$beide = $frage();
$pruefe(is_array($beide) && in_array($ort, $beide, true) && in_array($zwei, $beide, true), 'no workplace: both outbound places, as before');

$zeilen = [];
add_filter(StockService::WORKPLACE_PLACES, static function () use (&$zeilen): array { return $zeilen; });

$zeilen = [['place' => $ort, 'function' => (int) $pf['pf_wa']]];
$pruefe($frage() === [$ort], 'a row «Platz · Warenausgang» narrows the answer to its place');

$zeilen = [['place' => $zwei, 'function' => 0]];
$pruefe($frage() === [$zwei], 'a row without a function stands for the place\'s first one');

$zeilen = [['place' => $zwei, 'function' => 999999999]];
$pruefe($frage() == $beide, 'no row with the function: unchanged');

$zeilen = [];
$pruefe($frage() == $beide, 'a workplace without rows: unchanged');

$erste = apply_filters('taxmod_stock_first_place_function', null, ['places' => [$ort, $zwei]]);
$pruefe($erste === [$ort => (int) $pf['pf_wa'], $zwei => (int) $pf['pf_wa']], 'each place\'s first function as its constant');

$alle = apply_filters('taxmod_stock_first_place_function', null, []);
$pruefe(is_array($alle) && ($alle[$ort] ?? 0) === (int) $pf['pf_wa'] && ($alle[$zwei] ?? 0) === (int) $pf['pf_wa'], 'without places: every place with a function');

echo $fehler === 0 ? "workplace-places-check: green\n" : "workplace-places-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
