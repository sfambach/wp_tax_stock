<?php declare(strict_types=1);

/**
 * 2.0 item 6 (Stefan 22.12.2026 «popup mit fehlerprotokoll bei massenaktion»): «Wareneingang rückgängig» names every order item
 * it left booked in — its lot was transferred, consumed or counted — in the modeller's error log, linked to that lot, once.
 *
 *     php scripts/dev/undo-report-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php`; runs inside the modeller's no-write clamp: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InventoryRow;
use TaxmodStock\WordPress\Admin\Notice;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was, string $detail = '') use (&$fehler): void {
    printf("  %s %s%s\n", $gut ? 'ok  ' : 'FAIL', $was, $gut || $detail === '' ? '' : ' — ' . $detail);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$thing = (new StockService())->createThing('__UR Gezählt', (int) $r['teile']);
(new StockService())->bookInventory([new InventoryRow($thing, null, '__UR Gezählt', '2', null, '', null)], '2026-12-23', 'Inventur');
$s   = new StockService();
$lot = (int) (array_values(array_filter($s->table('lot')->ids(), static fn (int $id): bool => (int) $s->table('lot')->first($id, $s->structure()->field('lot_thing')) === $thing))[0] ?? 0);
$pruefe($lot > 0, 'a lot to stand in for the one left booked in');

$text = (new ReflectionMethod(StockPage::class, 'unbookedText'))->getClosure(new StockPage())(['done' => [4711], 'skipped' => [4712 => $lot]]);
$pruefe(str_contains($text, '#4712'), 'the notice still names the order item left booked in', $text);

$html = Notice::take();
$pruefe(str_contains($html, 'taxmod-report') && str_contains($html, '#4712'), 'the error log names it', substr(wp_strip_all_tags($html), 0, 200));
$pruefe(str_contains($html, 'thing=' . $thing) && str_contains($html, 'taxmod-stock-lot-' . $lot), 'linked to its lot in its material', '');
$pruefe(str_contains($html, '1 of 2') || str_contains($html, '1 von 2'), 'it says how many went back', '');
$pruefe(! str_contains(Notice::take(), 'taxmod-report'), 'shown once');

(new ReflectionMethod(StockPage::class, 'unbookedText'))->getClosure(new StockPage())(['done' => [4711], 'skipped' => []]);
$pruefe(! str_contains(Notice::take(), 'taxmod-report'), 'everything back: no error log');

echo $fehler === 0 ? "undo-report-check: all green\n" : "undo-report-check: $fehler red\n";
exit($fehler === 0 ? 0 : 1);
