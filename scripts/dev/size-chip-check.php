<?php declare(strict_types=1);

/**
 * Stefan 19.12.2026 (Auftrag 139570, SW2 «Taster · 6 × 6 mm · THT allgemein»): «ich dachte wir geben Höhe egal an» — a size chip
 * with fewer measures leaves the rest open, a full size stays exact; and «auch hier sehe ich die Bestandsnummer nicht» — every
 * hit of «Bestand hinzufügen» / «Aus Bestand wählen» names its material's number.
 *
 *     php scripts/dev/size-chip-check.php [path/to/wordpress]
 *
 * Against a real WordPress with the modeller's spelling rule; runs inside the modeller's no-write clamp: nothing survives the run.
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
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

/** @param list<string> $chips @return list<array<string, mixed>> the picker's hits */
$search = static function (array $chips): array {
    $_GET = ['term' => '', 'chips' => $chips, 'stock' => '1', 'where' => '1', '_ajax_nonce' => wp_create_nonce(StockPage::THING_SEARCH)];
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

    return array_values((array) ($answer['data'] ?? []));
};

$teile = (int) $r['teile'];
$s     = new StockService();
$low   = $s->createThing('__Taster · 6 × 6 × 4,3 mm · THT allgemein', $teile);
$high  = $s->createThing('__Taster · 6 × 6 × 5 mm · THT allgemein', $teile);
$wide  = $s->createThing('__Taster · 6 × 12 × 4,3 mm · THT allgemein', $teile);
(new StockService())->bookInventory([
    new InventoryRow($low, null, '__Taster 4,3', '5', null, ''),
    new InventoryRow($high, null, '__Taster 5', '5', null, ''),
    new InventoryRow($wide, null, '__Taster breit', '5', null, ''),
], '2026-12-19', 'Inventur');

echo "The chip rule with the modeller's spelling\n";
$rule = StockService::searchChips();
$pruefe($rule->keeps('Taster · 6 × 6 × 4,3 mm · gerade · THT allgemein', ['Taster', '6 × 6 mm', 'THT allgemein']), '«6 × 6 mm» keeps «6 × 6 × 4,3 mm» (height open)');
$pruefe(! $rule->keeps('Taster · 6 × 6 × 5 mm · THT allgemein', ['6 × 6 × 4,3 mm']), '«6 × 6 × 4,3 mm» does not keep «6 × 6 × 5 mm»');
$pruefe(! $rule->keeps('Taster · 6 × 12 × 4,3 mm · THT allgemein', ['6 × 6 mm']), '«6 × 6 mm» does not keep «6 × 12 × 4,3 mm»');

echo "The picker's hits\n";
$ids  = static fn (array $hits): array => array_map(static fn (array $hit): int => (int) $hit['id'], $hits);
$open = $search(['__Taster', '6 × 6 mm']);
$pruefe(in_array($low, $ids($open), true) && in_array($high, $ids($open), true), 'the chip «6 × 6 mm» finds «6 × 6 × 4,3 mm» and «6 × 6 × 5 mm» in stock');
$pruefe(! in_array($wide, $ids($open), true), '… but not «6 × 12 × 4,3 mm»');
$exact = $search(['__Taster', '6 × 6 × 4,3 mm']);
$pruefe(in_array($low, $ids($exact), true) && ! in_array($high, $ids($exact), true), 'the chip «6 × 6 × 4,3 mm» finds «6 × 6 × 4,3 mm», not «6 × 6 × 5 mm»');
$pruefe($open !== [] && array_filter($open, static fn (array $hit): bool => ! str_ends_with((string) $hit['word'], ' · #' . (int) $hit['id'])) === [], 'every hit of «Bestand hinzufügen» ends on «· #ID»');

echo $fehler === 0 ? "size-chip-check: green\n" : "size-chip-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
