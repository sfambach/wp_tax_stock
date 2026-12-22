<?php declare(strict_types=1);

/**
 * D-1646 against a real database: the goods receipt counts packs in pieces by the purchase's source (shop + article number),
 * marks the lot, and its reversal counts packs again only where that mark stands (D-1611, Prüftor 02.12.).
 *
 *     php scripts/dev/source-pack-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php` with a firm, sources with «Packungsinhalt», «Artikelnummer» and «Bemerkung»; runs inside the
 * modeller's no-write clamp: nothing survives the run.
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
use TaxmodStock\Core\SourcePack;
use TaxmodStock\WordPress\InboundService;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$decimal = 1173;
$mehr    = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'firmen', 'name' => '__Firmen', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'shops', 'name' => '__Shops', 'parent' => '@firmen'],
    ['op' => 'create_node', 'ref' => 'qn', 'name' => '__Bezugsquellen', 'parent' => $r['stock']],
    $field('q_firma', '@qn', 'Firma', '@firmen', 'aggregation', '0..1'),
    $field('q_nr', '@qn', 'Nummer', $text, 'composition', '0..1'),
    $field('q_inhalt', '@qn', 'Packungsinhalt', $decimal, 'composition', '0..1'),
    $field('m_quellen', $r['mat'], 'Bezugsquellen', '@qn', 'composition', '0..*'),
    $field('k_artnr', $r['pur'], 'Artikelnummer', $text, 'composition', '0..1'),
    // Schlusslauf 1.0 (3a): «Beschreibung» stands on lots and purchases alike, as live (one field above both).
    $field('l_bem', $r['stock'], 'Bemerkung', $text, 'composition', '0..1'),
    // Stefan 16.12.: the latest price at the source (price each, from which quantity, of which day).
    $field('q_preis', '@qn', 'Preis je Stück', $money, 'composition', '0..1'),
    $field('q_ab', '@qn', 'Ab Menge', $int, 'composition', '0..1'),
    $field('q_vom', '@qn', 'Preis vom', $date, 'composition', '0..1'),
    ['op' => 'create_record', 'ref' => 'shop', 'node' => '@shops'],
    ['op' => 'set_values', 'record' => '@shop', 'values' => [(string) $r['label'] => 'Reichelt']],
    ['op' => 'create_record', 'ref' => 'res', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@res', 'values' => [(string) $r['label'] => '1 kΩ 0603']],
    ['op' => 'create_record', 'ref' => 'reslager', 'node' => $r['mat']],
]]);

if (is_wp_error($mehr) || ! isset($mehr['refs'])) {
    echo 'setup: ', is_wp_error($mehr) ? $mehr->get_error_message() : json_encode($mehr, JSON_UNESCAPED_UNICODE), "\n";
    exit(1);
}

$m = $mehr['refs'];
$q = static fn (string $nr, string $inhalt): array => [(string) $m['q_firma'] => (string) $m['shop'], (string) $m['q_nr'] => $nr, (string) $m['q_inhalt'] => $inhalt];

// The orders' «Positionen» are a composition (as live, D-1097): the purchases are written as parts of their order.
$kauf = static fn (string $nr, string $anzahl): array => [(string) $r['label'] => $nr, (string) $r['k_offen'] => '0', (string) $r['k_mod'] => (string) $m['res'],
    (string) $r['k_anz'] => $anzahlWert($anzahl), (string) $m['k_artnr'] => $nr];
$bestellung = static fn (string $ref, array $kaeufe): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => $r['ord']],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $r['label'] => $ref, (string) $r['o_hand'] => 'Reichelt', (string) $r['o_pos'] => $kaeufe]],
];
$antwort = static function (mixed $result, string $step): array {
    if (is_wp_error($result) || ! is_array($result) || ($step === 'data' && ! isset($result['refs']))) {
        echo $step, ': ', is_wp_error($result) ? $result->get_error_message() : json_encode($result, JSON_UNESCAPED_UNICODE), "\n";
        exit(1);
    }

    return (array) ($result['refs'] ?? []);
};
$schreibe = static fn (array $changes): mixed => wp_get_ability('taxmod/apply')->execute(['changes' => $changes]);

$d = $antwort($schreibe([
    ['op' => 'set_values', 'record' => (string) $m['reslager'], 'values' => [(string) $r['m_ding'] => (string) $m['res'], (string) $r['m_einz'] => '0',
        (string) $m['m_quellen'] => ['q1' => $q('R-10', '10'), 'q2' => $q('R-DUP', '10'), 'q3' => $q('R-DUP', '20'), 'q4' => $q('R-LEER', '')]]],
    ...$bestellung('oPack', ['kPack' => $kauf('r-10', '2')]),
    ...$bestellung('oRest', ['kOhne' => $kauf('X-1', '3'), 'kDoppelt' => $kauf('R-DUP', '4'), 'kLeer' => $kauf('R-LEER', '5')]),
]), 'data');

// The purchases by their article number, then each its price as bought: 5 per unit.
$lese = new StockService();
foreach (['oPack', 'oRest'] as $o) {
    foreach ($lese->table('order')->all($d[$o], $r['o_pos']) as $p) {
        $d[match ((string) $lese->table('purchase')->first((int) $p, $m['k_artnr'])) {
            'r-10' => 'kPack', 'X-1' => 'kOhne', 'R-DUP' => 'kDoppelt', default => 'kLeer',
        }] = (int) $p;
    }
}
if (count(array_intersect_key($d, array_flip(['kPack', 'kOhne', 'kDoppelt', 'kLeer']))) !== 4) {
    echo 'data: the order parts are not four purchases: ', json_encode($d), "\n";
    exit(1);
}
$antwort($schreibe(array_map(static fn (string $k): array => ['op' => 'set_values', 'record' => (string) $d[$k], 'values' => [(string) $r['k_preis'] => ['neu' => ['4234' => '5']]]],
    ['kPack', 'kOhne', 'kDoppelt', 'kLeer'])), 'prices');

update_option(StockService::OPTION, array_replace_recursive($struktur, [
    'nodes'  => ['firm' => $m['firmen'], 'source' => $m['qn']],
    'fields' => ['lager_sources' => $m['m_quellen'], 'source_firm' => $m['q_firma'], 'source_number' => $m['q_nr'], 'source_content' => $m['q_inhalt'],
        'purchase_number' => $m['k_artnr'], 'description' => $m['l_bem'],
        'source_price' => $m['q_preis'], 'source_price_quantity' => $m['q_ab'], 'source_price_date' => $m['q_vom']],
]));

$heute   = '2026-12-02';
$buche   = static fn (int $order, array $kaeufe): array => (new StockService())->bookReceipt($order, array_fill_keys($kaeufe, ReceiptChoice::keep()), $heute, 'Wareneingang ' . $heute);
$anzahl  = static fn (int $kauf): string => (string) (new StockService())->table('purchase')->first($kauf, $r['k_anz']);
$preis   = static function (int $kauf) use ($r): float {
    $s = new StockService();

    return (float) $s->table('money')->first((int) $s->table('purchase')->first($kauf, $r['k_preis']), 4234);
};
$posten  = static function (int $kauf) use ($r, $m): array {
    $s    = new StockService();
    $lots = $s->table('lot');
    // W1-01: a lot whose receipt a Storno took back stays in the book at 0, but is no lot of the purchase any more.
    $back = (new TaxmodStock\Core\Storno($s->structure()))->takenBackLots($s->table('line'));
    $out  = [];
    foreach ($lots->ids() as $lot) {
        if ((int) $lots->first($lot, $r['l_kauf']) === $kauf && ! isset($back[$lot])) {
            $out[$lot] = (string) ($lots->first($lot, $m['l_bem']) ?? '');
        }
    }

    return $out;
};
$menge   = static function (int $lot) use ($r): float {
    $lines = (new StockService())->table('line');
    $sum   = 0.0;
    foreach ($lines->ids() as $line) {
        $sum += (int) $lines->first($line, $r['p_lot']) === $lot ? (float) $lines->first($line, $r['p_menge']) : 0.0;
    }

    return $sum;
};

// 1. A source with content 10: 2 packs go in as 20 pieces at a tenth of the price, the lot carries the mark.
$pack = (new StockService())->sourcePack($d['kPack'], $d['oPack'], $m['res']);
$pruefe($pack->converts() && $pack->factor === 10, 'D-1646: shop + article number (case and spaces aside) find the source with content 10');
$buche($d['oPack'], [$d['kPack']]);
$lots = $posten($d['kPack']);
$lot  = (int) array_key_first($lots);
$pruefe(count($lots) === 1 && $menge($lot) === 20.0, 'D-1646: the receipt books 2 × 10 = 20 pieces');
$pruefe($anzahl($d['kPack']) === '20' && abs($preis($d['kPack']) - 0.5) < 1e-9, 'D-1646: the purchase reads «Anzahl» 20 and «Preis je Stück» 0.5 after the receipt');
$pruefe(($lots[$lot] ?? '') === SourcePack::note(2, 10), 'D-1611: the lot carries the mark «' . SourcePack::note(2, 10) . '»');
// Stefan 16.12. (changes D-1314): the receipt leaves the purchase's price each at its source — per piece after the conversion.
$gespeichert = static fn (string $nr): array => array_values(array_filter((new StockService())->storedPrices([$m['res']])[$m['res']] ?? [], static fn (array $p): bool => $p['number'] === $nr));
$r10 = $gespeichert('R-10')[0] ?? [];
$pruefe(abs((float) ($r10['price'] ?? 0) - 0.5) < 1e-9 && (float) ($r10['quantity'] ?? 0) === 20.0 && ($r10['merchant'] ?? '') === 'Reichelt' && ($r10['date'] ?? '') !== '',
    'Stefan 16.12.: the receipt stores 0.5 each from 20 pieces at the source R-10 (' . json_encode($r10) . ')');

// 2. Without one fitting source with a content: factor 1 and a reason for the row.
foreach (['kOhne' => SourcePack::NO_SOURCE, 'kDoppelt' => SourcePack::SEVERAL_SOURCES, 'kLeer' => SourcePack::NO_CONTENT] as $ref => $why) {
    $was = (new StockService())->sourcePack($d[$ref], $d['oRest'], $m['res']);
    $pruefe(! $was->converts() && $was->missing === $why, "D-1646: {$ref} is not converted and says «{$why}»");
}
$buche($d['oRest'], [$d['kOhne'], $d['kDoppelt'], $d['kLeer']]);
foreach (['kOhne' => '3', 'kDoppelt' => '4', 'kLeer' => '5'] as $ref => $stueck) {
    $lotsRest = $posten($d[$ref]);
    $pruefe($menge((int) array_key_first($lotsRest)) === (float) $stueck && $anzahl($d[$ref]) === $stueck && abs($preis($d[$ref]) - 5.0) < 1e-9
        && array_values($lotsRest) === [''], "D-1646: {$ref} goes in as {$stueck} pieces at the price as bought, without a mark");
}
// Stefan 10.12.: the receipt leaves the order's firm with the purchase's number as «Bezugsquelle» — once, the known ones as they were.
$quellen = array_map(static fn ($row): string => $row->firm . '|' . $row->number, (new StockService())->sourcesOf($m['reslager']));
$pruefe(in_array($m['shop'] . '|X-1', $quellen, true) && count(array_keys($quellen, $m['shop'] . '|R-DUP', true)) === 2 && count($quellen) === 5,
    'Stefan 10.12.: the receipt adds X-1 at Reichelt as a source and no second R-DUP');
$x1 = $gespeichert('X-1')[0] ?? [];
$pruefe(abs((float) ($x1['price'] ?? 0) - 5.0) < 1e-9 && (float) ($x1['quantity'] ?? 0) === 3.0 && count($gespeichert('R-DUP')) === 2,
    'Stefan 16.12.: a source the receipt created gets its price too, both R-DUP sources theirs (' . json_encode($x1) . ')');
// Prüftor 10.12. (D-1611): no mark of its own — the lot keeps only what D-1646 writes; the source is known by its act.
$pruefe(array_values($posten($d['kOhne'])) === [''], 'Prüftor 10.12.: the lot of kOhne carries no mark for the source');
(new InboundService())->unbookFree($d['oRest'], [$d['kOhne']]);
$quellen = array_map(static fn ($row): string => $row->firm . '|' . $row->number, (new StockService())->sourcesOf($m['reslager']));
$pruefe(! in_array($m['shop'] . '|X-1', $quellen, true) && count($quellen) === 4, 'Prüftor 10.12. (D-1611): the Storno of kOhne takes X-1 back and leaves the four sources from before');
$buche($d['oRest'], [$d['kOhne']]);

// 3. Taking the converted receipt back counts the purchase in packs again; a second receipt converts once, not twice.
(new InboundService())->unbook($d['oPack']);
$pruefe($posten($d['kPack']) === [] && $anzahl($d['kPack']) === '2' && abs($preis($d['kPack']) - 5.0) < 1e-9, 'D-1611: «Rückgängig» takes the lot out and the purchase reads 2 packs at 5 again');
$buche($d['oPack'], [$d['kPack']]);
$lot = (int) array_key_first($posten($d['kPack']));
$pruefe($menge($lot) === 20.0 && $anzahl($d['kPack']) === '20', 'D-1646: a second receipt after «Rückgängig» books 20 again, not 200');

// 4. A receipt without the mark (booked before the source had a content — like an older one or one corrected by hand) stays.
$leer = array_values(array_filter((new StockService())->sourcesOf($m['reslager']), static fn ($row): bool => $row->number === 'R-LEER'))[0]->part ?? 0;
$antwort($schreibe([['op' => 'set_values', 'record' => (string) $leer, 'values' => [(string) $m['q_inhalt'] => '5']]]), 'content');
$pruefe((new StockService())->sourcePack($d['kLeer'], $d['oRest'], $m['res'])->factor === 5, 'the source of kLeer has a content of 5 now');
(new InboundService())->unbookFree($d['oRest'], [$d['kLeer']]);
$pruefe($posten($d['kLeer']) === [] && $anzahl($d['kLeer']) === '5' && abs($preis($d['kLeer']) - 5.0) < 1e-9, 'D-1611: «Rückgängig» of a receipt without the mark leaves the purchase as it is (5 at 5, not 1 at 25)');

// 5. Earth-e2e 16.12. (D-1777 red): live, «Preis je Stück» is a data element of its own under the money node, so a purchase's price
// part is a record of that element, not of the money node — the receipt must still find it and store it at the source.
$pje = $antwort($schreibe([
    ['op' => 'create_node', 'ref' => 'pje', 'name' => '__Preis je Stück', 'parent' => (string) $money],
    ['op' => 'retarget_field', 'node' => (string) $r['pur'], 'field' => (string) $r['k_preis'], 'target' => '@pje', 'drop_values' => true],
]), 'data element');
$el = $antwort($schreibe([
    ...$bestellung('oEl', ['kEl' => $kauf('EL-1', '4') + [(string) $r['k_preis'] => ['neu' => ['4234' => '1.25']]]]),
    ...$bestellung('oElPack', ['kElPack' => $kauf('R-10', '3') + [(string) $r['k_preis'] => ['neu' => ['4234' => '6']]]]),
]), 'data');
$kEl = (int) ((new StockService())->table('order')->all((int) $el['oEl'], $r['o_pos'])[0] ?? 0);
$buche((int) $el['oEl'], [$kEl]);
// Earth-e2e 16.12. (D-1646 red): 3 packs of 10 at 6 € go in as 30 pieces at 0,60 € — the price part of the data element too.
$kElPack = (int) ((new StockService())->table('order')->all((int) $el['oElPack'], $r['o_pos'])[0] ?? 0);
$buche((int) $el['oElPack'], [$kElPack]);
$elDienst = new StockService();
$elTeil   = (int) ($elDienst->table('purchase')->first($kElPack, $r['k_preis']) ?? 0);
$elStk    = (float) ($elDienst->purchaseMoney([$kElPack])->first($elTeil, 4234) ?? 0);
$elQuelle = array_values(array_filter($elDienst->storedPrices([$m['res']])[$m['res']] ?? [], static fn (array $p): bool => $p['number'] === 'R-10'))[0] ?? [];
$pruefe($anzahl($kElPack) === '30' && abs($elStk - 0.6) < 1e-9 && abs((float) ($elQuelle['price'] ?? 0) - 0.6) < 1e-9,
    'Earth-e2e 16.12.: a pack price in the data element is divided too — 30 pieces at 0.6, the source R-10 at 0.6 (' . $anzahl($kElPack) . ' · ' . $elStk . ' · ' . json_encode($elQuelle) . ')');
$elPreis = array_values(array_filter((new StockService())->storedPrices([$m['res']])[$m['res']] ?? [], static fn (array $p): bool => $p['number'] === 'EL-1'))[0] ?? [];
$pruefe(isset($pje['pje']) && $kEl > 0 && abs((float) ($elPreis['price'] ?? 0) - 1.25) < 1e-9,
    'Earth-e2e 16.12.: a price part of the data element «Preis je Stück» is found by the receipt and stored at the source (' . json_encode($elPreis) . ')');


// 6. Stefan 22.12. (Bestellung 3078635632417970, «10 mal 10, das wären 100, aber das ist einmal 10»): the row shows pieces, no tick.
// A purchase whose words say «1 × 10 Stück» and that holds 10 is pieces already; a row left as drawn books by the pack; a number
// typed over the drawn pieces is pieces, even when it equals the packs the purchase held.
$text = $antwort($schreibe([
    ...$bestellung('oText', [
        'kBuzzer' => [(string) $r['label'] => '10PCS Active Buzzer 1 × 10 Stück', (string) $m['k_artnr'] => 'T-BUZ'] + $kauf('T-BUZ', '10'),
        'kUsb'    => [(string) $r['label'] => '10Pcs Mini USB Type B', (string) $m['k_artnr'] => 'T-USB'] + $kauf('T-USB', '1'),
        'kTyped'  => [(string) $r['label'] => '50PCS/Lot XH2.54 Right Angle', (string) $m['k_artnr'] => 'T-XH'] + $kauf('T-XH', '2'),
    ]),
]), 'data');
$tk = [];
foreach ((new StockService())->table('order')->all((int) $text['oText'], $r['o_pos']) as $p) {
    $tk[(string) (new StockService())->table('purchase')->first((int) $p, $m['k_artnr'])] = (int) $p;
}
$antwort($schreibe(array_map(static fn (int $k): array => ['op' => 'set_values', 'record' => (string) $k, 'values' => [(string) $r['k_preis'] => ['neu' => ['4234' => '5']]]],
    array_values($tk))), 'prices');
$labelOf = static fn (int $k): string => (string) (new StockService())->table('purchase')->first($k, $r['label']);
$pruefe(count($tk) === 3 && str_contains($labelOf($tk['T-BUZ'] ?? 0), '1 × 10'), 'Stefan 22.12.: three purchases named by their words (' . json_encode($tk) . ')');
$buzzer = (new StockService())->receiptPack($tk['T-BUZ'], (int) $text['oText'], $m['res']);
$pruefe(! $buzzer->converts() && $buzzer->missing === SourcePack::IN_PIECES, 'Stefan 22.12.: «1 × 10 Stück» held as 10 is pieces already (' . $buzzer->missing . ')');
$usb = (new StockService())->receiptPack($tk['T-USB'], (int) $text['oText'], $m['res']);
$pruefe($usb->converts() && $usb->drawn(1.0) === 10.0, 'Stefan 22.12.: «10Pcs» held as 1 is drawn as 10 pieces');
$dienst = new StockService();
$typed  = $dienst->typedPieces([$tk['T-BUZ'] => '10', $tk['T-USB'] => '10', $tk['T-XH'] => '2'], [], true);
$pruefe($typed === [$tk['T-BUZ'] => '10', $tk['T-XH'] => '2'], 'Stefan 22.12.: the drawn 10 of T-USB is no correction, the 2 over 100 drawn is pieces (' . json_encode($typed) . ')');
$dienst->bookReceipt((int) $text['oText'], array_fill_keys(array_values($tk), ReceiptChoice::keep()), $heute, 'Wareneingang ' . $heute, $typed);
// After section 5 «Preis je Stück» is the data element: its parts are read as the receipt reads them.
$preis  = static function (int $k) use ($r): float {
    $s = new StockService();

    return (float) ($s->purchaseMoney([$k])->first((int) ($s->table('purchase')->first($k, $r['k_preis']) ?? 0), 4234) ?? 0);
};
$stueck = static fn (int $k): float => array_sum(array_map($menge, array_keys($posten($k))));
$pruefe($stueck($tk['T-BUZ']) === 10.0 && $anzahl($tk['T-BUZ']) === '10' && abs($preis($tk['T-BUZ']) - 5.0) < 1e-9, 'Stefan 22.12.: the buzzer goes in as 10, not 100, at 5 each (' . $stueck($tk['T-BUZ']) . ' · ' . $anzahl($tk['T-BUZ']) . ' · ' . $preis($tk['T-BUZ']) . ' · ' . json_encode($posten($tk['T-BUZ'])) . ')');
$pruefe($stueck($tk['T-USB']) === 10.0 && $anzahl($tk['T-USB']) === '10' && abs($preis($tk['T-USB']) - 0.5) < 1e-9
    && array_values($posten($tk['T-USB'])) === [SourcePack::note(1, 10)], 'Stefan 22.12.: the USB pack left as drawn goes in as 10 at 0.5, the lot marked 1 × 10 (' . $stueck($tk['T-USB']) . ' · ' . $anzahl($tk['T-USB']) . ' · ' . $preis($tk['T-USB']) . ' · ' . json_encode($posten($tk['T-USB']), JSON_UNESCAPED_UNICODE) . ')');
$pruefe($stueck($tk['T-XH']) === 2.0 && array_values($posten($tk['T-XH'])) === [''], 'Stefan 22.12.: 2 typed over 100 drawn go in as 2 pieces, no pack, no mark');


// 7. Schlusslauf 1.0 (3a): at «1 × 3 Stück» a save of 5 jumped back to 3 and «Einlagern» booked 3. Now: save, read anew, book —
// 5 stays 5 (pieces, the purchase marked), 6 is saved as 2 packs and goes in as 6.
$drei = $antwort($schreibe([
    ...$bestellung('oDrei', [
        'kFuenf' => [(string) $r['label'] => 'Taster 6x6 1 × 3 Stück', (string) $m['k_artnr'] => 'T-FUENF'] + $kauf('T-FUENF', '1'),
        'kSechs' => [(string) $r['label'] => 'Taster 6x6 1 × 3 Stück', (string) $m['k_artnr'] => 'T-SECHS'] + $kauf('T-SECHS', '1'),
    ]),
]), 'data');
$dk = [];
foreach ((new StockService())->table('order')->all((int) $drei['oDrei'], $r['o_pos']) as $p) {
    $dk[(string) (new StockService())->table('purchase')->first((int) $p, $m['k_artnr'])] = (int) $p;
}
$antwort($schreibe(array_map(static fn (int $k): array => ['op' => 'set_values', 'record' => (string) $k, 'values' => [(string) $r['k_preis'] => ['neu' => ['4234' => '3']]]],
    array_values($dk))), 'prices');
$fuenf = $dk['T-FUENF'] ?? 0;
$sechs = $dk['T-SECHS'] ?? 0;
$pruefe((new StockService())->receiptPack($fuenf, (int) $drei['oDrei'], $m['res'])->drawn(1.0) === 3.0, 'Schlusslauf 1.0: «1 × 3 Stück» held as 1 is drawn as 3');

// The save, as «💾» sends it: the row's numbers read back, then written.
$speichern = static function (array $typed) use ($drei): void {
    $dienst = new StockService();
    $dienst->assignPurchases((int) $drei['oDrei'], [], [], [], $dienst->typedPieces($typed, [], false));
};
$speichern([$fuenf => '5', $sechs => '6']);

// Read anew, as the page after the save.
$neu      = new StockService();
$packF    = $neu->receiptPack($fuenf, (int) $drei['oDrei'], $m['res']);
$packS    = $neu->receiptPack($sechs, (int) $drei['oDrei'], $m['res']);
$bemerkung = (string) ($neu->table('purchase')->first($fuenf, $m['l_bem']) ?? '');
$pruefe($anzahl($fuenf) === '5' && $packF->drawn(5.0) === 5.0 && $packF->missing === SourcePack::IN_PIECES && SourcePack::markedInPieces($bemerkung),
    'Schlusslauf 1.0: 5 saved at a pack of 3 stays 5 after reading anew, the purchase marked (' . $anzahl($fuenf) . ' · ' . $packF->missing . ' · ' . json_encode($bemerkung, JSON_UNESCAPED_UNICODE) . ')');
$pruefe($anzahl($sechs) === '2' && $packS->drawn(2.0) === 6.0, 'Schlusslauf 1.0: 6 saved at a pack of 3 is 2 packs, drawn as 6 (' . $anzahl($sechs) . ')');
$speichern([$fuenf => '5', $sechs => '6']);
$pruefe($anzahl($fuenf) === '5' && $anzahl($sechs) === '2' && substr_count((string) ((new StockService())->table('purchase')->first($fuenf, $m['l_bem']) ?? ''), SourcePack::PIECES_MARK) === 1,
    'Schlusslauf 1.0: a second save of the shown numbers changes nothing, the mark stands once');

// «Einlagern» with the numbers the row shows after the save.
$buchen = new StockService();
$buchen->bookReceipt((int) $drei['oDrei'], array_fill_keys([$fuenf, $sechs], ReceiptChoice::keep()), $heute, 'Wareneingang ' . $heute,
    $buchen->typedPieces([$fuenf => '5', $sechs => '6'], [], true));
$stueckD = static fn (int $k): float => array_sum(array_map($menge, array_keys($posten($k))));
$pruefe($stueckD($fuenf) === 5.0 && $anzahl($fuenf) === '5' && abs($preis($fuenf) - 0.6) < 1e-9,
    'Schlusslauf 1.0: the 5 go in as 5 at 0.60 each (' . $stueckD($fuenf) . ' · ' . $anzahl($fuenf) . ' · ' . $preis($fuenf) . ')');
$pruefe($stueckD($sechs) === 6.0 && $anzahl($sechs) === '6' && array_values($posten($sechs)) === [SourcePack::note(2, 3)],
    'Schlusslauf 1.0: the 6 go in as 6, the lot marked 2 × 3 (' . $stueckD($sechs) . ' · ' . json_encode($posten($sechs), JSON_UNESCAPED_UNICODE) . ')');

echo $fehler === 0 ? "source-pack-check: green\n" : "source-pack-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
