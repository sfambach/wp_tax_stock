<?php declare(strict_types=1);

/**
 * Stage 1.7 «Scan-Seite» (provisional): a material code shows the material with its places and quantity, a lot code the lot's
 * places, an unknown code a warning; each card carries the stock's links. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/scan-page-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use TaxmodStock\WordPress\Admin\ScanPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$stock = new StockService();
$s     = $stock->structure();
$door  = new \Taxmod\WordPress\ModelDoor();
// A place of its own: a test site may hold none that reserves nothing.
$place = (int) ($door->write([['op' => 'create_record', 'node' => $s->node('location'), 'values' => [(string) $s->field('label') => '__scan place']]])['applied'][0]['id'] ?? 0);
$stock = new StockService();
$thing = (int) ($door->write([['op' => 'create_record', 'node' => $door->targetOf($s->field('lot_thing')), 'values' => [(string) $s->field('label') => '__scan Buzzer 3V']]])['applied'][0]['id'] ?? 0);
$stock->bookCorrection([['thing' => $thing, 'place' => $place, 'quantity' => '7']], '__scan stock for the scan check', '2026-12-23');
$stock = new StockService();
$lot   = (int) ($stock->ledger()->lotsOf($thing)[0] ?? 0);
$check($thing > 0 && $lot > 0, 'a material of its own with one lot of 7');

$page = static function (string $code) use ($stock): string {
    $_GET = ['page' => 'taxmod-lager-cockpit', ScanPage::VIEW => '1', ScanPage::FIELD => $code];

    return (new ScanPage($stock))->render();
};

$html = $page('');
$check(str_contains($html, 'taxmod-stock-scan-code') && str_contains($html, 'taxmod-scan-button') && ! str_contains($html, 'taxmod-stock-scan-card'), 'the empty page is one field with the camera button');

$html = $page('M-' . $thing);
$check(substr_count($html, 'taxmod-stock-scan-card') === 1 && str_contains($html, '__scan Buzzer 3V') && str_contains($html, '>7<'), 'a material code shows the material, its place and quantity', strip_tags(substr($html, (int) strpos($html, 'taxmod-stock-scan-card'), 400)));
$check(str_contains($html, 'button-large'), 'the card carries the stock links as large buttons');

$html = $page('P-' . $lot);
$check(substr_count($html, 'taxmod-stock-scan-card') === 1 && str_contains($html, '#' . $lot) && str_contains($html, '>7<'), 'a lot code shows the lot with its places');

$html = $page('zz-nothing-' . wp_generate_password(6, false));
$check(str_contains($html, 'notice-warning') && ! str_contains($html, 'taxmod-stock-scan-card'), 'an unknown code warns and shows no card');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
