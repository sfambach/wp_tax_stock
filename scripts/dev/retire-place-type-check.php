<?php declare(strict_types=1);

/**
 * 2.0 item 35 (F42 rest, konzept-f42-loeschen): a place type in use is archived instead of deleted — its places keep it, the
 * place-type chooser leaves it out, the list marks it, its page offers «Reaktivieren»; an unused type is deleted, not archived.
 *
 *     php scripts/dev/retire-place-type-check.php [path/to/wordpress]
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

$arten = $apply([
    ['op' => 'create_node', 'ref' => 'pt', 'name' => '__Platzarten', 'parent' => (string) $r['lo']],
    $field('lo_art', (string) $r['lo'], '__Platzart', '@pt', 'aggregation', '0..1'),
])['refs'] ?? [];
$lbl = (string) $r['label'];
$typ = (array) (wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'used', 'node' => (string) $arten['pt'], 'values' => [$lbl => '__Benutzt']],
    ['op' => 'create_record', 'ref' => 'free', 'node' => (string) $arten['pt'], 'values' => [$lbl => '__Frei']],
]])['refs'] ?? []);
$bool = (int) $GLOBALS['wpdb']->get_var("SELECT id FROM " . \Taxmod\WordPress\Persistence\Schema::table('nodes') . " WHERE klasse LIKE '%BoolType' ORDER BY id LIMIT 1");
$feld = $apply([
    ['op' => 'create_node', 'ref' => 'st', 'name' => '__Archiviert', 'parent' => $bool, 'class' => 'BoolType'],
    $field('f', 402, '__Archiviert', '@st', 'composition', '1..1'),
    ['op' => 'hide_field', 'node' => 402, 'field' => '@f', 'hidden' => true],
])['refs'] ?? [];
$opt = get_option(StockService::OPTION);
$opt['nodes']  += ['location_type' => (int) $arten['pt']];
$opt['fields'] += ['location_place_type' => (int) $arten['lo_art'], 'retired' => (int) $feld['f']];
update_option(StockService::OPTION, $opt);
[$used, $free] = [(int) $typ['used'], (int) $typ['free']];
wp_get_ability('taxmod/write-data')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['platz'], 'values' => [(string) $arten['lo_art'] => (string) $used]]]]);

$grund = $refused(static fn () => (new StockService())->retirePlaceType($free, true));
$pruefe(str_starts_with($grund, 'cannot_retire') && (new StockService())->retiredPlaceTypes() === [], 'an unused place type is deleted, not archived (' . $grund . ')');
$pruefe(! str_contains($page(['tab' => 'platzarten', 'typ' => $free]), 'artarchivieren-' . $free), '… and its page offers no «Archivieren»');
$pruefe(str_contains($page(['tab' => 'platzarten', 'typ' => $used]), 'artarchivieren-' . $used), 'a type in use offers «Archivieren»');

$answer = (new StockService())->retirePlaceType($used, true);
$pruefe(isset((new StockService())->retiredPlaceTypes()[$used]) && (int) ($answer['act'] ?? 0) > 0, 'archived, in one act');
$s = new StockService();
$pruefe((int) $s->table('location')->first((int) $r['platz'], $s->structure()->field('location_place_type')) === $used, 'its place keeps the type');

$choice = (new ReflectionMethod(StockPage::class, 'recordChoice'))->getClosure(new StockPage());
$html   = $choice('place_type', 'location_type');
$pruefe(! str_contains($html, '__Benutzt') && str_contains($html, '__Frei'), 'the place-type chooser leaves it out, the others stand');
$pruefe(str_contains($page(['tab' => 'platzarten']), esc_html(sprintf(__('%s (archived)', 'taxmod-stock'), '__Benutzt'))), 'the list marks it «archived»');
$pruefe(str_contains($page(['tab' => 'platzarten', 'typ' => $used]), 'artaktivieren-' . $used), 'its page offers «Reaktivieren»');

(new StockService())->retirePlaceType($used, false);
$pruefe((new StockService())->retiredPlaceTypes() === [] && str_contains((new ReflectionMethod(StockPage::class, 'recordChoice'))->getClosure(new StockPage())('place_type', 'location_type'), '__Benutzt'), '«Reaktivieren» brings it back into the chooser');

echo $fehler === 0 ? "retire-place-type-check: all green\n" : "retire-place-type-check: $fehler red\n";
exit($fehler === 0 ? 0 : 1);
