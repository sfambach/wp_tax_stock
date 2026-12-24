<?php declare(strict_types=1);

/**
 * D-1394: a role set only in the modeller's one role table is read by the stock module — Stefan 01.12. «Kein
 * Warenausgangsplatz», though a Lagerort had the Platzfunktion «Warenausgang»: the data job had written `place_function`
 * and `function_outbound` into `taxmod_roles` only, and the module read its own option alone.
 *
 *     php scripts/dev/shared-roles-check.php [path/to/wordpress]
 *
 * Builds the small structure of lib/struktur.php, a Platzfunktion list and field named in the shared table only, and one
 * place with «Warenausgang». Uses the modeller's no-write bracket: nothing survives the run (WP_ROOT, TAXMOD_ROOT).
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

$pruefe(! isset(get_option(StockService::OPTION)['fields']['place_function']), 'the module\'s own option does not name place_function');

// Structure::completed reads the shared table only where it names the module's ids; a table left from another site or an
// earlier check would look like another site. Start it from this structure, inside the clamp.
update_option('taxmod_roles', [], true);
ModelDoor::adoptRoles(array_replace_recursive($struktur, ['fields' => ['place_function' => (int) $pf['lo_fn']], 'values' => ['function_outbound' => (int) $pf['pf_wa']]]));

$s = (new StockService())->structure();
$pruefe($s->hasField('place_function') && $s->field('place_function') === (int) $pf['lo_fn'], 'place_function is read from the shared role table');
$pruefe($s->hasValue('function_outbound') && $s->value('function_outbound') === (int) $pf['pf_wa'], 'function_outbound is read from the shared role table');

$plaetze = apply_filters('taxmod_stock_places_with_function', null, ['function' => 'outbound']);
$pruefe(is_array($plaetze) && in_array($ort, $plaetze, true), 'the place with «Warenausgang» is answered as an outbound place');

echo $fehler === 0 ? "shared-roles-check: green\n" : "shared-roles-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
