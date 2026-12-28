<?php declare(strict_types=1);

/**
 * Stefan 28.12.2026 (D-1854 follow-up, Prüftor): an order's head shows its supplier's logo — the first picture of the contact's own
 * «Bilder» (role contact_images). A picture in any other field of the contact is no logo; without the role there is none.
 *
 *     php scripts/dev/supplier-logo-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'aggregation';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\InboundPage;
use TaxmodStock\WordPress\Admin\PurchasePage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$k    = $apply([
    ['op' => 'create_node', 'ref' => 'contact', 'name' => '__Kontakte', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'firmen', 'name' => '__Lieferant', 'parent' => '@contact'],
    $field('kb', '@contact', '__Bilder', $text, 'composition', '0..*'),
    $field('foto', '@contact', '__Foto', $text, 'composition', '0..*'),
    ['op' => 'create_record', 'ref' => 'mit', 'node' => '@firmen', 'values' => [(string) $r['label'] => '__Logo-Firma']],
    ['op' => 'create_record', 'ref' => 'ohne', 'node' => '@firmen', 'values' => [(string) $r['label'] => '__Foto-Firma']],
    ['op' => 'create_record', 'ref' => 'o1', 'node' => (int) $r['ord'], 'values' => [(string) $r['o_hand'] => '__Logo-Firma']],
    ['op' => 'create_record', 'ref' => 'o2', 'node' => (int) $r['ord'], 'values' => [(string) $r['o_hand'] => '__Foto-Firma']],
    // Earth 28.12. (Amazon 68840, 68897): the firm only as a reference, the merchant text empty.
    $field('plat', (int) $r['ord'], '__Plattform', '@firmen', 'aggregation', '0..1'),
    ['op' => 'create_record', 'ref' => 'o3', 'node' => (int) $r['ord']],
])['refs'] ?? [];
$pruefe(isset($k['contact'], $k['kb'], $k['foto'], $k['mit'], $k['ohne'], $k['o1'], $k['o2']), 'two firms, «Bilder» and another picture field, an order of each');

$png  = wp_upload_bits('taxmod-logo-' . wp_generate_password(6, false) . '.png', null, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
$bild = (int) wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'taxmod logo', 'post_status' => 'inherit'], $png['file']);
wp_update_attachment_metadata($bild, wp_generate_attachment_metadata($bild, $png['file']));
(new StockService())->write([
    ['op' => 'set_values', 'record' => (string) $k['o3'], 'values' => [(string) $k['plat'] => (string) $k['mit']]],
    ['op' => 'set_values', 'record' => (string) $k['mit'], 'values' => [(string) $k['kb'] => ['values' => ['media:' . $bild]]]],
    ['op' => 'set_values', 'record' => (string) $k['ohne'], 'values' => [(string) $k['foto'] => ['values' => ['media:' . $bild]]]],
]);

$struktur = get_option(StockService::OPTION);
$struktur['nodes']['firm'] = (int) $k['contact'];
$struktur['fields']['order_platform'] = (int) $k['plat'];
unset($struktur['fields']['contact_images']);
update_option(StockService::OPTION, $struktur);

$logo = static function (int $order): string {
    $page = new InboundPage();
    $call = new ReflectionMethod($page, 'supplierLogo');

    return (string) $call->invoke($page, $order);
};
$file = basename($png['file'], '.png');

$pruefe($logo((int) $k['o1']) === '' && (new StockService())->firmLogos([(int) $k['mit']]) === [(int) $k['mit'] => 0], '(a) without the role contact_images no logo, even with a picture in «Bilder»');

$struktur['fields']['contact_images'] = (int) $k['kb'];
update_option(StockService::OPTION, $struktur);

$mit = $logo((int) $k['o1']);
$pruefe(str_contains($mit, 'taxmod-record-head-image') && str_contains($mit, $file) && str_contains($mit, 'kontakt=' . $k['mit']), '(b) with the role and a picture in «Bilder» the head shows it, linked to the contact');
$pruefe($logo((int) $k['o2']) === '', '(c) a contact whose picture is in another field shows no logo');
$pruefe((new StockService())->firmLogos([(int) $k['mit'], (int) $k['ohne']]) === [(int) $k['mit'] => $bild, (int) $k['ohne'] => 0], '(d) firmLogos reads both firms in one call: logo / none');

$stock = new StockService();
$kopf  = (array) ((new ReflectionMethod(PurchasePage::class, 'orderView'))->invoke(new PurchasePage($stock), 'bestellt', (int) $k['o3'], $stock->table('order'), $stock->table('purchase'))['head'] ?? []);
$pruefe(str_contains((string) ($kopf['line'] ?? ''), '__Logo-Firma') && str_contains((string) ($kopf['line'] ?? ''), 'kontakt=' . $k['mit']) && ($kopf['pictures'] ?? []) === [(int) $k['mit']],
    '(e) Einkauf: an order with a firm reference and an empty merchant text names the supplier in the head and asks for its logo');

wp_delete_attachment($bild, true);

echo $fehler === 0 ? "supplier-logo-check: all ok\n" : "supplier-logo-check: {$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
