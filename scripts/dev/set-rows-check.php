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
    // The lot's «Bemerkung» carries the D-1646 mark of a purchase counted in pieces, as live.
    ['op' => 'add_field', 'ref' => 'l_bem', 'node' => (string) $r['lot'], 'target' => (string) $text, 'name' => '__Bemerkung', 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'set', 'node' => (string) $r['teile']],
    ['op' => 'set_values', 'record' => '@set', 'values' => [(string) $r['label'] => '__PTC-Set 11 Sorten']],
    ['op' => 'create_record', 'ref' => 'setlager', 'node' => (string) $r['mat']],
    ['op' => 'set_values', 'record' => '@setlager', 'values' => [(string) $r['m_ding'] => '@set', (string) $r['m_einz'] => '0', (string) $r['m_ort'] => (string) $r['platz']]],
];
// Two more set materials without a set content (beta 1.0.1, S08): one bought as «55 St», one as «1 St» à 15 €.
foreach (['set4' => '__PTC-Set ohne Soll A', 'set5' => '__PTC-Set ohne Soll B'] as $ref => $label) {
    $aenderungen[] = ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $r['teile']];
    $aenderungen[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $r['label'] => $label]];
}
foreach (['0,5', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10'] as $i => $ampere) {
    $aenderungen[] = ['op' => 'create_record', 'ref' => 'ptc' . $i, 'node' => (string) $r['teile']];
    $aenderungen[] = ['op' => 'set_values', 'record' => '@ptc' . $i, 'values' => [(string) $r['label'] => '__PTC ' . $ampere . ' A']];
}
$m = $antwort(wp_get_ability('taxmod/apply')->execute(['changes' => $aenderungen]), 'setup');
$sorten = array_map(static fn (int $i): int => (int) $m['ptc' . $i], range(0, 10));

$bestellung = static fn (string $ref, string $anzahl = '1', string $preis = '0.2727272727', string $setRef = 'set'): array => $antwort(wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['ord']],
    ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $r['label'] => $ref, (string) $r['o_pos'] => ['k' => [
        (string) $r['label'] => 'HUABAN 11 Typen x 5 Stück', (string) $r['k_offen'] => '0', (string) $r['k_mod'] => (string) $m[$setRef],
        (string) $r['k_anz'] => $anzahlWert($anzahl), (string) $r['k_preis'] => ['neu' => ['4234' => $preis]], (string) $r['k_ges'] => ['neu' => ['4234' => '15.00']],
    ]]]],
]]), $ref);
$teilVon  = static fn (int $order): int => (int) ((new StockService())->table('order')->all($order, $r['o_pos'])[0] ?? 0);
// Bought as «55 Stück», the way Amazon sells it (Stefan's set 22.12.).
$erste    = $bestellung('Set-Bestellung 1', '55');
$order    = (int) $erste['b'];
$purchase = $teilVon($order);

update_option(StockService::OPTION, array_replace_recursive($struktur, [
    'nodes'  => ['set_content' => $m['sinh']],
    'fields' => ['lager_set_content' => $m['sinh_feld'], 'set_content_thing' => $m['sinh_mat'], 'set_content_quantity' => $m['sinh_menge'], 'lot_from_set' => $m['ausset'], 'description' => $m['l_bem']],
]));
update_option(StockService::RECEIPT_INBOUND, (int) $r['lager']);

$page  = new StockPage();
$form  = static fn (int $o, int $p): string => (string) $privat($page, 'setForm', $o, $p, '');
$zeilen = static fn (string $html): int => preg_match_all('/name="rows\[\d+\]\[quantity\]"/', $html);
// The place chooser ticks the chosen place among its radios.
$ort   = static fn (string $html): int => preg_match('/<input type="radio" name="location" value="(\d+)" checked>/', $html, $t) === 1 ? (int) $t[1] : 0;

