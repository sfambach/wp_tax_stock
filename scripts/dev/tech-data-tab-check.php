<?php declare(strict_types=1);

/**
 * B19/N18 (Stefan 19.12.2026, plan «Material und technische Daten trennen», D-1793): the material's own fields sit in the tab
 * «Materialdaten»; «Technische Daten» shows the record of technical data the material points at (role `thing_tech_data`),
 * second among the tabs, with a link to that record and its block; without a link the tab is missing and `?view=technik`
 * falls back to «daten». «Abmessungen» and «Gewicht» are kept at the record of technical data and shown along in
 * «Materialdaten» (Stefan 19.12. 09:32), never stored twice.
 *
 *     php scripts/dev/tech-data-tab-check.php [path/to/wordpress]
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

use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$teile = (int) $r['teile'];
$bau   = $apply([
    ['op' => 'create_node', 'ref' => 'e_dim', 'name' => '__Abmessungen', 'parent' => $text],
    ['op' => 'create_node', 'ref' => 'e_kg', 'name' => '__Gewicht', 'parent' => $text],
    ['op' => 'create_node', 'ref' => 'tech', 'name' => '__Hardware', 'parent' => 402],
    $field('t_dim', '@tech', '__Abmessungen', '@e_dim', 'composition', '0..1'),
    $field('t_kg', '@tech', '__Gewicht', '@e_kg', 'composition', '0..1'),
    $field('t_takt', '@tech', '__Takt', $text, 'composition', '0..1'),
    $field('link', $teile, '__Technische Daten', '@tech', 'aggregation', '0..1'),
]);
$f = (array) ($bau['refs'] ?? []);

if (($f['link'] ?? 0) === 0 || ($f['t_dim'] ?? 0) === 0) {
    echo 'setup: ', wp_json_encode($bau), "\n";
    exit(1);
}

$daten = $apply([
    ['op' => 'create_record', 'ref' => 'ts', 'node' => (string) $f['tech'], 'values' => [
        (string) $r['label'] => '__RP2040 Board', (string) $f['t_dim'] => '51 × 21 mm', (string) $f['t_kg'] => '3 g', (string) $f['t_takt'] => '133 MHz',
    ]],
    ['op' => 'create_record', 'ref' => 'mit', 'node' => (string) $teile, 'values' => [(string) $r['label'] => '__Pico verlinkt', (string) $f['link'] => '@ts']],
    ['op' => 'create_record', 'ref' => 'ohne', 'node' => (string) $teile, 'values' => [(string) $r['label'] => '__Pico ohne Link']],
]);
[$ts, $mit, $ohne] = [(int) ($daten['refs']['ts'] ?? 0), (int) ($daten['refs']['mit'] ?? 0), (int) ($daten['refs']['ohne'] ?? 0)];

if ($ts === 0 || $mit === 0 || $ohne === 0) {
    echo 'records: ', wp_json_encode($daten), "\n";
    exit(1);
}

$record = new ReflectionMethod(StockPage::class, 'thingRecord');
$open   = static function (int $thing, string $view) use ($record): array {
    $_GET['view'] = $view;

    return (array) $record->invoke(new StockPage(), $thing);
};
$tabs   = static function (string $views): array {
    preg_match_all('/view=([a-z]+)/', $views, $m);

    return array_values(array_unique($m[1]));
};
$link   = 'page=' . \TaxmodStock\WordPress\Admin\RecordPage::PAGE;

echo "(a) Without the role\n";
update_option(StockService::OPTION, $struktur);
$a = $open($mit, 'daten');
$pruefe(str_contains((string) $a['views'], __('Material data', 'taxmod-stock')), 'the first tab is «Materialdaten»');
$pruefe(! in_array('technik', $tabs((string) $a['views']), true), 'no tab «Technische Daten»');
$pruefe(! str_contains((string) $a['details'], '51 × 21 mm'), '«Materialdaten» shows no dimensions of a record it cannot know');

echo "(b) With the role and a value\n";
$mitRolle = $struktur;
$mitRolle['fields'] += ['thing_tech_data' => (int) $f['link']];
$mitRolle['nodes']  += ['dimensions_element' => (int) $f['e_dim'], 'weight_element' => (int) $f['e_kg']];
update_option(StockService::OPTION, $mitRolle);
$b = $open($mit, 'technik');
$pruefe(($tabs((string) $b['views'])[1] ?? '') === 'technik', '«Technische Daten» is the second tab');
$pruefe(str_contains((string) $b['details'], $link) && str_contains((string) $b['details'], (string) $ts), 'the tab links to the record of technical data');
$pruefe(str_contains((string) $b['details'], 'taxmod-record-block') && str_contains((string) $b['details'], '133 MHz'), 'the tab draws that record\'s block');
$d = $open($mit, 'daten');
$pruefe(str_contains((string) $d['details'], '51 × 21 mm') && str_contains((string) $d['details'], '3 g'), '«Materialdaten» shows dimensions and weight along');
$pruefe(! str_contains((string) $d['details'], '133 MHz'), '… but no other technical data');
// Earth 196: the link field itself stays out of «Materialdaten» (it showed «Technische Daten #id» in red), its tab has it.
$pruefe(! str_contains((string) $d['details'], 'rowFields=' ) || ! preg_match('/rowFields[^>]*\b' . (int) $f['link'] . '\b/', (string) $d['details']), '«Materialdaten» leaves out the link «Technische Daten»');
$pruefe(! str_contains((string) $d['details'], '#' . $ts), '… and shows no bare record id of the technical data');
$table = (new StockService())->tableOf($teile);
$pruefe($table->all($mit, (int) $f['t_dim']) === [], 'dimensions are kept once, at the record of technical data');

echo "(c) With the role but without a value\n";
$c = $open($ohne, 'technik');
$pruefe(! in_array('technik', $tabs((string) $c['views']), true), 'no tab «Technische Daten»');
$pruefe((string) $c['details'] === (string) $open($ohne, 'daten')['details'], '?view=technik falls back to «daten»');

unset($_GET['view']);
echo $fehler === 0 ? "tech-data-tab-check: green\n" : "tech-data-tab-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
