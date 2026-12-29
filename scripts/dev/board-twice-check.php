<?php declare(strict_types=1);

/**
 * Stefan 29.12.2026: one bare board material per revision. Two board materials naming the same revision are the finding
 * «board_twice» of the stock check — bought under one name a suspected double (variant false), under other names (the Gerber
 * file in the Lager record) «own variant?» (variant true); the check page shows the row with both links; without the role
 * «bare_board» there is no finding.
 *
 *     php scripts/dev/board-twice-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php` plus a node «Platine» with «für Revision»; runs inside the modeller's no-write clamp.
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

// The revisions and the boards: «Platine» under the things, its field «für Revision» pointing at «Revision».
$m = (array) ($apply([
    ['op' => 'create_node', 'ref' => 'rev', 'name' => '__Revision', 'parent' => (string) $r['stock']],
    ['op' => 'create_node', 'ref' => 'pl', 'name' => '__Platine', 'parent' => (string) $r['teile']],
    $field('pl_rev', '@pl', 'für Revision', '@rev', 'aggregation', '0..1'),
    ['op' => 'create_record', 'ref' => 'r1', 'node' => '@rev'],
    ['op' => 'create_record', 'ref' => 'r2', 'node' => '@rev'],
    ['op' => 'create_record', 'ref' => 'r3', 'node' => '@rev'],
])['refs'] ?? []);
$board = static function (int $revision, string $bought) use ($apply, $m, $r): int {
    $refs = (array) ($apply([
        ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $m['pl'], 'values' => [(string) $m['pl_rev'] => (string) $revision]],
        ['op' => 'create_record', 'ref' => 'l', 'node' => (string) $r['mat'], 'values' => [(string) $r['m_ding'] => '@b', (string) $r['label'] => $bought, (string) $r['m_einz'] => '0']],
    ])['refs'] ?? []);

    return (int) ($refs['b'] ?? 0);
};
// Revision 1: two boards bought under one name — a suspected double. Revision 2: under two names — an own variant?
// Revision 3: one board — clean.
$a1 = $board((int) $m['r1'], 'Leiterplatte greaseweazle_4_1');
$a2 = $board((int) $m['r1'], 'Leiterplatte greaseweazle_4_1');
$b1 = $board((int) $m['r2'], 'Leiterplatte nwX287 y BOM_PCBWay Com');
$b2 = $board((int) $m['r2'], 'Leiterplatte nwX287_2');
$board((int) $m['r3'], 'Leiterplatte allein');
$pruefe($a1 > 0 && $a2 > 0 && $b1 > 0 && $b2 > 0, 'five board materials written');

// Without the role: no finding.
$pruefe(((new StockService())->consistency('2026-12-01')['board_twice'] ?? null) === [], 'without the role «bare_board» there is no finding');

$struktur = get_option(StockService::OPTION);
update_option(StockService::OPTION, array_replace_recursive((array) $struktur, [
    'nodes'  => ['bare_board' => (int) $m['pl']],
    'fields' => ['bare_board_revision' => (int) $m['pl_rev']],
]));

$befund = (new StockService())->consistency('2026-12-01')['board_twice'] ?? null;
$erwartet = [
    ['revision' => (int) $m['r1'], 'boards' => [min($a1, $a2), max($a1, $a2)], 'variant' => false],
    ['revision' => (int) $m['r2'], 'boards' => [min($b1, $b2), max($b1, $b2)], 'variant' => true],
];
$pruefe($befund === $erwartet, 'one name: a double (variant false); two names: own variant? (variant true); one board: clean (' . json_encode($befund) . ')');

// The page: the count line names the kind, the rows link the revision and both boards.
$vorher = get_option(\TaxmodStock\WordPress\ConsistencyWatch::OPTION, null);
\TaxmodStock\WordPress\ConsistencyWatch::run();
$seite = (new \TaxmodStock\WordPress\Admin\ConsistencyPage(new StockService()))->render();
$pruefe(str_contains($seite, esc_html(\TaxmodStock\WordPress\Admin\ConsistencyPage::kindNames()['board_twice']) . ': '), 'the check page names the kind');
$link = static fn (int $thing): string => esc_url(\TaxmodStock\WordPress\Admin\StockPage::thingUrl($thing, 'bestand'));
$pruefe(str_contains($seite, $link($b1)) && str_contains($seite, $link($b2)) && str_contains($seite, $link($a1)) && str_contains($seite, $link($a2)), 'the rows link both boards of each revision');
$pruefe(str_contains($seite, esc_html__('own variant without its revision?', 'taxmod-stock')) || str_contains($seite, 'own variant without its revision?') || str_contains($seite, 'eigene Variante ohne eigene Revision?'), 'the variant row asks «own variant?»');
$vorher === null ? delete_option(\TaxmodStock\WordPress\ConsistencyWatch::OPTION) : update_option(\TaxmodStock\WordPress\ConsistencyWatch::OPTION, $vorher, false);
update_option(StockService::OPTION, $struktur);

echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