$html = $form($order, $purchase);
$pruefe($purchase > 0 && $zeilen($html) === 6, 'a set without set content opens with six rows (' . $zeilen($html) . ')');
// Beta 1.0.1 (S08, Stefan 22.12. the same): 55 pieces bought, no set content yet — 1 set proposed, not 55.
$satz = static fn (string $html): string => preg_match('/name="sets"[^>]*value="([^"]*)"|value="([^"]*)"[^>]*name="sets"/', $html, $t) === 1 ? ($t[1] !== '' ? $t[1] : ($t[2] ?? '')) : '?';
$pruefe($satz($html) === '1' && str_contains($html, 'data-bought="55"') && str_contains($html, 'data-bought-differs="'),
    'beta 1.0.1 S08: «55 St» without a set content proposes 1 set (not 55) and carries the 55 pieces for the hint (' . $satz($html) . ')');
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
// Stage 1.1 P1: a kept form says since when, and «Gespeicherte Maske verwerfen» is offered; a form never kept says neither.
$kept = $privat($page, 'setDraft', $purchase);
$pruefe(($kept['saved'] ?? 0) > time() - 60 && str_contains($html, 'Gespeicherte Set-Maske vom') && str_contains($html, 'value="setentwurfweg"'),
    'P1: the kept form names its date and offers «Gespeicherte Maske verwerfen»');
$ohne = (string) $privat($page, 'setForm', $order, $purchase + 1000000, '');
$pruefe(! str_contains($ohne, 'value="setentwurfweg"'), 'P1: a form never kept offers no discard');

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

// Plan 1.1 P1 (Stefan 22.12. «Set bleibt zusammen»): on «Eingebucht» the eleven kinds fold under the set's line, one place and one day for the set.
$went = (array) $privat(new \TaxmodStock\WordPress\Admin\InboundPage(), 'whereItWent', $purchase);
$pruefe(str_contains((string) ($went['material'] ?? ''), 'taxmod-stock-set-parts') && substr_count((string) $went['material'], '<li>') === 11
    && substr_count((string) ($went['place'] ?? ''), '<br>') === 0 && substr_count((string) ($went['date'] ?? ''), '<br>') === 0,
    'Plan 1.1 P1: «Eingebucht» folds the 11 kinds under the set, one place and one day in the row (' . substr_count((string) ($went['material'] ?? ''), '<li>') . ' folded)');
// In the place's stock the parts follow the head, hidden, and «11 Sorten im Set» on the head opens them.
$ansicht = new StockPage();
$privat($ansicht, 'placeStock', (int) $r['platz'], $s->locationTree());
$platz   = (string) ((new ReflectionProperty($ansicht, 'opened'))->getValue($ansicht)['details'] ?? '');
$pruefe(substr_count($platz, 'taxmod-stock-set-part"') === 11 && str_contains($platz, 'data-taxmod-stock-set-fold="' . $kopf . '"'),
    'Plan 1.1 P1: the place lists the 11 parts folded under the set head (' . substr_count($platz, 'taxmod-stock-set-part"') . ')');

// Earth 23.12. (the set lay on page 3 of a place of 132 lots): 49 lots before the set — the 50th row of page 1 is the set's head,
// and its eleven folded parts stay on that page with it (50 rows a page before: the parts fell onto page 2, out of reach).
$antwort(wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $r['platz'], 'values' => [(string) $r['lo_vater'] => (string) $r['lager']]]]]), 'platz unter lager');
\TaxmodStock\WordPress\Plugin::booking(static fn () => (new StockService())->bookInventory(
    array_map(static fn (int $i): \TaxmodStock\Core\InventoryRow => new \TaxmodStock\Core\InventoryRow(null, new \TaxmodStock\Core\NewThing($r['teile'], '__Füller ' . $i), '__Füller ' . $i, '1', null, ''), range(1, 49)),
    '2026-12-23',
    'Inventur'
));
$seite = static function (int $paged) use ($privat, $r): string {
    $_GET['paged'] = (string) $paged;
    $view = new StockPage();
    $privat($view, 'placeStock', (int) $r['lager'], (new StockService())->locationTree());
    unset($_GET['paged']);

    return (string) ((new ReflectionProperty($view, 'opened'))->getValue($view)['details'] ?? '');
};
$eins = $seite(1);
$pruefe(substr_count($eins, 'data-taxmod-stock-lot="') === 61 && str_contains($eins, 'data-taxmod-stock-set-fold="' . $kopf . '"') && substr_count($eins, 'taxmod-stock-set-part"') === 11,
    'Earth 23.12.: a page never ends between a set head and its parts (page 1: ' . substr_count($eins, 'data-taxmod-stock-lot="') . ' rows, ' . substr_count($eins, 'taxmod-stock-set-part"') . ' parts)');

