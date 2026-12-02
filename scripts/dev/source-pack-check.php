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
$mehr    = $apply([
    ['op' => 'create_node', 'ref' => 'firmen', 'name' => '__Firmen', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'shops', 'name' => '__Shops', 'parent' => '@firmen'],
    ['op' => 'create_node', 'ref' => 'qn', 'name' => '__Bezugsquellen', 'parent' => $r['stock']],
    $field('q_firma', '@qn', 'Firma', '@firmen', 'aggregation', '0..1'),
    $field('q_nr', '@qn', 'Nummer', $text, 'composition', '0..1'),
    $field('q_inhalt', '@qn', 'Packungsinhalt', $decimal, 'composition', '0..1'),
    $field('m_quellen', $r['mat'], 'Bezugsquellen', '@qn', 'composition', '0..*'),
    $field('k_artnr', $r['pur'], 'Artikelnummer', $text, 'composition', '0..1'),
    $field('l_bem', $r['lot'], 'Bemerkung', $text, 'composition', '0..1'),
    ['op' => 'create_record', 'ref' => 'shop', 'node' => '@shops'],
    ['op' => 'set_values', 'record' => '@shop', 'values' => [(string) $r['label'] => 'Reichelt']],
    ['op' => 'create_record', 'ref' => 'res', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@res', 'values' => [(string) $r['label'] => '1 kΩ 0603']],
    ['op' => 'create_record', 'ref' => 'reslager', 'node' => $r['mat']],
]);

if (is_wp_error($mehr) || ! isset($mehr['refs'])) {
    echo 'setup: ', is_wp_error($mehr) ? $mehr->get_error_message() : 'no refs', "\n";
    exit(1);
}

$m = $mehr['refs'];
$q = static fn (string $nr, string $inhalt): array => [(string) $m['q_firma'] => (string) $m['shop'], (string) $m['q_nr'] => $nr, (string) $m['q_inhalt'] => $inhalt];

$kauf = static fn (string $ref, string $nr, string $anzahl): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => $r['pur']],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $r['label'] => $ref, (string) $r['k_offen'] => '0', (string) $r['k_mod'] => (string) $m['res'],
        (string) $r['k_anz'] => $anzahl, (string) $m['k_artnr'] => $nr, (string) $r['k_preis'] => ['neu' => ['4234' => '5']]]],
];
$bestellung = static fn (string $ref, array $kaeufe): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => $r['ord']],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $r['label'] => $ref, (string) $r['o_hand'] => 'Reichelt',
        (string) $r['o_pos'] => ['values' => array_map(static fn (string $k): string => '@' . $k, $kaeufe)]]],
];

$daten = $apply([
    ['op' => 'set_values', 'record' => (string) $m['reslager'], 'values' => [(string) $r['m_ding'] => (string) $m['res'], (string) $r['m_einz'] => '0',
        (string) $m['m_quellen'] => ['q1' => $q('R-10', '10'), 'q2' => $q('R-DUP', '10'), 'q3' => $q('R-DUP', '20'), 'q4' => $q('R-LEER', '')]]],
    ...$kauf('kPack', 'r-10', '2'),
    ...$kauf('kOhne', 'X-1', '3'),
    ...$kauf('kDoppelt', 'R-DUP', '4'),
    ...$kauf('kLeer', 'R-LEER', '5'),
    ...$bestellung('oPack', ['kPack']),
    ...$bestellung('oRest', ['kOhne', 'kDoppelt', 'kLeer']),
]);

if (is_wp_error($daten) || ! isset($daten['refs'])) {
    echo 'data: ', is_wp_error($daten) ? $daten->get_error_message() : 'no refs', "\n";
    exit(1);
}

$d = $daten['refs'];
update_option(StockService::OPTION, array_replace_recursive($struktur, [
    'nodes'  => ['firm' => $m['firmen'], 'source' => $m['qn']],
    'fields' => ['lager_sources' => $m['m_quellen'], 'source_firm' => $m['q_firma'], 'source_number' => $m['q_nr'], 'source_content' => $m['q_inhalt'],
        'purchase_number' => $m['k_artnr'], 'description' => $m['l_bem']],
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
    $out  = [];
    foreach ($lots->ids() as $lot) {
        if ((int) $lots->first($lot, $r['l_kauf']) === $kauf) {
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

// 3. Taking the converted receipt back counts the purchase in packs again; a second receipt converts once, not twice.
(new InboundService())->unbook($d['oPack']);
$pruefe($posten($d['kPack']) === [] && $anzahl($d['kPack']) === '2' && abs($preis($d['kPack']) - 5.0) < 1e-9, 'D-1611: «Rückgängig» takes the lot out and the purchase reads 2 packs at 5 again');
$buche($d['oPack'], [$d['kPack']]);
$lot = (int) array_key_first($posten($d['kPack']));
$pruefe($menge($lot) === 20.0 && $anzahl($d['kPack']) === '20', 'D-1646: a second receipt after «Rückgängig» books 20 again, not 200');

// 4. A receipt without the mark (booked before the source had a content — like an older one or one corrected by hand) stays.
$leer = array_values(array_filter((new StockService())->sourcesOf($m['reslager']), static fn ($row): bool => $row->number === 'R-LEER'))[0]->part ?? 0;
$apply([['op' => 'set_values', 'record' => (string) $leer, 'values' => [(string) $m['q_inhalt'] => '5']]]);
$pruefe((new StockService())->sourcePack($d['kLeer'], $d['oRest'], $m['res'])->factor === 5, 'the source of kLeer has a content of 5 now');
(new InboundService())->unbookFree($d['oRest'], [$d['kLeer']]);
$pruefe($posten($d['kLeer']) === [] && $anzahl($d['kLeer']) === '5' && abs($preis($d['kLeer']) - 5.0) < 1e-9, 'D-1611: «Rückgängig» of a receipt without the mark leaves the purchase as it is (5 at 5, not 1 at 25)');

echo $fehler === 0 ? "source-pack-check: green\n" : "source-pack-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
