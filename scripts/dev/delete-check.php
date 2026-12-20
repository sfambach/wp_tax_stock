<?php declare(strict_types=1);

/**
 * F42 (Stefan 18.12. «Platz erst löschen, wenn leer; Material, wenn kein Bestand», konzept-f42-loeschen) against a real
 * database: a material nothing needs goes in one act with its stock view, and the act takes it back; a material with stock
 * or with a record pointing at it is refused and says why; a place type in use is refused, an unused one goes with its own
 * parts; without the right there is no button. F27 rides along: a new and a copied material stand in the material list.
 *
 *     php scripts/dev/delete-check.php [path/to/wordpress]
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

use Taxmod\WordPress\ModelDoor;
use TaxmodStock\Core\InventoryRow;
use TaxmodStock\Core\StockError;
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

echo "Material\n";
// F27: a new material and its copy are known to the stock (a Lager record in the same act), so the material list finds them.
$neu   = (new StockService())->createThing('__F42 Neu', (int) $r['teile']);
$kopie = (new StockService())->copyThing($neu);
$known = (new StockService())->things()->all();
$pruefe(isset($known[$neu]) && isset($known[$kopie]), 'F27: a new material and its copy stand in the material list');
$pruefe((new StockService())->lagerRecordOf($neu) !== null, 'F27: the new material has its stock view at once');

// F42: nothing needs it — it goes, with its stock view, in one act that the undo takes back.
$lager = (new StockService())->lagerRecordOf($neu);
$pruefe((new StockService())->thingDeletionRefused($neu) === '', 'a material nothing needs may go');
$html = $page(['tab' => 'material', 'thing' => $neu, 'view' => 'daten']);
$pruefe(str_contains($html, 'for="taxmod-stock-delete-' . $neu . '"'), 'its page offers «Löschen» as a dialog');
$answer = (new StockService())->deleteThing($neu);
$pruefe(! (new StockService())->tableOf((int) $r['teile'])->has($neu) && ! (new StockService())->table('lager')->has((int) $lager), 'deleted: the material and its stock view are gone');
ModelDoor::shared()->undo((int) ($answer['act'] ?? 0));
$pruefe((new StockService())->tableOf((int) $r['teile'])->has($neu) && (new StockService())->table('lager')->has((int) $lager), 'one undo brings both back');

// With stock: refused, said so; greyed on the page.
(new StockService())->bookInventory([new InventoryRow($neu, null, '__F42 Neu', '3', null, '', null)], '2026-12-18', 'Inventur');
$grund = $refused(static fn () => (new StockService())->deleteThing($neu));
$pruefe(str_starts_with($grund, 'record_in_use') && (new StockService())->tableOf((int) $r['teile'])->has($neu), 'a material with stock is refused and stays (' . $grund . ')');
$html = $page(['tab' => 'material', 'thing' => $neu, 'view' => 'daten']);
$pruefe(! str_contains($html, 'for="taxmod-stock-delete-' . $neu . '"') && str_contains($html, (new StockService())->thingDeletionRefused($neu)), 'its button is greyed and names the reason');

// Only pointed at (a purchase names it as «Modell», no stock): refused as well.
$grund = $refused(static fn () => (new StockService())->deleteThing((int) $r['t1']));
$pruefe($grund !== '' && (new StockService())->tableOf((int) $r['teile'])->has((int) $r['t1']), 'a material a purchase refers to is refused (' . $grund . ')');

echo "Place type\n";
$arten = $apply([
    ['op' => 'create_node', 'ref' => 'pt', 'name' => '__Platzarten', 'parent' => (string) $r['lo']],
    ['op' => 'create_node', 'ref' => 'ptt', 'name' => '__Platzart-Teile', 'parent' => (string) $r['lo']],
    $field('lo_art', (string) $r['lo'], '__Platzart', '@pt', 'aggregation', '0..1'),
    $field('pt_teile', '@pt', '__Teile', '@ptt', 'aggregation', '0..*'),
    $field('ptt_art', '@ptt', '__Art', '@pt', 'aggregation', '0..1'),
    $field('ptt_anz', '@ptt', '__Anzahl', $int, 'composition', '0..1'),
])['refs'] ?? [];
$lbl = (string) $r['label'];
$typ = (array) (wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'fach', 'node' => (string) $arten['pt'], 'values' => [$lbl => '__Fach']],
    ['op' => 'create_record', 'ref' => 'z1', 'node' => (string) $arten['ptt'], 'values' => [(string) $arten['ptt_art'] => '@fach', (string) $arten['ptt_anz'] => '2']],
    ['op' => 'create_record', 'ref' => 'zwei', 'node' => (string) $arten['pt'], 'values' => [$lbl => '__Zwei', (string) $arten['pt_teile'] => ['values' => ['@z1']]]],
    ['op' => 'create_record', 'ref' => 'leer', 'node' => (string) $arten['pt'], 'values' => [$lbl => '__Leer']],
]])['refs'] ?? []);
$opt = get_option(StockService::OPTION);
$opt['nodes']  += ['location_type' => (int) $arten['pt'], 'location_type_part' => (int) $arten['ptt']];
$opt['fields'] += ['location_place_type' => (int) $arten['lo_art'], 'type_parts' => (int) $arten['pt_teile'], 'part_type' => (int) $arten['ptt_art'], 'part_count' => (int) $arten['ptt_anz']];
update_option(StockService::OPTION, $opt);
[$fach, $zwei, $leer, $z1] = [(int) $typ['fach'], (int) $typ['zwei'], (int) $typ['leer'], (int) $typ['z1']];
wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['platz'], 'values' => [(string) $arten['lo_art'] => (string) $leer]]]]);

$grund = $refused(static fn () => (new StockService())->deletePlaceType($leer));
$pruefe($grund !== '' && (new StockService())->placeTypes()->has($leer), 'a place type a place uses is refused (' . $grund . ')');
$grund = $refused(static fn () => (new StockService())->deletePlaceType($fach));
$pruefe($grund !== '' && (new StockService())->placeTypes()->has($fach), 'a place type another type is made of is refused (' . $grund . ')');
$html = $page(['tab' => 'platzarten', 'typ' => $zwei]);
$pruefe(str_contains($html, 'for="taxmod-stock-delete-type-' . $zwei . '"'), 'an unused place type offers «Löschen»');
(new StockService())->deletePlaceType($zwei);
$pruefe(! (new StockService())->placeTypes()->has($zwei) && ! (new StockService())->table('location_type_part')->has($z1), 'deleted: the place type and its own parts are gone');

echo "Rights\n";
// The same user, but neither «Daten schreiben» nor «Konfigurieren» (the rights come through the modeller's filter, so they are
// taken away at the end of it).
$ohne = static fn (array $all): array => [\Taxmod\WordPress\Rights::WRITE_DATA => false, \Taxmod\WordPress\Rights::CONFIGURE => false] + $all;
add_filter('user_has_cap', $ohne, PHP_INT_MAX);
$html = $page(['tab' => 'material', 'thing' => $kopie, 'view' => 'daten']);
$pruefe(str_contains($html, 'taxmod-stock-copy-' . $kopie) && ! str_contains($html, 'taxmod-stock-delete-' . $kopie) && ! str_contains($html, 'materialloeschen'), 'without «Daten schreiben» the material page stands, without a delete button');
$html = $page(['tab' => 'platzarten', 'typ' => $fach]);
$pruefe(! str_contains($html, 'taxmod-stock-delete-type-'), 'without «Konfigurieren» no delete button at the place type (the page itself is refused)');
remove_filter('user_has_cap', $ohne, PHP_INT_MAX);

echo $fehler === 0 ? "delete-check: green\n" : "delete-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