// The next set of the same material opens with its eleven kinds prefilled, room for three more, and the pieces it wants.
// Bought as «55 Stück» (the pieces, as Amazon sells it): the form makes it one set of 55 pieces.
$zweite    = $bestellung('Set-Bestellung 2', '55');
$purchase2 = $teilVon((int) $zweite['b']);
$html      = (string) $privat(new StockPage(), 'setForm', (int) $zweite['b'], $purchase2, '');
$voll      = array_filter($sorten, static fn (int $thing): bool => str_contains($html, 'value="' . $thing . '"'));
$pruefe($zeilen($html) === 14 && count($voll) === 11 && str_contains($html, 'data-per-set="55"') && preg_match('/name="sets"[^>]*value="1"|value="1"[^>]*name="sets"/', $html) === 1
    && preg_match_all('/name="rows\[\d+\]\[quantity\]"[^>]*value="5"|value="5"[^>]*name="rows\[\d+\]\[quantity\]"/', $html) === 11,
    'a purchase of 55 pieces opens as 1 set: eleven rows of 5 prefilled (14 with room), 55 pieces per set (' . $zeilen($html) . ' rows, ' . count($voll) . ' prefilled)');

// Stefan 22.12. (JST-XH: «1 St» = 1 set à 7,99 €, each of 460 pieces worth 7,99 €): bought as «1 St» à 15 €, the set receipt
// counts the purchase in pieces in its own act — 55 St à 15 € ÷ 55, 15 € in all — and «Set ändern» and «Rückgängig» count it in
// sets again; put away a second time it is converted once, not twice.
$dritte    = $bestellung('Set-Bestellung 3', '1', '15.00');
$order3    = (int) $dritte['b'];
$purchase3 = $teilVon($order3);
$kauf      = static function (int $p) use ($r): array {
    $s     = new StockService();
    $st    = $s->structure();
    $rows  = $s->table('purchase');
    $money = $s->purchaseMoney([$p]);
    $betrag = static fn (string $key): ?float => ($part = $rows->first($p, $st->field($key))) === null ? null : (float) $money->first((int) $part, $st->field('money_amount'));

    return ['anzahl' => (float) ($rows->first($p, $st->field('purchase_quantity')) ?? 0), 'preis' => $betrag('purchase_unit_price'), 'gesamt' => $betrag('purchase_total_price')];
};
// The set's value in stock: every lot of the purchase, its rest times its «Wert je Stück».
$setWert = static function (int $p): float {
    $s     = new StockService();
    $lots  = $s->table('lot');
    $wort  = static fn (int $lot): float => (float) str_replace(',', '.', (string) preg_replace('/[^0-9,.-]/', '', (string) ($s->fieldWords([$lot], ['lot_value'])['lot_value'][$lot] ?? '')));
    $summe = 0.0;
    foreach ($lots->ids() as $lot) {
        if ((int) $lots->first($lot, $s->structure()->field('lot_purchase')) === $p) {
            $summe += $s->ledger()->restOf($lot) * $wort($lot);
        }
    }

    return $summe;
};
$einlagern = static function () use ($privat, $typed, $order3, $purchase3, $m): ?array {
    $_POST = ['purchase' => (string) $purchase3, 'order' => (string) $order3, 'head' => (string) $m['set'], 'location' => '', 'write_wanted' => '1', 'sets' => '1', 'rows' => $typed(11)];
    try {
        return $privat(new StockPage(), 'bookSet', $order3, $purchase3, '2026-12-22');
    } catch (\Throwable $e) {
        echo '  booking: ', $e->getMessage(), "\n";

        return null;
    }
};
$kopfVon = static function (int $p) use ($m): int {
    $s    = new StockService();
    $lots = $s->table('lot');
    foreach ($s->ledger()->lotsOf((int) $m['set']) as $lot) {
        if ((int) $lots->first((int) $lot, $s->structure()->field('lot_purchase')) === $p && $s->ledger()->restOf((int) $lot) > 0.0) {
            return (int) $lot;
        }
    }

    return 0;
};
$vorher = $kauf($purchase3);
$pruefe(abs($vorher['anzahl'] - 1.0) < 1e-9 && abs((float) $vorher['preis'] - 15.0) < 1e-9, 'the third purchase counts one set à 15 € (' . json_encode($vorher) . ')');
$einlagern();
$nach = $kauf($purchase3);
$pruefe(abs($nach['anzahl'] - 55.0) < 1e-9 && abs((float) $nach['preis'] - 15.0 / 55.0) < 1e-6 && abs((float) $nach['gesamt'] - 15.0) < 1e-9,
    'Stefan 22.12.: «1 St» = 1 set is counted in pieces in the receipt\'s act: 55 St à 15 € ÷ 55, 15 € in all (' . json_encode($nach) . ')');
