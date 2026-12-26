<?php declare(strict_types=1);

/**
 * Stage 2.0 item B2 (provisional): the plausibility hints against a real WordPress. An order item that arrived before its order
 * was placed shows the hint in the receipt row and beside the order item; a plain one shows none; the hint never holds a
 * booking back. Rules are data: a filter that names no rule leaves every row quiet. The modeller's read of key values is gated
 * by its version (D-1422).
 *
 *     php scripts/dev/plausibility-check.php [path/to/wordpress]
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

use TaxmodStock\Core\Plausibility;
use TaxmodStock\Core\ReceiptChoice;
use TaxmodStock\WordPress\Admin\InboundPage;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\InboundService;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was, string $detail = '') use (&$fehler): void {
    printf("  %s %s%s\n", $gut ? 'ok  ' : 'FAIL', $was, $gut || $detail === '' ? '' : ' — ' . $detail);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

// The two dates the rule weighs: «Bestelldatum» at the order, «Angekommen am» at the order item.
$daten = (array) wp_get_ability('taxmod/apply')->execute(['changes' => [
    $field('o_dat', (string) $r['ord'], '__Bestelldatum', $date, 'composition', '0..1'),
    $field('k_ank', (string) $r['pur'], '__Angekommen am', $date, 'composition', '0..1'),
]]);
$dr = (array) ($daten['refs'] ?? []);

if (! isset($dr['o_dat'], $dr['k_ank'])) {
    echo 'date fields: ', json_encode($daten), "\n";
    exit(1);
}

$struktur['fields'] += ['order_date' => (int) $dr['o_dat'], 'purchase_arrived_on' => (int) $dr['k_ank']];
update_option(StockService::OPTION, $struktur);

$m = (array) wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'teil', 'node' => (string) $r['teile']],
    ['op' => 'set_values', 'record' => '@teil', 'values' => [(string) $r['label'] => '__Kondensator B2']],
    ['op' => 'create_record', 'ref' => 'lager', 'node' => (string) $r['mat']],
    ['op' => 'set_values', 'record' => '@lager', 'values' => [(string) $r['m_ding'] => '@teil', (string) $r['m_einz'] => '0']],
    ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['ord']],
    ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $r['label'] => '__Bestellung B2', (string) $dr['o_dat'] => '2026-12-20', (string) $r['o_pos'] => [
        'a' => [(string) $r['label'] => '__Kondensator früh', (string) $r['k_offen'] => '0', (string) $r['k_mod'] => '@teil', (string) $r['k_anz'] => $anzahlWert('10'), (string) $dr['k_ank'] => '2026-12-01'],
        'b' => [(string) $r['label'] => '__Kondensator recht', (string) $r['k_offen'] => '0', (string) $r['k_mod'] => '@teil', (string) $r['k_anz'] => $anzahlWert('10'), (string) $dr['k_ank'] => '2026-12-22'],
    ]]],
]]);
$refs = (array) ($m['refs'] ?? []);

if (! isset($refs['b'], $refs['teil'])) {
    echo 'setup: ', json_encode($m), "\n";
    exit(1);
}

$order     = (int) $refs['b'];
$stock     = new StockService();
$s         = $stock->structure();
$purchases = array_map('intval', $stock->table('order')->all($order, $r['o_pos']));
$early     = 0;
$plain     = 0;

foreach ($purchases as $purchase) {
    $label = (string) ($stock->labels('purchase')[$purchase] ?? '');
    $early = str_contains($label, 'früh') ? $purchase : $early;
    $plain = str_contains($label, 'recht') ? $purchase : $plain;
}

$pruefe($early > 0 && $plain > 0, 'setup: two order items of one order', json_encode($purchases));
$pruefe($s->hasField('order_date') && $s->hasField('purchase_arrived_on'), 'setup: the structure names both dates');

$hints = (new InboundService($stock))->plausibilityHints([$early, $plain]);
$pruefe(($hints[$early][0]['kind'] ?? '') === Plausibility::DATES && ($hints[$early][0]['ordered'] ?? '') === '2026-12-20', 'arrived before ordered: one hint with both dates', json_encode($hints));
$pruefe(! isset($hints[$plain]), 'a plain order item has no hint', json_encode($hints[$plain] ?? null));

// The receipt row (Zuordnen/Einlagern) as the page draws it.
$page   = new StockPage($stock);
$plan   = [$early => ['model' => (int) $refs['teil'], 'lock' => null], $plain => ['model' => (int) $refs['teil'], 'lock' => null]];
$look   = (new ReflectionMethod(StockPage::class, 'receiptLookups'))->invoke($page, $plan, false);
$row    = new ReflectionMethod(StockPage::class, 'receiptRow');
$first  = (string) $row->invoke($page, $order, $early, $plan[$early], $look, false, [], InboundPage::BACK, false);
$second = (string) $row->invoke($page, $order, $plain, $plan[$plain], $look, false, [], InboundPage::BACK, false);
$pruefe(str_contains($first, 'taxmod-stock-plausibility') && str_contains($first, wp_strip_all_tags(\Taxmod\WordPress\Admin\ListPage::date('2026-12-20'))), 'the receipt row of the early one shows the hint with the order date');
$pruefe(! str_contains($second, 'taxmod-stock-plausibility'), 'the receipt row of the plain one shows none');

// Beside the order item under the order, before anything is booked.
$details = (new ReflectionMethod(InboundPage::class, 'details'))->getClosure(new InboundPage(new InboundService($stock)));
$order0  = (new InboundService($stock))->ordersOf([$order])[$order] ?? null;
$pruefe($order0 !== null, 'setup: the order reads as an inbound order');

if ($order0 !== null) {
    $html = (string) $details($order0, \TaxmodStock\Core\InboundStage::Ordered, 'ordered', true, true);
    $pruefe(substr_count($html, 'taxmod-stock-plausibility') === 1, 'the order shows the hint once, at the early order item', (string) substr_count($html, 'taxmod-stock-plausibility'));
}

// Rules are data: a filter without rules leaves every row quiet.
$none = static fn (): array => [];
add_filter(InboundService::PLAUSIBILITY_RULES_FILTER, $none);
$pruefe((new InboundService(new StockService()))->plausibilityHints([$early, $plain]) === [], 'a filter that names no rule leaves every row quiet');
remove_filter(InboundService::PLAUSIBILITY_RULES_FILTER, $none);

// D-1422: the key values are read only from the modeller version on that has the door.
$pruefe(InboundService::readsQuantities() === (version_compare((string) \Taxmod\WordPress\Plugin::VERSION, \TaxmodStock\WordPress\Plugin::QUANTITIES_MODELLER, '>=')), 'the key values wait for the modeller version (D-1422)');

// Hint only: the receipt books the implausible order item as any other.
(new StockService())->bookReceipt($order, [$early => ReceiptChoice::keep()->at((int) $r['platz'])], current_time('Y-m-d'), '__Wareneingang B2');
$lots = (new InboundService(new StockService()))->lotsOf($early);
$pruefe(count($lots) === 1, 'the hint holds no booking back: the early order item is booked in', json_encode($lots));

echo $fehler === 0 ? "plausibility-check: all green\n" : "plausibility-check: $fehler red\n";
exit($fehler === 0 ? 0 : 1);
