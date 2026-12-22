<?php declare(strict_types=1);

/**
 * «Als Set einlagern» with more kinds than rows (Stefan 22.12.: a fuse set of 11 kinds × 5 pieces, the form had 6 rows and
 * could not be kept): rows are added and removed, the form is kept without booking, the place is the one the receipt row
 * proposes, the set content prefills its rows — and a set of 11 rows really books.
 *
 *     php scripts/dev/set-rows-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php` with the set content of D-1381; runs inside the modeller's no-write clamp: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$privat = static function (object $on, string $method, mixed ...$args): mixed {
    $m = new ReflectionMethod($on, $method);

    return $m->invoke($m->isStatic() ? null : $on, ...$args);
};
$antwort = static function (mixed $result, string $step): array {
    if (is_wp_error($result) || ! is_array($result) || ! isset($result['refs'])) {
        echo $step, ': ', is_wp_error($result) ? $result->get_error_message() : json_encode($result, JSON_UNESCAPED_UNICODE), "\n";
        exit(1);
    }

    return (array) $result['refs'];
};

// The set content (D-1381) and eleven kinds; the set material lies at «Platinen», the goods-in place is «Lager».
$aenderungen = [
    ['op' => 'create_node', 'ref' => 'sinh', 'name' => '__Set-Inhalt', 'parent' => (string) $r['mat']],
    ['op' => 'add_field', 'ref' => 'sinh_mat', 'node' => '@sinh', 'target' => 402, 'name' => '__Material', 'kind' => 'aggregation', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'sinh_menge', 'node' => '@sinh', 'target' => $decimal, 'name' => '__Menge', 'kind' => 'composition', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'sinh_feld', 'node' => (string) $r['mat'], 'target' => '@sinh', 'name' => '__Set-Inhalt', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'ausset', 'node' => (string) $r['lot'], 'target' => (string) $r['lot'], 'name' => '__aus Set', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'set', 'node' => (string) $r['teile']],
    ['op' => 'set_values', 'record' => '@set', 'values' => [(string) $r['label'] => '__PTC-Set 11 Sorten']],
    ['op' => 'create_record', 'ref' => 'setlager', 'node' => (string) $r['mat']],
    ['op' => 'set_values', 'record' => '@setlager', 'values' => [(string) $r['m_ding'] => '@set', (string) $r['m_einz'] => '0', (string) $r['m_ort'] => (string) $r['platz']]],
];
foreach (['0,5', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10'] as $i => $ampere) {
    $aenderungen[] = ['op' => 'create_record', 'ref' => 'ptc' . $i, 'node' => (string) $r['teile']];
    $aenderungen[] = ['op' => 'set_values', 'record' => '@ptc' . $i, 'values' => [(string) $r['label'] => '__PTC ' . $ampere . ' A']];
}
$m = $antwort(wp_get_ability('taxmod/apply')->execute(['changes' => $aenderungen]), 'setup');
$sorten = array_map(static fn (int $i): int => (int) $m['ptc' . $i], range(0, 10));

$bestellung = static fn (string $ref, string $anzahl = '1'): array => $antwort(wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['ord']],
    ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $r['label'] => $ref, (string) $r['o_pos'] => ['k' => [
        (string) $r['label'] => 'HUABAN 11 Typen x 5 Stück', (string) $r['k_offen'] => '0', (string) $r['k_mod'] => (string) $m['set'],
        (string) $r['k_anz'] => $anzahlWert($anzahl), (string) $r['k_preis'] => ['neu' => ['4234' => '0.2727272727']], (string) $r['k_ges'] => ['neu' => ['4234' => '15.00']],
    ]]]],
]]), $ref);
$teilVon  = static fn (int $order): int => (int) ((new StockService())->table('order')->all($order, $r['o_pos'])[0] ?? 0);
// Bought as «55 Stück», the way Amazon sells it (Stefan's set 22.12.).
$erste    = $bestellung('Set-Bestellung 1', '55');
$order    = (int) $erste['b'];
$purchase = $teilVon($order);

update_option(StockService::OPTION, array_replace_recursive($struktur, [
    'nodes'  => ['set_content' => $m['sinh']],
    'fields' => ['lager_set_content' => $m['sinh_feld'], 'set_content_thing' => $m['sinh_mat'], 'set_content_quantity' => $m['sinh_menge'], 'lot_from_set' => $m['ausset']],
]));
update_option(StockService::RECEIPT_INBOUND, (int) $r['lager']);

$page  = new StockPage();
$form  = static fn (int $o, int $p): string => (string) $privat($page, 'setForm', $o, $p, '');
$zeilen = static fn (string $html): int => preg_match_all('/name="rows\[\d+\]\[quantity\]"/', $html);
// The place chooser ticks the chosen place among its radios.
$ort   = static fn (string $html): int => preg_match('/<input type="radio" name="location" value="(\d+)" checked>/', $html, $t) === 1 ? (int) $t[1] : 0;

$html = $form($order, $purchase);
$pruefe($purchase > 0 && $zeilen($html) === 6, 'a set without set content opens with six rows (' . $zeilen($html) . ')');
$pruefe(str_contains($html, 'value="setzeile"') && str_contains($html, 'value="setentwurf"') && preg_match_all('/value="setzeileweg-\d+"/', $html) === 6,
    'Stefan 22.12.: the bar has «Speichern» and «Zeile hinzufügen», every row its «Zeile entfernen»');
$pruefe(str_contains($html, 'href="' . esc_url(\TaxmodStock\WordPress\Admin\InboundPage::url(['order' => $order])) . '"')
    && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php'), "if (in_array(\$kind, ['seteinlagern', 'aufteilen'], true) && ! (\$failed ?? false)) {\n            \$fromCockpit = true;"),
    'Stefan 22.12. (empty page after «Set einlagern»): booking and «Abbrechen» go back to the goods receipt');
$pruefe($ort($html) === (int) $r['platz'], 'Stefan 22.12.: the place is the one the receipt row proposes (the material\'s own), not the goods-in place (' . $ort($html) . ')');

// Six rows typed, «Zeile hinzufügen» five times: eleven rows, all typed values kept.
$post = static function (array $rows, string $location = ''): void {
    $_POST = ['purchase' => (string) $GLOBALS['purchase'], 'order' => (string) $GLOBALS['order'], 'head' => (string) $GLOBALS['m']['set'], 'location' => $location, 'write_wanted' => '1', 'sets' => '1', 'rows' => $rows];
};
$typed = static fn (int $n): array => array_map(static fn (int $thing): array => ['thing' => (string) $thing, 'quantity' => '5'], array_slice($sorten, 0, $n));
$post($typed(6), (string) $r['platz']);
$privat($page, 'keepSetDraft', $purchase, true, null);
for ($mehr = 0; $mehr < 4; $mehr++) {
    $draft = $privat($page, 'setDraft', $purchase);
    $post(array_map(static fn (array $row): array => ['thing' => (string) $row['thing'], 'quantity' => $row['quantity']], $draft['rows']), (string) $r['platz']);
    $privat($page, 'keepSetDraft', $purchase, true, null);
}
$html = $form($order, $purchase);
$pruefe($zeilen($html) === 11 && substr_count($html, 'name="rows[5][quantity]" value="5"') + substr_count($html, 'value="5" name="rows[5][quantity]"') === 1,
    'Stefan 22.12.: «Zeile hinzufügen» five times makes eleven rows; the typed rows are kept (' . $zeilen($html) . ')');

// «Zeile entfernen» on row 2 takes that row, the others move up.
$draft = $privat($page, 'setDraft', $purchase);
$post(array_map(static fn (array $row): array => ['thing' => (string) $row['thing'], 'quantity' => $row['quantity']], $draft['rows']), (string) $r['platz']);
$privat($page, 'keepSetDraft', $purchase, false, 2);
$weg = $privat($page, 'setDraft', $purchase);
$pruefe(count($weg['rows']) === 10 && ! in_array($sorten[2], array_column($weg['rows'], 'thing'), true) && $weg['rows'][2]['thing'] === $sorten[3],
    'Stefan 22.12.: «Zeile entfernen» takes just that row');

// «Speichern» keeps the form without booking: it opens again as it was left.
$post(array_merge($typed(11), [['thing' => '', 'quantity' => '']]), (string) $r['platz']);
$privat($page, 'keepSetDraft', $purchase, false, null);
$s    = new StockService();
$html = $form($order, $purchase);
$pruefe($zeilen($html) === 12 && $s->ledger()->lotsOf($sorten[0]) === [] && str_contains($html, 'data-per-set="0"'),
    'Stefan 22.12. «kann das set auch nicht zwischenspeichern»: «Speichern» keeps the form, nothing is booked');

// The set of eleven rows booked: eleven sub-lots of 5, the set content written, the kept form gone.
$post(array_merge($typed(11), [['thing' => '', 'quantity' => '']]), (string) $r['platz']);
$gebucht = null;
try {
    $gebucht = $privat($page, 'bookSet', $order, $purchase, '2026-12-22');
} catch (\Throwable $e) {
    echo '  booking: ', $e->getMessage(), "\n";
}
$s     = new StockService();
$fuenf = array_filter($sorten, static fn (int $thing): bool => count($s->ledger()->lotsOf($thing)) === 1 && abs($s->ledger()->stockOf($thing) - 5.0) < 1e-9);
$soll  = $s->setContentOf((int) $m['set']);
$pruefe(is_array($gebucht) && count($fuenf) === 11, 'a set of eleven rows books eleven sub-lots of 5 each (' . count($fuenf) . ')');
$pruefe(count($soll) === 11 && array_filter($soll, static fn (float $q): bool => abs($q - 5.0) > 1e-9) === [], 'the rows per set are written as the set content: 11 × 5');
$kopf    = (int) ($s->ledger()->lotsOf((int) $m['set'])[0] ?? 0);
$platzOk = array_filter([...$sorten, (int) $m['set']], static fn (int $thing): bool => ($lot = (int) ($s->ledger()->lotsOf($thing)[0] ?? 0)) > 0 && $s->ledger()->restAt($lot, (int) $r['platz']) > 0.0);
$pruefe($kopf > 0 && abs($s->ledger()->stockOf((int) $m['set']) - 1.0) < 1e-9, 'Stefan 22.12. (55 sets booked for one): the head lot holds the one set the form names (' . $s->ledger()->stockOf((int) $m['set']) . ')');
$pruefe(count($platzOk) === 12, 'Stefan 22.12. (all on «ALI-IMP»): the place chosen in the set form is where head and sub-lots lie (' . count($platzOk) . ' of 12)');
// The value as the screen words it («0,2727 €»), read back to a number.
$wert = static fn (int $lot): float => (float) str_replace(',', '.', (string) preg_replace('/[^0-9,.-]/', '', (string) ($s->fieldWords([$lot], ['lot_value'])['lot_value'][$lot] ?? '')));
$pruefe($kopf > 0 && abs($wert($kopf)) < 1e-9 && abs($wert((int) $s->ledger()->lotsOf($sorten[0])[0]) - 15.0 / 55.0) < 1e-4,
    'D-1681: the head lot is worth 0, each piece 15 € ÷ 55 (head ' . ($kopf > 0 ? $wert($kopf) : '—') . ')');
$pruefe($privat($page, 'setDraft', $purchase) === null, 'the kept form is gone once the set is put away');
$ueber = array_filter((new StockService())->consistency('2000-01-01')['overbooked'], static fn (array $f): bool => (int) $f['purchase'] === (int) $purchase);
$pruefe($ueber === [], 'Ablauf-Test 23.12. (S08 «überbucht» +1): one set of 55 pieces — head and eleven sub-lots — is not overbooked (' . count($ueber) . ')');

// The next set of the same material opens with its eleven kinds prefilled, room for three more, and the pieces it wants.
// Bought as «55 Stück» (the pieces, as Amazon sells it): the form makes it one set of 55 pieces.
$zweite    = $bestellung('Set-Bestellung 2', '55');
$purchase2 = $teilVon((int) $zweite['b']);
$html      = (string) $privat(new StockPage(), 'setForm', (int) $zweite['b'], $purchase2, '');
$voll      = array_filter($sorten, static fn (int $thing): bool => str_contains($html, 'value="' . $thing . '"'));
$pruefe($zeilen($html) === 14 && count($voll) === 11 && str_contains($html, 'data-per-set="55"') && preg_match('/name="sets"[^>]*value="1"|value="1"[^>]*name="sets"/', $html) === 1
    && preg_match_all('/name="rows\[\d+\]\[quantity\]"[^>]*value="5"|value="5"[^>]*name="rows\[\d+\]\[quantity\]"/', $html) === 11,
    'a purchase of 55 pieces opens as 1 set: eleven rows of 5 prefilled (14 with room), 55 pieces per set (' . $zeilen($html) . ' rows, ' . count($voll) . ' prefilled)');

$_POST = [];
echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