$pruefe(abs($setWert($purchase3) - 15.0) < 0.01, 'the set\'s value in stock is the purchase\'s price, 15 € (' . round($setWert($purchase3), 4) . ')');
$kopf3 = $kopfVon($purchase3);
$zurueck = null;
try {
    $zurueck = $privat(new StockPage(), 'reopenSet', $kopf3);
} catch (\Throwable $e) {
    echo '  Set ändern: ', $e->getMessage(), "\n";
}
$wieder = $kauf($purchase3);
$pruefe($kopf3 > 0 && is_array($zurueck) && abs($wieder['anzahl'] - 1.0) < 1e-9 && abs((float) $wieder['preis'] - 15.0) < 1e-6 && abs((float) $wieder['gesamt'] - 15.0) < 1e-9,
    '«Set ändern» counts the purchase in sets again: 1 St à 15 € (' . json_encode($wieder) . ')');
$einlagern();
$zweimal = $kauf($purchase3);
$pruefe(abs($zweimal['anzahl'] - 55.0) < 1e-9 && abs((float) $zweimal['preis'] - 15.0 / 55.0) < 1e-6 && abs($setWert($purchase3) - 15.0) < 0.01,
    'put away again, it is converted once: 55 St, the set worth 15 € (' . json_encode($zweimal) . ', ' . round($setWert($purchase3), 4) . ')');
$weg = (new \TaxmodStock\WordPress\InboundService(new StockService()))->unbookFree($order3, [$purchase3]);
$ende = $kauf($purchase3);
$pruefe(in_array($purchase3, $weg['done'], true) && abs($ende['anzahl'] - 1.0) < 1e-9 && abs((float) $ende['preis'] - 15.0) < 1e-6 && abs((float) $ende['gesamt'] - 15.0) < 1e-9,
    '«Wareneingang rückgängig» counts it in sets again: 1 St à 15 € (' . json_encode($ende) . ')');
// A purchase counting pieces already (55 St for 1 set) stays as it is — the first set above.
$erst = $kauf($purchase);
$pruefe(abs($erst['anzahl'] - 55.0) < 1e-9 && abs((float) $erst['preis'] - 15.0 / 55.0) < 1e-6, 'a purchase of 55 pieces for one set is not converted (' . json_encode($erst) . ')');

