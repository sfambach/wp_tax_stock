<?php declare(strict_types=1);

/**
 * Beta 1.0.1 S13: «Ausbuchen» at the booked order item on «Eingebucht». A purchase booked in at one place opens the same
 * dialog as the material's lots, its lot and place fixed, posting the consumption (`verbrauch`); the dialog books it out.
 *
 *     php scripts/dev/booked-book-out-check.php [path/to/wordpress]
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

use TaxmodStock\Core\ReceiptChoice;
use TaxmodStock\WordPress\Admin\InboundPage;
use TaxmodStock\WordPress\InboundService;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$m = (array) wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'teil', 'node' => (string) $r['teile']],
    ['op' => 'set_values', 'record' => '@teil', 'values' => [(string) $r['label'] => '__Widerstand 1k S13']],
    ['op' => 'create_record', 'ref' => 'lager', 'node' => (string) $r['mat']],
    ['op' => 'set_values', 'record' => '@lager', 'values' => [(string) $r['m_ding'] => '@teil', (string) $r['m_einz'] => '0']],
    ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['ord']],
    ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $r['label'] => '__Bestellung S13', (string) $r['o_pos'] => ['k' => [
        (string) $r['label'] => '__Widerstand 1k', (string) $r['k_offen'] => '0', (string) $r['k_mod'] => '@teil', (string) $r['k_anz'] => $anzahlWert('10'),
    ]]]],
]]);
$refs = (array) ($m['refs'] ?? []);
if (! isset($refs['b'], $refs['teil'])) {
    echo 'setup: ', json_encode($m), "\n";
    exit(1);
}
$order    = (int) $refs['b'];
$purchase = (int) ((new StockService())->table('order')->all($order, $r['o_pos'])[0] ?? 0);
$place    = (int) $r['platz'];

(new StockService())->bookReceipt($order, [$purchase => ReceiptChoice::keep()->at($place)], current_time('Y-m-d'), '__Wareneingang S13');
$lots = (new InboundService(new StockService()))->lotsOf($purchase);
$pruefe(count($lots) === 1, 'setup: the receipt booked one lot at place #' . $place . ' (' . json_encode($lots) . ')');
$lot = (int) ($lots[0] ?? 0);

$_GET = ['page' => InboundPage::PAGE, 'tab' => 'booked'];
$html = (new InboundPage())->render();
$form = 'taxmod-stock-bookout-' . $lot . '-' . $place . '-form';
$pruefe(preg_match('/<td class="taxmod-stock-receipt-acts">(?:(?!<\/td>).)*?id="' . preg_quote($form, '/') . '"/s', $html) === 1,
    'S13: the booked order item carries the «Ausbuchen» dialog in its action cell (' . $form . ')');
$pruefe(preg_match('/id="' . preg_quote($form, '/') . '"[^>]*action="[^"]*admin-post\.php".*?name="lot" value="' . $lot . '".*?name="place" value="' . $place . '".*?value="verbrauch"/s', $html) === 1,
    'S13: the dialog fixes lot and place and posts the consumption');

echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
