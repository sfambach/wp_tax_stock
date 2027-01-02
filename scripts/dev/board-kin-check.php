<?php declare(strict_types=1);

/**
 * Stefan 02.01.2027 «den Bezug von Platine zu den Fertigmaterialien herstellen … 1:n wegen Bestückung»: the material head of a
 * bare board names its revision and every finished material of it; a finished material names its revision, its bare board and
 * the other finished materials; a material without revision has no such line. Fields as live: «für Revision» at the board
 * (bare_board_revision), «Revision» at the finished material (thing_revision).
 *
 *     php scripts/dev/board-kin-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php`; runs inside the modeller's no-write clamp.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$m = (array) ($apply([
    ['op' => 'create_node', 'ref' => 'rev', 'name' => '__Revision', 'parent' => (string) $r['stock']],
    ['op' => 'create_node', 'ref' => 'pl', 'name' => '__Platine', 'parent' => (string) $r['teile']],
    ['op' => 'create_node', 'ref' => 'fm', 'name' => '__Bestückt', 'parent' => (string) $r['teile']],
    $field('pl_rev', '@pl', 'für Revision', '@rev', 'aggregation', '0..1'),
    $field('fm_rev', '@fm', 'Revision', '@rev', 'aggregation', '0..1'),
    ['op' => 'create_node', 'ref' => 'bp', 'name' => '__Bauplan', 'parent' => (string) $r['stock']],
    ['op' => 'create_node', 'ref' => 'pj', 'name' => '__Projekt', 'parent' => (string) $r['stock']],
    $field('bp_revs', '@bp', 'Revisionen', '@rev', 'aggregation', '0..n'),
    $field('pj_bps', '@pj', 'Baupläne', '@bp', 'aggregation', '0..n'),
    ['op' => 'create_record', 'ref' => 'r1', 'node' => '@rev'],
])['refs'] ?? []);
$r1   = (int) ($m['r1'] ?? 0);
$p1   = (int) ((array) ($apply([
    ['op' => 'create_record', 'ref' => 'b1', 'node' => (string) $m['bp'], 'values' => [(string) $m['bp_revs'] => (string) $r1]],
    ['op' => 'create_record', 'ref' => 'p1', 'node' => (string) $m['pj'], 'values' => [(string) $r['label'] => '__ISA Blaster', (string) $m['pj_bps'] => '@b1']],
])['refs'] ?? []))['p1'] ?? 0;
$made = static function (string $node, string $relation, string $name, int $revision) use ($apply, $m, $r): int {
    $values = [(string) $r['label'] => $name] + ($revision > 0 ? [(string) $m[$relation] => (string) $revision] : []);
    $refs   = (array) ($apply([
        ['op' => 'create_record', 'ref' => 't', 'node' => (string) $m[$node], 'values' => $values],
        ['op' => 'create_record', 'ref' => 'l', 'node' => (string) $r['mat'], 'values' => [(string) $r['m_ding'] => '@t', (string) $r['m_einz'] => '0']],
    ])['refs'] ?? []);

    return (int) ($refs['t'] ?? 0);
};
$b1 = $made('pl', 'pl_rev', '__Greaseweazle · Platine', $r1);
$f1 = $made('fm', 'fm_rev', '__Greaseweazle, bestückt · A', $r1);
$f2 = $made('fm', 'fm_rev', '__Greaseweazle, bestückt · B', $r1);
$x  = $made('fm', 'fm_rev', '__Ohne Revision', 0);
$pruefe($r1 > 0 && $p1 > 0 && $b1 > 0 && $f1 > 0 && $f2 > 0 && $x > 0, 'revision, bare board, two finished materials and one without revision written');

$struktur = get_option(StockService::OPTION);
update_option(StockService::OPTION, array_replace_recursive((array) $struktur, [
    'nodes'  => ['bare_board' => (int) $m['pl'], 'board_revision' => (int) $m['rev']],
    'fields' => ['bare_board_revision' => (int) $m['pl_rev'], 'thing_revision' => (int) $m['fm_rev'], 'board_revisions' => (int) $m['bp_revs'], 'project_boards' => (int) $m['pj_bps']],
]));

$stock = new StockService();
$pruefe($stock->boardKin($b1) === ['revision' => $r1, 'boards' => [$b1], 'made' => [min($f1, $f2), max($f1, $f2)], 'projects' => [$p1]], 'bare board: its revision, project and both finished materials (1:n)');
$pruefe($stock->boardKin($f1, $r1) === ['revision' => $r1, 'boards' => [$b1], 'made' => [min($f1, $f2), max($f1, $f2)], 'projects' => [$p1]], 'finished material: the same kin through its «Revision»');
$pruefe($stock->boardKin($x) === ['revision' => 0, 'boards' => [], 'made' => [], 'projects' => []], 'without revision: no kin');

$kopf = static function (int $thing): string {
    $_GET = ['page' => \TaxmodStock\WordPress\Admin\StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $thing, 'view' => 'daten'];

    return (new \TaxmodStock\WordPress\Admin\StockPage())->render();
};
$link = static fn (int $thing): string => esc_url(\TaxmodStock\WordPress\Admin\StockPage::thingUrl($thing, 'bestand'));
// Only the line itself: the page's own tabs link the material's «Bestand» too.
$zeile = static fn (string $seite): string => preg_match('~<p class="taxmod-board-kin">.*?</p>~s', $seite, $t) ? $t[0] : '';

$seite = $zeile($kopf($b1));
$pruefe($seite !== '' && str_contains($seite, $link($f1)) && str_contains($seite, $link($f2)), 'bare board page links both finished materials');
$pruefe(str_contains(wp_strip_all_tags($seite), '__ISA Blaster'), 'bare board page names its project');
$seite = $zeile($kopf($f1));
$pruefe(str_contains(wp_strip_all_tags($seite), '__ISA Blaster'), 'finished material page names its project');
$pruefe($seite !== '' && str_contains($seite, $link($b1)) && str_contains($seite, $link($f2)) && ! str_contains($seite, $link($f1) . '"'), 'finished material page links its bare board and the other variant, not itself (' . wp_strip_all_tags($seite) . ')');
$pruefe(! str_contains($kopf($x), 'taxmod-board-kin'), 'a material without revision shows no line');

update_option(StockService::OPTION, $struktur);

echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