// Beta 1.0.1 (S08) end to end: a set material without a set content, «55 St» bought, 11 × 5 typed, the number of sets as
// proposed — the head holds 1, and the consistency check names no overbooked purchase for it (was 11 → 12 on Earth).
$ohne = static function (string $ref, string $anzahl, string $preis, string $setRef) use ($bestellung, $teilVon, $privat, $typed, $m, $satz): array {
    $o    = (int) $bestellung($ref, $anzahl, $preis, $setRef)['b'];
    $p    = $teilVon($o);
    $html = (string) $privat(new StockPage(), 'setForm', $o, $p, '');
    $_POST = ['purchase' => (string) $p, 'order' => (string) $o, 'head' => (string) $m[$setRef], 'location' => '', 'write_wanted' => '1', 'sets' => $satz($html), 'rows' => $typed(11)];
    try {
        $privat(new StockPage(), 'bookSet', $o, $p, '2026-12-22');
    } catch (\Throwable $e) {
        echo '  booking: ', $e->getMessage(), "\n";
    }

    return [$o, $p, $satz($html)];
};
[$order4, $purchase4, $vorschlag4] = $ohne('Set-Bestellung 4', '55', '0.2727272727', 'set4');
$s4   = new StockService();
$over = array_column($s4->consistency('2000-01-01')['overbooked'] ?? [], 'purchase');
$pruefe($vorschlag4 === '1' && abs($s4->ledger()->stockOf((int) $m['set4']) - 1.0) < 1e-9 && ! in_array($purchase4, $over, true),
    'beta 1.0.1 S08: «55 St», no set content, booked as proposed — the head holds 1 set, nothing overbooked (head ' . $s4->ledger()->stockOf((int) $m['set4']) . ', overbooked ' . json_encode($over) . ')');
$pruefe(abs($setWert($purchase4) - 15.0) < 0.01, 'and the set is worth its purchase, 15 € (' . round($setWert($purchase4), 4) . ')');
// With #685: «1 St» à 15 €, no set content — 1 set proposed, the purchase counted in pieces as it is put away.
[$order5, $purchase5, $vorschlag5] = $ohne('Set-Bestellung 5', '1', '15.00', 'set5');
$k5 = $kauf($purchase5);
$s5 = new StockService();
$pruefe($vorschlag5 === '1' && abs($s5->ledger()->stockOf((int) $m['set5']) - 1.0) < 1e-9 && abs($k5['anzahl'] - 55.0) < 1e-9 && abs((float) $k5['gesamt'] - 15.0) < 1e-9
    && abs($setWert($purchase5) - 15.0) < 0.01 && ! in_array($purchase5, array_column($s5->consistency('2000-01-01')['overbooked'] ?? [], 'purchase'), true),
    'beta 1.0.1 S08 with «1 St = 1 Set»: 1 set proposed and booked, the purchase 55 St, 15 € in all, the set worth 15 €, nothing overbooked (' . json_encode($k5) . ')');
// The proposal itself: no content → 1; 110 pieces of 55 → 2; «2 St» of a 55er set → 2; 60 pieces of 55 → 1.
$pruefe(StockPage::proposedSets(55, 0) === 1.0 && StockPage::proposedSets(110, 55) === 2.0 && StockPage::proposedSets(2, 55) === 2.0 && StockPage::proposedSets(60, 55) === 1.0,
    'the proposed number of sets: no content 1, 110 of 55 → 2, «2 St» → 2, 60 of 55 → 1');

// Design-Nachtcheck 23.12. (G21): the number of sets read by the shared reader — the number field sends «1000», a plain «1.000»
// is one, «1.000,5» German, empty or nonsense one set; the proposal is written plain, never as «1.000».
$pruefe(StockPage::setsTyped('1000') === 1000.0 && StockPage::setsTyped('1.000') === 1.0 && StockPage::setsTyped('1.000,5') === 1000.5
    && StockPage::setsTyped('') === 1.0 && StockPage::setsTyped('x') === 1.0 && StockPage::setsTyped('2,5') === 2.5,
    'G21: the number of sets read by DecimalText::typed («1000», «1.000», «1.000,5», empty, «x», «2,5»)');
$pruefe(\TaxmodStock\Core\QuantityParts::text(StockPage::proposedSets(55000, 55)) === '1000', 'a proposal of 1000 sets is written as «1000», not «1.000»');

$_POST = [];
echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
