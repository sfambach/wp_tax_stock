<?php declare(strict_types=1);

/**
 * Stock questions (Stefan 19.12.2026, card «Ja, wie vorgeschlagen»): under Bestand › Abfrage a group and conditions on its
 * fields find the materials, with stock, orders and — from the manufacturing — the projects' parts lists that use them.
 *
 *     php scripts/dev/stock-query-check.php [path/to/wordpress]
 *
 * Builds a group with a choice field, two materials and a stand-in for the manufacturing's answer; uses the modeller's
 * no-write bracket: nothing survives the run. Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\LogisticsShell;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user((int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 1));
$red    = 0;
$pruefe = static function (bool $green, string $what) use (&$red): void {
    echo ($green ? '  ok   ' : '  FAIL ') . $what . "\n";
    $red += $green ? 0 : 1;
};

$s    = new StockService();
$root = (int) (array_key_first(array_filter($s->tree(), static fn (array $n): bool => $n['parent'] === 402 || $n['parent'] === 1)) ?? 0);

$bau = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'forms', 'name' => '__Bauformen', 'parent' => 410, 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'sop', 'name' => '__SOP', 'parent' => '@forms'],
    ['op' => 'create_node', 'ref' => 'sop8', 'name' => '__SOP-8', 'parent' => '@sop'],
    ['op' => 'create_node', 'ref' => 'dip', 'name' => '__DIP', 'parent' => '@forms'],
    ['op' => 'create_node', 'ref' => 'ics', 'name' => '__SMD-ICs', 'parent' => $root],
    ['op' => 'add_field', 'ref' => 'form', 'node' => '@ics', 'name' => '__Bauform', 'target' => '@forms', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'ne555', 'node' => '@ics'],
    ['op' => 'set_values', 'record' => '@ne555', 'values' => ['149000101942' => '__NE555', '@form' => '@sop8']],
    ['op' => 'create_record', 'ref' => 'lm358', 'node' => '@ics'],
    ['op' => 'set_values', 'record' => '@lm358', 'values' => ['149000101942' => '__LM358', '@form' => '@dip']],
]]);
$r = is_array($bau) ? $bau['refs'] : [];
$pruefe(isset($r['ics'], $r['ne555']), 'a group with a choice field and two materials' . ($bau instanceof WP_Error ? ': ' . $bau->get_error_message() : ''));

$felder = $s->queryFields((int) ($r['ics'] ?? 0));
$pruefe(($felder[(int) ($r['form'] ?? 0)]['op'] ?? '') === 'fits' && in_array('__SOP › __SOP-8', $felder[(int) ($r['form'] ?? 0)]['options'] ?? [], true), 'the group\'s choice field is a condition, its values by path');

$sop = $s->queryThings((int) ($r['ics'] ?? 0), [['field' => (int) ($r['form'] ?? 0), 'op' => 'fits', 'value' => (int) ($r['sop'] ?? 0)]]);
$pruefe(array_keys($sop) === [(int) ($r['ne555'] ?? 0)], '«Bauform» SOP finds the SOP-8 below it, not the DIP (' . implode(', ', $sop) . ')');

$stand = static fn (mixed $given, mixed $args): array => [(int) ($r['ne555'] ?? 0) => [['project' => 7, 'project_label' => '__Projekt', 'revision' => 71, 'revision_label' => '__Rev 1', 'count' => 2, 'url' => 'https://example.test/r/71']]];
add_filter(StockService::USAGE_FILTER, $stand, 99, 2);
$_GET = ['page' => 'taxmod-stock', 'tab' => 'abfrage', 'group' => (string) ($r['ics'] ?? 0), 'ask' => '1', 'q' => [(string) ($r['form'] ?? 0) => (string) ($r['sop'] ?? 0)], 'scope' => ['stuecklisten']];
$html = (new StockPage())->render();
remove_filter(StockService::USAGE_FILTER, $stand, 99);
$pruefe(str_contains($html, '__NE555') && ! str_contains($html, '__LM358') && str_contains($html, '__Projekt · __Rev 1') && str_contains($html, 'https://example.test/r/71'), 'Bestand › Abfrage lists the SOP material with the project and revision that use it, linked');
$form = (string) strstr($html, 'class="taxmod-stock-query"');
$pruefe(str_contains($html, 'taxmod-page-head') && str_contains($html, 'taxmod-grid') && ! str_contains($form, 'button-primary'),
    'Design-Nachtcheck 20.12.: the title in the page head, the answer as the shared grid, «Ask» not blue');

$asked = false;
$merke = static function (mixed $given, mixed $args) use (&$asked, $stand): array {
    $asked = true;
    return $stand($given, $args);
};
add_filter(StockService::USAGE_FILTER, $merke, 99, 2);
$_GET['scope'] = ['bestellt'];
(new StockPage())->render();
remove_filter(StockService::USAGE_FILTER, $merke, 99);
$pruefe($asked, 'with only «Ordered» ticked the column «In parts lists» is still filled from the parts lists');

$doppelt = static fn (mixed $given, mixed $args): array => [(int) ($r['ne555'] ?? 0) => [['project' => 7, 'project_label' => '__Cart', 'revision' => 72, 'revision_label' => '__Cart - Nano-Platine 1.2', 'count' => 1, 'url' => '']]];
add_filter(StockService::USAGE_FILTER, $doppelt, 99, 2);
$_GET['scope'] = ['stuecklisten'];
$html = (new StockPage())->render();
remove_filter(StockService::USAGE_FILTER, $doppelt, 99);
$pruefe(str_contains($html, '__Cart - Nano-Platine 1.2 (1)') && ! str_contains($html, '__Cart · __Cart'), 'Earth-e2e 20.12.: a revision that begins with its project\'s name does not repeat it');

$bestand = array_values(array_filter(LogisticsShell::navigation()->areas(), static fn (array $a): bool => $a['key'] === 'stock'))[0]['items'] ?? [];
$pruefe(in_array('abfrage', array_column($bestand, 'tab'), true), 'Bestand has the item «Abfrage»');

echo $red === 0 ? "stock-query-check: green\n" : "stock-query-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
