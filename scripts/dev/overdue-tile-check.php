<?php declare(strict_types=1);

/**
 * The cockpit tile «Inbound overdue» against a local WordPress (Prüftor PR-9 on Lager #797): one order ordered 30 days ago
 * without a tracking number stands as overdue, one ordered two days ago does not; the tile shows count 1 and links to the
 * inbound list filtered to «overdue». Without an overdue order there is no tile.
 *
 *     php scripts/dev/overdue-tile-check.php [path/to/wordpress]
 *
 * Builds the small structure of lib/struktur.php. Uses the modeller's no-write bracket: nothing survives the run
 * (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$kind      = 'aggregation';
$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InboundOrder;
use TaxmodStock\WordPress\Admin\CockpitPage;
use TaxmodStock\WordPress\Admin\InboundPage;
use TaxmodStock\WordPress\Admin\PeriodPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$heute = current_time('Y-m-d');
$vor   = static fn (int $tage): string => gmdate('Y-m-d', (int) strtotime($heute . ' -' . $tage . ' days'));

$roh = $apply([
    ['op' => 'create_node', 'ref' => 'contact', 'name' => '__Kontakte', 'parent' => 402],
    ['op' => 'create_node', 'name' => '__Firmen', 'parent' => '@contact'],
    $field('o_best', $r['ord'], 'Bestellt am', $date, 'composition', '0..1'),
    $field('o_ein', $r['ord'], 'Eingegangen am', $date, 'composition', '0..1'),
    $field('o_sn', $r['ord'], 'Sendungsnummer', $text, 'composition', '0..*'),
    ['op' => 'create_record', 'ref' => 'alt', 'node' => $r['ord']],
    ['op' => 'set_values', 'record' => '@alt', 'values' => [(string) $r['label'] => '__Überfällig', '@o_best' => $vor(InboundOrder::ORDERED_DAYS + 16)]],
    ['op' => 'create_record', 'ref' => 'neu', 'node' => $r['ord']],
    ['op' => 'set_values', 'record' => '@neu', 'values' => [(string) $r['label'] => '__Frisch', '@o_best' => $vor(2)]],
]);
$o = (array) ($roh['refs'] ?? []);

if (! isset($o['alt'], $o['neu'], $o['o_best'])) {
    echo "NICHTS GEPRÜFT: the orders could not be built\n";
    exit(2);
}

$struktur['nodes']['contact'] = (int) $o['contact'];
update_option(StockService::OPTION, $struktur);
update_option('taxmod_import_targets', ['order_fields' => ['ordered_at' => (int) $o['o_best'], 'received_at' => (int) $o['o_ein'], 'tracking' => (int) $o['o_sn']]]);

$label = __('Inbound overdue', 'taxmod-stock');
$tile  = static function () use ($label): ?array {
    $_GET = ['page' => CockpitPage::PAGE];

    try {
        $html = (new CockpitPage())->render();
    } catch (\Throwable $e) {
        return ['error' => get_class($e) . ': ' . $e->getMessage()];
    }

    $cut  = strpos($html, 'id="' . PeriodPage::ANCHOR . '"');
    $due  = $cut === false ? $html : substr($html, 0, $cut);
    $want = '~<a class="taxmod-tile([^"]*)" href="([^"]*)"><span class="taxmod-tile-label">' . preg_quote(esc_html($label), '~') . '</span>(.*?)</a>~s';

    return preg_match($want, $due, $m) === 1 ? ['class' => $m[1], 'href' => html_entity_decode($m[2]), 'body' => $m[3]] : null;
};

$t = $tile();
$pruefe($t !== null && ! isset($t['error']), 'the cockpit shows the tile «' . $label . '»' . (isset($t['error']) ? ' (' . $t['error'] . ')' : ''));
$pruefe($t !== null && str_contains((string) ($t['body'] ?? ''), '<span class="taxmod-tile-figure">1<'), 'it counts the one overdue order, not the fresh one nor those without a date');
$pruefe($t !== null && str_contains((string) ($t['class'] ?? ''), 'is-alert'), 'it is red');
$pruefe($t !== null && ($t['href'] ?? '') === InboundPage::url(['tab' => 'all', 'filter' => 'overdue']), 'it links to the inbound list filtered to «overdue»');

$apply([['op' => 'set_values', 'record' => (string) $o['alt'], 'values' => [(string) $o['o_best'] => $vor(3)]]]);
$pruefe($tile() === null, 'without an overdue order there is no tile');

printf("\n%s\n", $fehler === 0 ? 'overdue-tile-check: green' : "overdue-tile-check: {$fehler} FAIL");
exit($fehler === 0 ? 0 : 1);
