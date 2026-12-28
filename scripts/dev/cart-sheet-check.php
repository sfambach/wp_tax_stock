<?php declare(strict_types=1);

/**
 * Stefan 28.12. (card «Jetzt als Ausnahme bauen», Prüftor D-1848 PR-9): «Warenkorb einlesen» with LCSC's BOM export as a
 * workbook against a real database — readCart() and cartFirmOf() with the fixtures .xls and .xlsx for an LCSC firm: rows are
 * read and find their material by the firm's «Bezugsquelle», a partial match carries the warning, «No Matches» is unread, a
 * foreign price without an ECB quote has no price (with one it is turned into euros), a broken workbook asks for CSV.
 *
 *     php scripts/dev/cart-sheet-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php` with firms and sources; runs inside the modeller's no-write clamp: nothing survives the run
 * but the made-up test currencies' quotes in the rate table.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// The rate table is created before the clamp (CREATE TABLE commits), as exchange-rate-check does.
\Taxmod\WordPress\Currency\RateSchema::upgrade();
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\PurchasePage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$mehr = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'firmen', 'name' => '__Firmen', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'shops', 'name' => '__Shops', 'parent' => '@firmen'],
    ['op' => 'create_node', 'ref' => 'qn', 'name' => '__Bezugsquellen', 'parent' => $r['stock']],
    $field('q_firma', '@qn', 'Firma', '@firmen', 'aggregation', '0..1'),
    $field('q_nr', '@qn', 'Nummer', $text, 'composition', '0..1'),
    $field('m_quellen', $r['mat'], 'Bezugsquellen', '@qn', 'composition', '0..*'),
    ['op' => 'create_record', 'ref' => 'lcsc', 'node' => '@shops'],
    ['op' => 'set_values', 'record' => '@lcsc', 'values' => [(string) $r['label'] => 'LCSC Electronics']],
    ['op' => 'create_record', 'ref' => 'mouser', 'node' => '@shops'],
    ['op' => 'set_values', 'record' => '@mouser', 'values' => [(string) $r['label'] => 'Mouser']],
    ['op' => 'create_record', 'ref' => 'res', 'node' => $r['teile']],
    ['op' => 'set_values', 'record' => '@res', 'values' => [(string) $r['label'] => '__1 kΩ 0207']],
    ['op' => 'create_record', 'ref' => 'reslager', 'node' => $r['mat']],
]]);

if (is_wp_error($mehr) || ! isset($mehr['refs'])) {
    echo 'setup: ', is_wp_error($mehr) ? $mehr->get_error_message() : json_encode($mehr, JSON_UNESCAPED_UNICODE), "\n";
    exit(1);
}

$m     = $mehr['refs'];
$daten = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'set_values', 'record' => (string) $m['reslager'], 'values' => [(string) $r['m_ding'] => (string) $m['res'], (string) $r['m_einz'] => '0',
        (string) $m['m_quellen'] => ['q1' => [(string) $m['q_firma'] => (string) $m['lcsc'], (string) $m['q_nr'] => 'C100001']]]],
]]);

if (is_wp_error($daten)) {
    echo 'data: ', $daten->get_error_message(), "\n";
    exit(1);
}

update_option(StockService::OPTION, array_replace_recursive($struktur, [
    'nodes'  => ['firm' => $m['firmen'], 'source' => $m['qn']],
    'fields' => ['lager_sources' => $m['m_quellen'], 'source_firm' => $m['q_firma'], 'source_number' => $m['q_nr']],
]));

$lcsc   = (int) $m['lcsc'];
$res    = (int) $m['res'];
$fixes  = __DIR__ . '/../../tests/fixtures/';
$keinKurs = static fn (): WP_Error => new WP_Error('offline', 'no ECB in this check');

// The ECB is not asked in this check: a quote only where the check answers for it.
add_filter('pre_http_request', $keinKurs);

foreach (['xls', 'xlsx'] as $art) {
    $bytes = (string) file_get_contents($fixes . 'lcsc-bom-export.' . $art);
    $firma = (new StockService())->cartFirmOf($bytes);
    $pruefe($firma === $lcsc, "Stefan 28.12.: the .{$art} names its shop by «LCSC#» → the firm «LCSC Electronics» ({$firma})");
    $pruefe((new StockService())->cartFirmOf($bytes, [(int) $m['mouser']]) === 0, "Stefan 28.12.: the .{$art} finds no firm among shops it is not of");

    $read  = (new StockService())->readCart($lcsc, $bytes);
    $zeile = array_column($read['rows'], null, 'number');
    $pruefe(array_keys($zeile) === ['C100001', 'C100002'], "Stefan 28.12.: the .{$art} reads the matched side, «No Matches» left out (" . implode(',', array_keys($zeile)) . ')');
    $pruefe(($zeile['C100001']['thing'] ?? null) === $res && empty($zeile['C100001']['partial']) && ($zeile['C100001']['quantity'] ?? '') === '14',
        "Stefan 28.12.: the .{$art} finds the material by the firm's source and adds the same number up (" . json_encode($zeile['C100001'] ?? null, JSON_UNESCAPED_UNICODE) . ')');
    $pruefe(array_key_exists('thing', $zeile['C100002'] ?? []) && $zeile['C100002']['thing'] === null && ! empty($zeile['C100002']['partial']) && ($zeile['C100002']['asked'] ?? '') === 'Widerstand 2k2 · 0207',
        "Stefan 28.12.: a partial match of the .{$art} carries the warning and what was asked, no material chosen for it");
    $pruefe(in_array('Exot 7 Ω', $read['unread'], true), "Stefan 28.12.: «No Matches» of the .{$art} stands as unread (" . implode(' · ', $read['unread']) . ')');
}

// A price in a currency without a quote has none; with a quote it is in euros (made-up ISO test codes, never live).
$mappe = static function (string $currency): string {
    $file = (string) tempnam(sys_get_temp_dir(), 'cs');
    $zip  = new ZipArchive();
    $zip->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('xl/workbook.xml', '<workbook xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>');
    $cell = static fn (string $ref, string $v): string => '<c r="' . $ref . '" t="inlineStr"><is><t>' . htmlspecialchars($v) . '</t></is></c>';
    $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet><sheetData>'
        . '<row r="1">' . $cell('A1', 'LCSC#') . $cell('B1', 'Order Qty.') . $cell('C1', 'Unit Price(' . $currency . ')') . $cell('D1', 'Matched status') . '</row>'
        . '<row r="2">' . $cell('A2', 'C100001') . $cell('B2', '10') . $cell('C2', '0.5000') . $cell('D2', 'Exact Matches') . '</row>'
        . '</sheetData></worksheet>');
    $zip->close();
    $bytes = (string) file_get_contents($file);
    unlink($file);

    return $bytes;
};

$ohne = (new StockService())->readCart($lcsc, $mappe('XXX'));
$pruefe(count($ohne['rows']) === 1 && $ohne['rows'][0]['price'] === null, 'Stefan 28.12.: a price in a currency without an ECB quote is left out (' . json_encode($ohne['rows'][0]['price'] ?? 'none') . ')');

remove_filter('pre_http_request', $keinKurs);
$kurs = static fn (mixed $pre, array $args, string $url): mixed => str_contains($url, 'D.XBA.EUR')
    ? ['headers' => [], 'body' => "CURRENCY,TIME_PERIOD,OBS_VALUE\nXBA," . wp_date('Y-m-d') . ",2.0\n", 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null]
    : new WP_Error('offline', 'no ECB in this check');
add_filter('pre_http_request', $kurs, 10, 3);
$mit = (new StockService())->readCart($lcsc, $mappe('XBA'));
remove_filter('pre_http_request', $kurs, 10);
$pruefe(abs((float) ($mit['rows'][0]['price'] ?? 0) - 0.25) < 1e-9, 'Stefan 28.12.: a foreign price is turned into euros by the ECB quote (0.50 at 2.0 → ' . json_encode($mit['rows'][0]['price'] ?? null) . ')');

// A broken workbook asks for CSV; a readable one and plain text do not.
$kaputt = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\xFF", 700);
$pruefe(is_string(PurchasePage::workbookProblem($kaputt)) && str_contains((string) PurchasePage::workbookProblem($kaputt), 'CSV'), 'Stefan 27.12.: a broken workbook asks to save it as CSV');
$pruefe(PurchasePage::workbookProblem((string) file_get_contents($fixes . 'lcsc-bom-export.xls')) === null && PurchasePage::workbookProblem("C1,2\n") === null,
    'Stefan 28.12.: a readable workbook and plain text raise no CSV hint');

echo $fehler === 0 ? "cart-sheet-check: green\n" : "cart-sheet-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
