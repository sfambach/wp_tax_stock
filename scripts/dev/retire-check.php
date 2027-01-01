<?php declare(strict_types=1);

/**
 * F42 step 2 (Stefan 18.12., konzept-f42-loeschen «Stillgelegt») against a real database: a material that records point at but
 * that has no stock is retired instead of deleted — left out of the material list, the search and the tree dialog, still
 * readable on its own page with a hint — and comes back by «Reactivate» (D-1611) at the material and ticked in the list under
 * «Retired». A material with stock is not retired, and a ticked batch with one such material retires none. Without the field in
 * the model nothing changes. Without «Daten schreiben» there is no button.
 *
 *     php scripts/dev/retire-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run.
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
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\StockList;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$refused = static function (callable $act): string {
    try {
        $act();

        return '';
    } catch (StockError $e) {
        return $e->reason . ': ' . $e->detail;
    }
};
$page = static function (array $get): string {
    $_GET = ['page' => StockPage::PAGE] + $get;

    return (new StockPage())->render();
};
$search = static function (string $term): array {
    $_GET = ['term' => $term, '_ajax_nonce' => wp_create_nonce(StockPage::THING_SEARCH)];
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

    return array_map(static fn (array $hit): int => (int) $hit['id'], (array) ($answer['data'] ?? []));
};

$teile = (int) $r['teile'];
$neu   = (new StockService())->createThing('__F42b Gebraucht', $teile);
$zwei  = (new StockService())->createThing('__F42b Zweites', $teile);
$voll  = (new StockService())->createThing('__F42b Mit Bestand', $teile);
(new StockService())->bookInventory([new InventoryRow($voll, null, '__F42b Mit Bestand', '2', null, '', null)], '2026-12-18', 'Inventur');

echo "Without the field\n";
$pruefe(! (new StockService())->structure()->hasField('retired') && (new StockService())->retiredThings() === [], 'a model without «Stillgelegt» knows no retired material');
$grund = $refused(static fn () => (new StockService())->retireThings([$neu], true));
$pruefe(str_starts_with($grund, 'cannot_retire'), 'and retires none (' . $grund . ')');

// The field as the live data act made it: «Stillgelegt» (Ja/Nein 1..1) at the model's base node, hidden in the forms.
$bool = (int) $GLOBALS['wpdb']->get_var("SELECT id FROM " . \Taxmod\WordPress\Persistence\Schema::table('nodes') . " WHERE klasse LIKE '%BoolType' ORDER BY id LIMIT 1");
$feld = $apply([
    ['op' => 'create_node', 'ref' => 'st', 'name' => '__Stillgelegt', 'parent' => $bool, 'class' => 'BoolType'],
    $field('f', 402, '__Stillgelegt', '@st', 'composition', '1..1'),
    ['op' => 'hide_field', 'node' => 402, 'field' => '@f', 'hidden' => true],
])['refs'] ?? [];
$opt = get_option(StockService::OPTION);
$opt['fields'] += ['retired' => (int) $feld['f']];
update_option(StockService::OPTION, $opt);

// A purchase points at the new materials (as at «t1»): no stock, but records refer to them.
$apply([['op' => 'set_values', 'record' => (string) $r['kaufC'], 'values' => [(string) $r['k_mod'] => (string) $neu]]]);
$apply([['op' => 'set_values', 'record' => (string) $r['kaufD'], 'values' => [(string) $r['k_mod'] => (string) $zwei]]]);

echo "Retire at the material\n";
$s = new StockService();
$pruefe($s->thingDeletionRefused($neu) !== '' && $s->thingRetireRefused($neu) === '', 'a material a purchase points at cannot be deleted but can be retired');
$html = $page(['tab' => 'material', 'thing' => $neu, 'view' => 'daten']);
$pruefe(str_contains($html, 'taxmod-stock-materialstilllegen-' . $neu) && str_contains($html, 'materialstilllegen'), 'its page offers «Stilllegen» in place of «Löschen»');
$pruefe($s->thingRetireRefused($voll) !== '', 'a material with stock cannot be retired');
$html = $page(['tab' => 'material', 'thing' => $voll, 'view' => 'daten']);
$pruefe(! str_contains($html, 'taxmod-stock-materialstilllegen-' . $voll), '… and its page offers no «Stilllegen»');

$answer = (new StockService())->retireThings([$neu], true);
$pruefe(isset((new StockService())->retiredThings()[$neu]) && (int) ($answer['act'] ?? 0) > 0, 'retired, in one act');
$pruefe((new StockService())->tableOf($teile)->has($neu), 'the material stays (records keep pointing at it)');
// Earth 01.01. (Runde 6): the search and the material's page ask only their hits — not every material with its stock.
$frisch = new StockService();
$pruefe($frisch->retiredAmong([$neu, $zwei]) === [$neu => true] && $frisch->retiredAmong([$zwei]) === [], 'Earth 01.01.: «retired among these» names only the retired one of the hits');
$lesen = 0;
$zaehl = static function (string $q) use (&$lesen): string { $lesen++; return $q; };
add_filter('query', $zaehl);
(new StockService())->retiredAmong([$neu]);
$wenig = $lesen;
$lesen = 0;
(new StockService())->retiredThings();
remove_filter('query', $zaehl);
$pruefe($wenig < $lesen, "Earth 01.01.: asking one material costs fewer statements ({$wenig}) than every material ({$lesen})");

echo "Left out\n";
$liste = $page(['tab' => 'material', 'group' => (string) $teile, \Taxmod\WordPress\Admin\ListPage::SHOW_ALL => '1']);
$pruefe(! str_contains($liste, 'id="taxmod-stock-row-' . $neu . '"') && str_contains($liste, 'id="taxmod-stock-row-' . $zwei . '"'), 'the material list leaves it out, the others stand');
$hits = $search('__F42b');
$pruefe(! in_array($neu, $hits, true) && in_array($zwei, $hits, true), 'the material search leaves it out (' . implode(',', $hits) . ')');
$pruefe(array_filter((new StockService())->branchThings($teile), static fn (array $hit): bool => (int) $hit['id'] === $neu) !== [], '(the stock still reads it in its group)');
$html = $page(['tab' => 'material', 'thing' => $neu, 'view' => 'daten']);
$pruefe(str_contains($html, __('Retired: left out of lists, search and choosers; records still show it.', 'taxmod-stock')) && str_contains($html, 'taxmod-stock-materialaktivieren-' . $neu), 'its own page still opens, says «Stillgelegt» and offers «Wieder aktivieren»');
$liste = $page(['tab' => 'material', 'group' => (string) $teile, 'filter' => StockList::RETIRED, \Taxmod\WordPress\Admin\ListPage::SHOW_ALL => '1']);
$pruefe(str_contains($liste, 'id="taxmod-stock-row-' . $neu . '"') && ! str_contains($liste, 'id="taxmod-stock-row-' . $zwei . '"') && str_contains($liste, 'sammelaktivieren'), 'under «Retired» only it stands, with «Wieder aktivieren» for the ticked');

echo "Back\n";
(new StockService())->retireThings([$neu], false);
$pruefe(! isset((new StockService())->retiredThings()[$neu]) && in_array($neu, $search('__F42b'), true), '«Wieder aktivieren» brings it back into the search');
$grund = $refused(static fn () => (new StockService())->retireThings([$neu, $zwei, $voll], true));
$retired = (new StockService())->retiredThings();
$pruefe(str_starts_with($grund, 'cannot_retire') && ! isset($retired[$neu]) && ! isset($retired[$zwei]), 'ticked with a material in stock: none is retired (' . $grund . ')');
(new StockService())->retireThings([$neu, $zwei], true);
$retired = (new StockService())->retiredThings();
$pruefe(isset($retired[$neu], $retired[$zwei]), 'ticked: both retired');
(new StockService())->retireThings([$neu, $zwei], false);
$pruefe((new StockService())->retiredThings() === [], 'ticked: both back');

echo "Rights\n";
$ohne = static fn (array $all): array => [\Taxmod\WordPress\Rights::WRITE_DATA => false] + $all;
add_filter('user_has_cap', $ohne, PHP_INT_MAX);
$html = $page(['tab' => 'material', 'thing' => $neu, 'view' => 'daten']);
$pruefe(! str_contains($html, 'materialstilllegen'), 'without «Daten schreiben» no «Stilllegen»');
remove_filter('user_has_cap', $ohne, PHP_INT_MAX);

echo $fehler === 0 ? "retire-check: green\n" : "retire-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
