<?php declare(strict_types=1);

/**
 * B14 (Nacht-Review 12.12., U2 «Verweise als bloßer Text»): the reservations list names a lot as a link to its line in the
 * material's stock and every quantity with its unit; a lot's origin «Order item #n» in the material's lots links to it.
 *
 *     php scripts/dev/text-refs-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php`; runs inside the modeller's no-write clamp: nothing survives the run.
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
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was, string $detail = '') use (&$fehler): void {
    printf("  %s %s%s\n", $gut ? 'ok  ' : 'FAIL', $was, $gut || $detail === '' ? '' : ' — ' . $detail);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$page = static function (array $get): string {
    $_GET = ['page' => StockPage::PAGE] + $get;

    return (new StockPage())->render();
};

$thing = (new StockService())->createThing('__TR Teil', (int) $r['teile']);
(new StockService())->bookInventory([new InventoryRow($thing, null, '__TR Teil', '5', null, '', null)], '2026-12-23', 'Inventur');
$s   = new StockService();
$lot = (int) (array_values(array_filter($s->table('lot')->ids(), static fn (int $id): bool => (int) $s->table('lot')->first($id, $s->structure()->field('lot_thing')) === $thing))[0] ?? 0);
$at  = (int) (array_key_first(array_filter((new StockService())->ledger()->placesOf($lot), static fn (float $q): bool => $q > 0.0)) ?? 0);
$pruefe($lot > 0 && $at > 0, 'a counted lot at a place');
(new StockService())->reserveLots((int) $r['t2'], '', [[$lot, $at]], '2026-12-23', '__TR Reservierung');

$html = $page(['tab' => 'reservierungen']);
$pruefe(preg_match('#<a [^>]*href="[^"]*thing=' . $thing . '[^"]*\#taxmod-stock-lot-' . $lot . '"[^>]*>[^<]*\#' . $lot . '\b#', $html) === 1, 'the reserved lot is a link to its line in the stock');
$unit = (new StockService())->unitWords([$thing])[$thing];
$pruefe(preg_match('#5 ' . preg_quote(esc_html($unit), '#') . '#u', wp_strip_all_tags($html)) === 1, 'its quantity carries the unit «' . $unit . '»');

$source = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/StockPage.php');
$pruefe(! str_contains($source, "esc_html__('Order item', 'taxmod-stock') . ' #' . esc_html(\$purchase)") && ! str_contains($source, "esc_html__('Production', 'taxmod-stock') . ' #' . esc_html("), 'no «Order item #n» or «Production #n» as bare text');
$pruefe(! str_contains($source, "esc_html__('Lot', 'taxmod-stock') . ' #' . esc_html("), 'no «Lot #n» as bare text');

echo $fehler === 0 ? "text-refs-check: all green\n" : "text-refs-check: $fehler red\n";
exit($fehler === 0 ? 0 : 1);
