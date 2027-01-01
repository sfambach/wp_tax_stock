<?php declare(strict_types=1);

/**
 * Stage 1 end to end against a local WordPress: count, consume, receive, the thing as material (D-995) — and the stock that follows.
 *
 *     php scripts/dev/stock-check.php [path/to/wordpress]
 *
 * Builds a small Stock structure through `taxmod/apply`, points the module's option at it, books through the
 * module's service layer and checks the stock list. Uses the modeller's no-write bracket: nothing survives the run.
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths).
 *
 * D-1097: runs twice, with «Positionen» of Vorgänge and Bestellungen as aggregation (as live until the switch) and as
 * composition (switched with `set_kind` after the records are written, as the live migration will) — the module books
 * alike before and after. TAXMOD_STOCK_KIND=aggregation|composition runs one of them.
 */

$kind = getenv('TAXMOD_STOCK_KIND') ?: '';

if ($kind === '') {
    $rot = 0;

    foreach (['aggregation', 'composition'] as $each) {
        echo "«Positionen» as {$each}:\n";
        passthru('TAXMOD_STOCK_KIND=' . $each . ' ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . implode(' ', array_map('escapeshellarg', array_slice($argv, 1))), $code);
        $rot += $code === 0 ? 0 : 1;
    }

    exit($rot === 0 ? 0 : 1);
}

if (! in_array($kind, ['aggregation', 'composition'], true)) {
    echo "TAXMOD_STOCK_KIND is aggregation or composition\n";
    exit(1);
}

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InventoryRow;
use TaxmodStock\Core\LagerInput;
use TaxmodStock\Core\NewThing;
use TaxmodStock\Core\ConsumptionByKind;
use TaxmodStock\Core\ReceiptChoice;
use TaxmodStock\Core\ReceiptReversal;
use TaxmodStock\Core\PeriodActivity;
use TaxmodStock\Core\Purpose;
use TaxmodStock\Core\SplitRow;
use TaxmodStock\Core\StockError;
use Taxmod\Core\Renderer\DecimalText;
use Taxmod\WordPress\Admin\ListPage;
use TaxmodStock\WordPress\Admin\InboundPage;
use TaxmodStock\WordPress\Admin\LogisticsShell;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

// D-1296: the labels are the labels module's; without it the label promises cannot hold and are skipped, said once at the end.
$etikettenAktiv     = has_filter('taxmod_label_catalog') !== false;
$etikettUebersprung = 0;
$pruefeEtikett      = static function (bool $gut, string $was) use ($pruefe, $etikettenAktiv, &$etikettUebersprung): void {
    if ($etikettenAktiv) {
        $pruefe($gut, $was);

        return;
    }
    $etikettUebersprung++;
};

require __DIR__ . '/lib/struktur.php';

$arten = (new StockService())->structureWithKinds();
$pruefe($arten->composes('transaction_lines') === ($kind === 'composition') && $arten->composes('order_lines') === ($kind === 'composition'), "the module reads «Positionen» as {$kind} from the model");

// Stock count: a new thing in a group from a count line, with a value (D-995).
$antwort = (new StockService())->bookInventory([new InventoryRow(null, new NewThing($r['teile'], 'BC547C'), 'BC547C', '40', '0,05', 'Fach 3')], '2026-10-21', 'Inventur Kasten');
$bc      = (int) ($antwort['refs']['d1'] ?? 0);
$s       = new StockService();
$pruefe($bc > 0 && $s->ledger()->stockOf($bc) === 40.0 && $s->tableOf($r['teile'])->first($bc, $r['label']) === 'BC547C', 'a count of 40 makes a new thing in its group with stock 40');

try {
    (new StockService())->bookInventory([new InventoryRow(null, new NewThing($r['lo'] + 999999, 'X'), 'X', '1', null, '')], '2026-10-21', 'Inventur');
    $pruefe(false, 'a new thing outside the tree is refused');
} catch (StockError $e) {
    $pruefe($e->reason === 'not_a_group', 'a new thing outside the tree is refused');
}

try {
    (new StockService())->bookInventory([new InventoryRow(null, new NewThing($r['lo'], 'X'), 'X', '1', null, '')], '2026-10-21', 'Inventur');
    $pruefe(false, 'the Lager branch itself is no group');
} catch (StockError $e) {
    $pruefe($e->reason === 'not_a_group', 'the Lager branch itself is no group');
}

// Consumption: FIFO lot, negative line.
(new StockService())->bookConsumption($bc, null, '15', Purpose::none(), '2026-10-21', 'Verbrauch Reparatur');
$pruefe((new StockService())->ledger()->stockOf($bc) === 25.0, 'consuming 15 leaves 25');

// Goods receipt: the undetermined purchase is refused, the other one goes in as its Modell and the order is partly received.
try {
    (new StockService())->bookReceipt($r['best'], [$r['kaufA'] => ReceiptChoice::keep(), $r['kaufB'] => ReceiptChoice::keep()], '2026-10-21', 'WE');
    $pruefe(false, 'an undetermined purchase is refused (R1)');
} catch (StockError $e) {
    $pruefe($e->reason === 'purchase_undetermined', 'an undetermined purchase is refused (R1), nothing written');
}

$pruefe((new StockService())->ledger()->stockOf($r['lm']) === 0.0, 'the refused receipt wrote nothing');

(new StockService())->bookReceipt($r['best'], [$r['kaufB'] => ReceiptChoice::keep()], '2026-10-21', 'WE');
$s   = new StockService();
$lot = $s->ledger()->lotsOf($r['lm'])[0] ?? 0;
$pruefe($s->ledger()->stockOf($r['lm']) === 5.0, 'receiving purchase B books its 5 pieces on its Modell');
// His report 2026-11-08 (HD15): the receipt line names its place, so a «Lagerort» changed later on the lot moves nothing booked.
$weZeile = array_values(array_filter($s->table('line')->ids(), static fn (int $l): bool => (int) $s->table('line')->first($l, $r['p_lot']) === $lot));
$pruefe(count($weZeile) === 1 && $s->table('line')->first($weZeile[0], $r['p_lo']) === (string) $r['lager'], 'the receipt line names the place the lot came in');
$wert = $s->table('lot')->first($lot, $r['l_wert']);
$pruefe($wert !== null && $s->table('money')->first((int) $wert, 4234) === '1.8', 'the lot carries the purchase price per piece');
$pruefe($s->table('order')->first($r['best'], $r['o_stat']) === (string) $r['s_teil'], 'the order is partly received');
$pruefe($s->receiptPlan($r['best'])[$r['kaufB']]['lock'] === 'received', 'purchase B now shows as received');

// Prüftor 02.12. (D-1638, his worry «nicht, dass wir es dann doppelt haben»): book, «Zurück in Wareneingang», book again —
// the lot and its receipt go in the same act, and the second booking leaves the same stock as the first.
$eingaenge = static function () use ($r): int {
    $s = new StockService();
    $t = $s->table('transaction');

    return count(array_filter($t->ids(), static fn (int $v): bool => (int) $t->first($v, $s->structure()->field('transaction_order')) === $r['best']));
};
$einmal = [(new StockService())->ledger()->stockOf($r['lm']), $eingaenge()];
$zurueck = (new TaxmodStock\WordPress\InboundService())->fetchBack($r['best'], [$r['kaufB']], '2026-10-21');
// W1-01: the receipt is taken back by a Storno Vorgang of the order — one more Vorgang, the stock at 0, nothing removed.
$pruefe($zurueck['done'] === [$r['kaufB']] && (new StockService())->ledger()->stockOf($r['lm']) === 0.0 && $eingaenge() === $einmal[1] + 1,
    'D-1638, W1-01: «Zurück in Wareneingang» takes the booked stock out with a Storno in the same act');
(new StockService())->bookReceipt($r['best'], [$r['kaufB'] => ReceiptChoice::keep()], '2026-10-21', 'WE');
$pruefe([(new StockService())->ledger()->stockOf($r['lm']), $eingaenge()] === [$einmal[0], $einmal[1] + 2], 'D-1638: booked again, the stock is the same as after the first booking — nothing twice (' . $einmal[0] . ')');
$s   = new StockService();
$lot = array_values(array_filter($s->ledger()->lotsOf($r['lm']), static fn (int $l): bool => $s->ledger()->restOf($l) > 0.0))[0] ?? 0;

// D-995 · goods receipt: C keeps its Modell, D has none and the user chooses.
$s    = new StockService();
$plan = $s->receiptPlan($r['best2']);
$pruefe($plan[$r['kaufC']]['proposal']?->keep === true && $plan[$r['kaufC']]['model'] === $r['t1'], 'the receipt proposes the purchase\'s Modell');
$pruefe($plan[$r['kaufD']]['proposal'] === null, 'without a Modell the user chooses');

// D-1440: the receipt is the one table of «Angekommen»; drawn here for one order.
$einbuchen = static fn (int $order): string => (new StockPage())->receiptTable([$order => (string) ((new StockService())->labels('order')[$order] ?? '')], InboundPage::BACK, '');
$html = $einbuchen($r['best2']);
$hits = array_column($s->searchThings('BC640'), 'id');
$pruefe(in_array($r['t1'], $hits, true) && ! in_array($r['kaufC'], $hits, true), 'the material search finds the thing, never the purchase named like it');
// D-1011, his word «Erst Text, dann Baum»: the tree beside the search shows the groups of things, and a group its things.
$zweige = array_column($s->treeRows(), 'name', 'id');
$pruefe(isset($zweige[$r['teile']]) && ! isset($zweige[$r['pur']]), 'the tree beside the material search holds the groups of things, not the Lager\'s own branch');
$imAst = array_column($s->branchThings($r['teile']), 'id');
$pruefe(in_array($r['t1'], $imAst, true) && ! in_array($r['kaufC'], $imAst, true), 'a group of the tree gives its things, never a purchase');
// His report 2026-10-28: «LD1111V33 wird zweimal angezeigt … einmal als quellen verzeichnis» — a branch named as holding no material drops out.
// Earth 28.12. (#835): a site with «Material steht in» set ignores the older list (D-1522) — emptied for this claim, then back.
$materialIn = get_option(StockService::MATERIAL_IN, null);
delete_option(StockService::MATERIAL_IN);
update_option(StockService::NOT_MATERIAL, [$r['teile']]);
$ohne = new StockService();
$pruefe(! in_array($r['t1'], array_column($ohne->searchThings('BC640'), 'id'), true) && ! isset(array_column($ohne->treeRows(), 'name', 'id')[$r['teile']]), 'a branch without material is neither searched nor in the tree');
delete_option(StockService::NOT_MATERIAL);
$materialIn === null ? delete_option(StockService::MATERIAL_IN) : update_option(StockService::MATERIAL_IN, $materialIn);
// D-1522, his word 2026-11-20 17:52: «Material steht in» turns the setting round — only the named branches hold material.
update_option(StockService::NOT_MATERIAL, [$r['teile']]);
update_option(StockService::MATERIAL_IN, [$r['teile']]);
$mit = new StockService();
$pruefe(in_array($r['t1'], array_column($mit->searchThings('BC640'), 'id'), true) && ! in_array($r['teile'], $mit->notMaterial(), true), 'D-1522: a branch named in «Material steht in» is searched, and the older list no longer counts once it is set');
update_option(StockService::MATERIAL_IN, [999999999]);
$ohne = new StockService();
$pruefe(! in_array($r['t1'], array_column($ohne->searchThings('BC640'), 'id'), true) && in_array($r['teile'], $ohne->notMaterial(), true), 'D-1522: a branch not named drops out of the search');
update_option(StockService::MATERIAL_IN, []);
$pruefe((new StockService())->notMaterial() === [], 'D-1522: an empty «Material steht in» leaves nothing out');
delete_option(StockService::MATERIAL_IN);
$pruefe((new StockService())->notMaterial() === [$r['teile']], 'D-1522: without the setting the older list still holds — deleting the option is the undo');
delete_option(StockService::NOT_MATERIAL);
$einst = new \TaxmodStock\WordPress\Admin\SettingsPage();
$einst->save(['taxmod_stock_material_in_sent' => '1', 'taxmod_stock_material_in' => ['0' => (string) $r['teile'], '1' => '77', '2' => '', '3' => (string) $r['teile']]]);
$pruefe(get_option(StockService::MATERIAL_IN) === [$r['teile'], 77], 'D-1522: the chosen branches are saved, empty and twice dropped (' . wp_json_encode(get_option(StockService::MATERIAL_IN)) . ')');
$einst->save(['taxmod_stock_material_in_sent' => '1', 'taxmod_stock_material_in' => ['0' => (string) $r['teile'], '1' => '77'], 'taxmod_stock_material_in_remove' => '1']);
$pruefe(get_option(StockService::MATERIAL_IN) === [$r['teile']], 'D-1522: the bin of a row takes that branch out');
$_GET = ['page' => \TaxmodStock\WordPress\Admin\SettingsPage::PAGE];
$einstHtml = $einst->render();
$pruefe(str_contains($einstHtml, 'name="taxmod_stock_material_in[0]"') && str_contains($einstHtml, 'name="taxmod_stock_material_in[1]"') && str_contains($einstHtml, 'name="taxmod_stock_material_in_add"') && str_contains($einstHtml, 'name="taxmod_stock_material_in_remove" value="0"'), 'D-1522: one chooser per branch with its bin, and an empty one with «+»');
$einstQuelle = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/SettingsPage.php');
$pruefe(! str_contains($einstQuelle, 'Knoten-Id') && preg_match('/InputKind::Number,\s*\'taxmod_stock_(not_material|material_in)/', $einstQuelle) === 0, 'D-1522: no node id is typed in the Grundeinstellungen');
delete_option(StockService::MATERIAL_IN);
// His word 2026-10-28: «eigentlich haben wir doch den tax chooser» — the row holds the modeller's chooser, no «neu anlegen».
// D-1111: the chosen material's word is a link to the row's «Material» dialog now, no longer a plain span; D-1488: drawn by the modeller.
$pruefe(str_contains($html, 'name="thing[' . $r['kaufC'] . ']" value="' . $r['t1'] . '" checked') && preg_match('/class="[^"]*taxmod-record-opens[^"]*" for="taxmod-stock-material-' . $r['kaufC'] . '">BC640<\/label>/', $html) === 1
    && str_contains($html, 'name="thing[' . $r['kaufD'] . ']" value="" checked') && ! str_contains($html, 'name="group[' . $r['kaufD'] . ']"'), 'the receipt row holds the modeller\'s chooser with the Modell, and no field for a new thing');
$pruefe(str_contains($html, '<span class="description">3 Stück</span>'), 'each purchase says how many were bought, under its label');

// D-972, D-1259 · the group's «Standard-Lagerort» (own or inherited) decides the place; the thing's own place would win.
(new StockService())->setGroupProperty($r['teile'], StockService::PLACE_PROPERTY, $r['platz']);
$orte = (new StockService())->receiptLocations($plan);
$pruefe(($orte[$r['kaufC']] ?? 0) === $r['platz'], 'the receipt proposes the place mapped to the branch the Modell lies in');
$html = $einbuchen($r['best2']);
// D-1186, A4 (his word 2026-11-06 «sollte tree chooser mit suche sein»): the place is chosen in the modeller's tree with search.
$pruefe(str_contains($html, 'name="location[' . $r['kaufC'] . ']" value="' . $r['platz'] . '" checked') && str_contains($html, 'taxmod-tree-filter'), 'the receipt form shows the proposed place in the tree chooser with search, changeable');
$pruefe(str_contains($html, 'class="taxmod-stock-receipt-place" data-drawn="' . $r['platz'] . '"'), 'D-1361: the row\'s place cell says what the server proposed, so closing the material dialog can swap only it');

// His report 2026-11-09 «wenn ich ein material neu anlege wird der lagerort aus dem neuen material nicht übernommen»: a row left at
// the place shown before the new material existed takes the new material's own (its group's); a place he changed stays.
$gezeigt = (int) ((new StockService())->receiptLocations([$r['kaufD'] => $plan[$r['kaufD']]])[$r['kaufD']] ?? 0);
$plaetze = new ReflectionMethod(StockPage::class, 'assignedPlaces');
$_POST   = ['order' => (string) $r['best2'], 'location' => [$r['kaufD'] => (string) $gezeigt], 'newgroup' => [$r['kaufD'] => (string) $r['teile']]];
$frei    = $plaetze->invoke(new StockPage());
$_POST['location'][$r['kaufD']] = (string) $r['platz'];
$eigen   = $plaetze->invoke(new StockPage());
$_POST   = [];
$pruefe($gezeigt > 0 && $gezeigt !== $r['platz'] && ($frei[$r['kaufD']] ?? -1) === 0 && ($eigen[$r['kaufD']] ?? 0) === $r['platz'],
    'D-1277: «Neues Material» in a row left at its shown place takes the group\'s place; a place chosen by hand stays');

// His wish 2026-11-05: «Menge 1, geliefert wurden 40» — the quantity is typed in the row and written to the purchase.
$pruefe(str_contains($html, 'name="quantity[' . $r['kaufD'] . ']" value="2"'), 'each open receipt row holds the purchase quantity, editable');
(new StockService())->assignPurchases($r['best2'], [], [], [], [$r['kaufD'] => '4']);
$pruefe((new StockService())->table('purchase')->first($r['kaufD'], $r['k_anz']) === '4', '«Zuordnung speichern» writes a changed quantity into the purchase');

try {
    (new StockService())->assignPurchases($r['best2'], [], [], [], [$r['kaufD'] => '0']);
    $pruefe(false, 'a quantity below 1 is refused');
} catch (StockError $e) {
    $pruefe($e->reason === 'not_a_quantity' && (new StockService())->table('purchase')->first($r['kaufD'], $r['k_anz']) === '4', 'a quantity below 1 is refused, nothing written');
}

// Stefan 22.12. (card «Kopieren jetzt, KI nach 1.0»): a similar material copied for order items and assigned to them.
$kopierer = new StockService();
$model    = static fn (StockService $s, string $kauf): string => (string) $s->table('purchase')->first((int) $r[$kauf], $s->structure()->field('purchase_model'));
$modellC  = $model($kopierer, 'kaufC');
$einzeln  = $kopierer->copyForPurchases((int) $r['t1'], [(int) $r['kaufD'] => (int) $r['best2']], 'Buzzer 3 V');
$kopie    = (int) ($einzeln['copies'][(int) $r['kaufD']] ?? 0);
$danach   = new StockService();
$pruefe($kopie > 0 && $kopie !== (int) $r['t1'] && (int) $model($danach, 'kaufD') === $kopie, 'Stefan 22.12.: the copy is a new material and the order item points at it');
$pruefe(($danach->recordLabels([$kopie])[$kopie] ?? '') === 'Buzzer 3 V' && $danach->lagerRecordOf($kopie) !== null, 'Stefan 22.12.: the copy carries the typed name and a Lager record of its own');
$quellen = $danach->sourcesOfThings([$kopie])[$kopie] ?? [];
$nummer  = $danach->structure()->hasField('purchase_number') ? trim((string) $danach->table('purchase')->first((int) $r['kaufD'], $danach->structure()->field('purchase_number'))) : '';
$pruefe(! $danach->structure()->hasField('lager_sources') || $nummer === '' || in_array($nummer, array_map(static fn ($q): string => $q->number, $quellen), true),
    'Stefan 22.12.: the copy\'s source is the order item\'s number');
$zurueck = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => (int) ($einzeln['answer']['act'] ?? 0)]]]);
$pruefe(! is_wp_error($zurueck) && $model(new StockService(), 'kaufD') === '',
    'Stefan 22.12.: undo_act of the copy gives the order item back without a material' . (is_wp_error($zurueck) ? ' — ' . $zurueck->get_error_message() : ''));
// Prüftor 22.12.: two ticked order items are one act — two copies, both assigned; one undo_act takes both away again. Both rows
// start without a material here (a re-pointed one needs the modeller's undo fix, wp-taxonomy-modeler #935).
(new StockService())->assignPurchases((int) $r['best2'], [(int) $r['kaufC'] => 0]);
$zwei  = (new StockService())->copyForPurchases((int) $r['t1'], [(int) $r['kaufC'] => (int) $r['best2'], (int) $r['kaufD'] => (int) $r['best2']]);
$beide = $zwei['copies'];
$mitte = new StockService();
$pruefe(count(array_unique(array_filter($beide))) === 2 && (int) ($zwei['answer']['act'] ?? 0) > 0 && (int) $model($mitte, 'kaufC') === ($beide[(int) $r['kaufC']] ?? -1) && (int) $model($mitte, 'kaufD') === ($beide[(int) $r['kaufD']] ?? -1),
    'Prüftor 22.12.: two ticked order items get two copies in one act, each assigned');
$zurueck = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => (int) ($zwei['answer']['act'] ?? 0)]]]);
$weg     = new StockService();
$pruefe(! is_wp_error($zurueck) && array_filter($weg->recordLabels(array_values($beide))) === [] && $model($weg, 'kaufC') === '' && $model($weg, 'kaufD') === '',
    'Prüftor 22.12.: one undo_act takes both copies away and gives both order items their material back' . (is_wp_error($zurueck) ? ' — ' . $zurueck->get_error_message() : ''));
(new StockService())->assignPurchases((int) $r['best2'], [(int) $r['kaufC'] => (int) $modellC]);
$pruefe($model(new StockService(), 'kaufC') === $modellC, 'the row gets its material back for the receipt below');

// D-1264: the purchases carry pictures; the receipt hands them to materials without one.
(new StockService())->write([['op' => 'set_values', 'record' => (string) $r['kaufD'], 'values' => [(string) $r['bilder'] => ['values' => ['media:4711']]]],
    ['op' => 'set_values', 'record' => (string) $r['kaufC'], 'values' => [(string) $r['bilder'] => ['values' => ['media:4712']]]]]);
$vorBild = (new StockService())->picturesOf([$r['t1']])[$r['t1']]['pictures'];
$antwort = (new StockService())->bookReceipt($r['best2'], [$r['kaufC'] => ReceiptChoice::keep()->at($orte[$r['kaufC']]), $r['kaufD'] => ReceiptChoice::create(new NewThing($r['teile'], 'MPSA56 neu'))], '2026-10-21', 'WE 2', [$r['kaufD'] => '2']);
$s       = new StockService();
$neu     = (int) (array_values(array_filter($antwort['refs'], static fn ($v, $k): bool => preg_match('/^d\d+$/', (string) $k) === 1, ARRAY_FILTER_USE_BOTH))[0] ?? 0);
$bilder  = (new StockService())->picturesOf([$neu, $r['t1']]);
$pruefe($bilder[$neu]['pictures'] === ['media:4711'] && $bilder[$r['t1']]['pictures'] === ($vorBild === [] ? ['media:4712'] : $vorBild), 'D-1264: the receipt gives a material without a picture its purchase\'s, as a reference; one with pictures keeps them');
(new StockService())->write([['op' => 'set_values', 'record' => (string) $r['kaufC'], 'values' => [(string) $r['bilder'] => ['values' => ['media:4713']]]]]);
(new StockService())->takePurchasePicture($r['kaufC']);
(new StockService())->takePurchasePicture($r['kaufC']);
$pruefe((array_count_values((new StockService())->picturesOf([$r['t1']])[$r['t1']]['pictures'])['media:4713'] ?? 0) === 1, 'D-1264: «Bild übernehmen» appends the purchase\'s picture to its material, once');
$pruefe($neu > 0 && $s->tableOf($r['teile'])->first($neu, $r['label']) === 'MPSA56 neu', 'the new thing is created in the chosen group with its name');
$pruefe($s->table('purchase')->first($r['kaufD'], $r['k_mod']) === (string) $neu, 'the receipt writes the new thing into the purchase\'s Modell');
$pruefe($s->ledger()->stockOf($r['t1']) === 3.0 && $s->ledger()->stockOf($neu) === 2.0, 'both purchases are in stock');
$pruefe($s->table('purchase')->first($r['kaufD'], $r['k_anz']) === '2', 'the quantity typed at the receipt is written and counted in the same step');
// E42 (e2e 12.12., Teillieferung): 4 bought, 2 came — the other 2 stay open as a purchase of the order, so it is received in part.
$restD = array_values(array_diff(array_map('intval', $s->table('order')->all($r['best2'], $r['o_pos'])), [$r['kaufC'], $r['kaufD']]));
$pruefe(count($restD) === 1 && $s->table('purchase')->first($restD[0], $r['k_anz']) === '2' && $s->table('purchase')->first($restD[0], $r['k_mod']) === (string) $neu,
    'E42: the rest of a partial delivery is an open purchase of the order with its material');
$pruefe($s->table('order')->first($r['best2'], $r['o_stat']) === (string) $r['s_teil'], 'E42: with a rest open the order is received in part');
$gesamt = static fn (int $kauf): float => (float) $s->table('money')->first((int) $s->table('purchase')->first($kauf, $r['k_ges']), 4234);
$pruefe(count($restD) === 1 && abs($gesamt($r['kaufD']) - 2.0) < 1e-6 && abs($gesamt($restD[0]) - 2.0) < 1e-6, 'E42: «Preis gesamt» 4,00 for 4 is shared out — 2,00 for the 2 that came, 2,00 for the rest');
$platz = $s->table('lot');
$pruefe(array_filter($s->ledger()->lotsOf($r['t1']), static fn (int $l): bool => $platz->first($l, $r['l_lo']) === (string) $r['platz']) !== [], 'the lot lies at the chosen place');
$pruefe($s->table('lot')->first($lot, $r['l_lo']) === (string) $r['lager'], 'a receipt without a choice stays at the default place');

try {
    (new StockService())->bookReceipt($r['best'], [$r['kaufA'] => ReceiptChoice::keep()->at($r['lm'])], '2026-10-21', 'WE');
    $pruefe(false, 'a place that is not a location is refused');
} catch (StockError $e) {
    $pruefe($e->reason === 'not_a_location', 'a place that is not a location is refused');
}

// D-995 · the name is the thing's own, its number beside it.
$namen = $s->things();
$pruefe($namen->name($r['t1']) === 'BC640 (Nr. ' . $r['t1'] . ')' && $namen->name($r['lm']) === 'LM2930T-5.0 (Nr. ' . $r['lm'] . ')', 'a material is its thing, named by its own label (D-988)');
$pruefe($namen->lagerOf($r['lm']) === $r['lmlager'], 'the Lager record hangs on its thing');

// D-997 · tab «Lager»: saving creates the Lager record once, then updates it.
(new StockService())->saveLager($r['t1'], new LagerInput(false, $r['u_eigen'], $r['lager'], 2));
$s      = new StockService();
$record = $s->things()->lagerOf($r['t1']);
$lager  = $s->table('lager');
$pruefe($record !== null && $lager->first($record, $r['m_use']) === (string) $r['u_eigen'] && $lager->first($record, $r['m_ort']) === (string) $r['lager'] && $lager->first($record, $r['m_min']) === '2', 'the tab creates the Lager record with Verwendung, Lagerort and Mindestbestand');
(new StockService())->saveLager($r['t1'], new LagerInput(true, null, null, null));
$s = new StockService();
$pruefe($s->things()->lagerOf($r['t1']) === $record && $s->table('lager')->first($record, $r['m_use']) === null && $s->table('lager')->first($record, $r['m_einz']) === '1', 'saving again updates the same record and clears what was left empty');

// D-1361, his report 2026-11-14 «übernimmt er immer noch nicht den Lagerort, den ich eingestellt habe im Material»: a saved place
// that is only the group's proposal gives way to the material's own place set later; a place he chose stays.
$ort = static fn (): int => (int) ((new StockService())->receiptLocations([$r['kaufC'] => $plan[$r['kaufC']]])[$r['kaufC']] ?? 0);
(new StockService())->planPlaces([$r['kaufC'] => $r['platz']]);
(new StockService())->saveLager($r['t1'], new LagerInput(true, null, $r['lager'], null));
$folgt = $ort();
(new StockService())->planPlaces([$r['kaufC'] => $r['lager']]);
(new StockService())->saveLager($r['t1'], new LagerInput(true, null, $r['platz'], null));
$bleibt = $ort();
(new StockService())->planPlaces([$r['kaufC'] => 0]);
// D-1360: several Standard-Lagerorte, the first is the proposal; the Lager tab shows each and one free chooser.
(new StockService())->saveLager($r['t1'], new LagerInput(true, null, $r['platz'], null, null, null, null, [$r['lager']]));
$zwei   = (new StockService())->table('lager')->all((int) (new StockService())->things()->lagerOf($r['t1']), $r['m_ort']);
$erster = $ort();
$_GET   = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['t1'], 'view' => 'lager'];
$reiter = (new StockPage())->render();
$pruefe($zwei === [(string) $r['platz'], (string) $r['lager']] && $erster === $r['platz'], 'D-1360: a material keeps several Standard-Lagerorte in order, and the first is the receipt\'s proposal');
$bevorzugt = (new StockService())->placeChooser('probe', 0, '', [], (new StockService())->standardPlaces([$r['t1']])[$r['t1']] ?? []);
$pruefe(! defined('Taxmod\\WordPress\\Plugin::VERSION') || version_compare(\Taxmod\WordPress\Plugin::VERSION, '0.2.95', '<') || str_contains($bevorzugt, '★ '), 'D-1360: the receipt row\'s place chooser shows the material\'s Standard-Lagerorte on top');
$pruefe(str_contains($reiter, 'name="locations[0]"') && str_contains($reiter, 'name="locations[1]"') && str_contains($reiter, 'name="locations[2]"'), 'D-1360: the Lager tab shows each Standard-Lagerort and one free chooser');
(new StockService())->saveLager($r['t1'], new LagerInput(true, null, null, null));
$pruefe($r['lager'] !== $r['platz'] && $folgt === $r['lager'] && $bleibt === $r['lager'], 'D-1361: the group\'s saved proposal gives way to the material\'s own place; a place chosen in the row stays');

// D-1039 · «Umbuchen» books − old place / + new place; the lot keeps the place it came in at (0.11.0).
$von = (new StockService())->ledger()->homeOf($lot);
(new StockService())->moveLot($lot, $von, $r['platz'], '1', '2026-11-02', 'Umbuchung');
$ledger = (new StockService())->ledger();
$pruefe($ledger->restAt($lot, $r['platz']) === 1.0 && (new StockService())->table('lot')->first($lot, $r['l_lo']) !== (string) $r['platz'], '«Umbuchen» moves one piece to the chosen place as a Vorgang, the lot keeps its own place');

// D-1414 · «Umbuchen, Quelle danach leer»: the rest left at the source goes out as a Vorgang «Inventur» in the same act.
// D-1701 (changed with the undo guard): the way back is Storno, latest first — an undo of the booking is refused.
$vorgaengeSeit = static fn (int $seit): array => array_values(array_filter((new StockService())->table('transaction')->ids(), static fn (int $v): bool => $v > $seit));
// D-1701: Storno of every Vorgang since, latest first, each by its kind.
$stornoSeit = static function (int $seit) use ($vorgaengeSeit, $r): void {
    foreach (array_reverse($vorgaengeSeit($seit)) as $vorgang) {
        $art = (int) (new StockService())->table('transaction')->first($vorgang, (new StockService())->structure()->field('transaction_kind'));
        match (true) {
            $art === (int) $r['k_in']                              => (new StockService())->cancelCount($vorgang, null, '2026-12-04 10:00:00', 'check'),
            in_array($art, [(int) $r['k_um'], (int) $r['k_ul']], true) => (new StockService())->cancelTransferDeal($vorgang, '2026-12-04 10:00:00', 'check'),
            $art === (int) $r['k_res']                             => (new StockService())->cancelReservation($vorgang, null, '2026-12-04 10:00:00', 'check'),
            default                                                => (new StockService())->cancelConsumption($vorgang, '2026-12-04 10:00:00', 'check'),
        };
    }
};
$undoAbgelehnt = static fn (mixed $antwort): bool => is_wp_error($antwort) && str_contains($antwort->get_error_message(), 'Storno');
$undo = static fn (int $act): mixed => wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => $act]]]);
$letzterVorgang = max([0, ...(new StockService())->table('transaction')->ids()]);
$vorher = (new StockService())->ledger()->restAt($lot, $von);
$leer   = $vorher > 1.0 ? (new StockService())->moveLot($lot, $von, $r['platz'], '1', '2026-11-16', 'Umbuchung, Quelle leer', true) : [];
$nach   = (new StockService())->ledger();
$zurueck = isset($leer['act']) ? $undo((int) $leer['act']) : [];
$stornoSeit($letzterVorgang);
$wieder = (new StockService())->ledger();
$pruefe($vorher > 1.0 && $nach->restAt($lot, $von) === 0.0 && $nach->restAt($lot, $r['platz']) === 2.0
    && $undoAbgelehnt($zurueck)
    && $wieder->restAt($lot, $von) === $vorher && $wieder->restAt($lot, $r['platz']) === 1.0,
    'D-1414: «Quelle danach leer» books the rest at the source out by inventory in the same act; undo refused, Storno takes both back (D-1701)');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['t1'], 'view' => 'bestand'];
$html = (new StockPage())->render();
// Changed with D-1414's successor (his word 2026-11-18 08:08 «eher … so eine Checkbox»): a checkbox, off by default, naming the quantity.
$pruefe(str_contains($html, '<input type="checkbox" name="source_empty" value="1">') && ! str_contains($html, 'name="source_empty" value="1" checked') && str_contains($html, 'Quelle danach leer: was am alten Ort übrig bleibt (jetzt'), 'D-1414 as changed 2026-11-18: «Quelle danach leer» is a checkbox, off by default, naming the quantity');
// D-1436: «Ausbuchen» of a row is a dialog with verb and subject in its title, no longer a link to the page.
$pruefe(str_contains($html, 'taxmod-stock-bookout-') && str_contains($html, 'value="verbrauch"') && str_contains($html, 'Ausbuchen: ') && str_contains($html, 'Umbuchen: '), 'D-1436: «Ausbuchen» and «Umbuchen» are dialogs whose titles name verb and subject');

// D-1438 · «Platz leer?» (his word 2026-11-18 08:18): «leer» is the moved material at that place, all its lots there; «Noch dort»
// books that much back in at the old place as «Inventur», with the Umbuchung in one act. D-1701: undo refused, Storno takes both back.
$amPlatz = (new StockService())->restOfThingAt($lot, $r['platz']);
$letzterVorgang = max([0, ...(new StockService())->table('transaction')->ids()]);
$noch    = $amPlatz > 0.0 ? (new StockService())->moveLot($lot, $r['platz'], $von, DecimalText::stored($amPlatz), '2026-11-18', 'Umbuchung, noch dort', false, '2') : [];
$nach    = (new StockService())->ledger();
$zurueck = isset($noch['act']) ? $undo((int) $noch['act']) : [];
$stornoSeit($letzterVorgang);
$pruefe($amPlatz > 0.0 && $nach->restAt($lot, $r['platz']) === 2.0 && $undoAbgelehnt($zurueck) && (new StockService())->restOfThingAt($lot, $r['platz']) === $amPlatz,
    'D-1438: «Noch dort» books the quantity back in at the old place in the same act as the Umbuchung; undo refused, Storno takes both back (D-1701)');
set_transient('taxmod_stock_empty_question_' . get_current_user_id(), ['thing' => $r['t1'], 'lot' => $lot, 'lots' => '', 'from' => $r['platz'], 'location' => $von,
    'quantity' => '1', 'return_tab' => '', 'return_ort' => 0], HOUR_IN_SECONDS);
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['t1'], 'view' => 'bestand'];
$frage = (new StockPage())->render();
$pruefe(str_contains($frage, 'Platz leer? ') && str_contains($frage, 'name="source_checked" value="1"') && str_contains($frage, 'name="source_answer" value="leer"')
    && str_contains($frage, 'name="source_answer" value="noch"') && str_contains($frage, 'taxmod-stock-source-empty-' . $lot . '-' . $r['platz'] . '" checked')
    && ! str_contains((new StockPage())->render(), 'Platz leer? '),
    'D-1438: an Umbuchung held back by «Platz leer?» comes back as an open dialog with both answers, once');

// Stefan 2026-12-02 «Lagermaterialbestand fehlt die Massenfunktion, also umbuchen, ausbuchen, drucken … reservieren» and «Warum ist
// denn da oben ein Reservieren-Button?»: the lots of «Bestand» are ticked into one bulk bar; no lone «Reservieren» above the table.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['t1'], 'view' => 'bestand'];
$html = (new StockPage())->render();
// Stefan 2026-12-02 «wert ohne einheit in bestandsansicht»: «Wert je Stück» in the modeller's words (no raw «0.05»), the tile as money.
$_GET    = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $bc, 'view' => 'bestand'];
$mitWert = (new StockPage())->render();
$_GET    = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['t1'], 'view' => 'bestand'];
$pruefe(str_contains($mitWert, 'data-taxmod-sort="0.05">0,05') && preg_match('/Wert<\/span><span class="taxmod-tile-figure">[0-9.,]+\x{00A0}?\s?€/u', $mitWert) === 1,
    'Stefan 02.12.: «Wert je Stück» comes from the modeller\'s field words, the «Wert» tile is money with its currency');
// D-1649/D-1650, his word 2026-12-02 «inventur buchen button im kopf, eingabe stück, preis (mit vorschlag aus bestehenden),
// beschreibung im dialog»: the head's dialog draws the catalogue's controls under «kopf», posts the one count booking, offers the mean.
$kopf = (string) strstr((string) strstr($mitWert, 'id="taxmod-stock-count-' . $bc), '</form>', true);
// G7 (2026-12-03, D-1068): the inline form reads class="taxmod-inline", no longer style="display:inline" (PR-9, named).
$pruefe($kopf !== '' && str_contains($kopf, 'name="kopf[menge]') && str_contains($kopf, 'name="kopf[posten]') && str_contains($kopf, 'value="inventur"')
    // D-1656: with «Menge» a unit value the unit is chosen in the control itself, the separate unit word is gone (as D-1299 above).
    && (getenv('TAXMOD_STOCK_QUANTITY') === 'unit' ? ! str_contains($kopf, 'taxmod-quantity-unit') : str_contains($kopf, 'taxmod-quantity-unit')) && str_contains($mitWert, 'class="taxmod-inline" novalidate>')
    && preg_match('/name="kopf\[posten\][^"]*"[^>]*value="0[.,]05"/', $kopf) === 1 && ! str_contains($kopf, 'name="rows['),
    'D-1649: «Inventur buchen» in the material head — catalogue controls, the count booking, the value per piece offered as the mean (0,05)');
$pruefe((new StockService())->priceSuggestion($bc)?->stored() === '0.05', 'D-1649: the mean over the lots with a value is the offer');
// D-1649 «Icon mit Dollar- oder Eurozeichen»: a lot without a value takes the mean in one write; a lot with one is refused.
$ohne  = (int) ((new StockService())->bookInventory([new InventoryRow($bc, null, 'BC547C', '25', null, '')], '2026-12-02', 'Inventur ohne Wert')['refs']['l1'] ?? 0);
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $bc, 'view' => 'bestand'];
$seite = (new StockPage())->render();
$s     = new StockService();
$s->giveLotValue($ohne, ['amount' => '0.05', 'unit' => null]);
$s     = new StockService();
try {
    $s->giveLotValue($ohne, ['amount' => '0.07', 'unit' => null]);
    $zweimal = true;
} catch (\TaxmodStock\Core\StockError $e) {
    $zweimal = $e->reason !== 'lot_has_value';
}
$pruefe($ohne > 0 && str_contains($seite, 'id="taxmod-stock-value-' . $ohne) && str_contains($seite, 'value="wertuebernehmen"') && $s->priceSuggestion($bc)?->lots === 2 && ! $zweimal,
    'D-1649: «Wert übernehmen» on a lot without a value offers the mean, writes it once, refuses a lot that has one');
// Stefan 23.12. «gibt schon inventur position wie kann ich preis eintragen kein kauf»: no other lot of the material has a value —
// the dialog is there all the same, empty, and the typed value is written; an empty field is refused.
$einzeln = (new StockService())->createThing('__ohne Wert', (int) $r['teile']);
$solo    = (int) ((new StockService())->bookInventory([new InventoryRow($einzeln, null, '__ohne Wert', '3', null, '')], '2026-12-23', 'Inventur ohne Wert')['refs']['l1'] ?? 0);
$_GET    = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $einzeln, 'view' => 'bestand'];
$soloSeite = (new StockPage())->render();
try {
    (new StockService())->giveLotValue($solo, ['amount' => '', 'unit' => null]);
    $leer = false;
} catch (\TaxmodStock\Core\StockError $e) {
    $leer = true;
}
(new StockService())->giveLotValue($solo, ['amount' => '1.20', 'unit' => null]);
$pruefe($solo > 0 && (new StockService())->priceSuggestion($einzeln) !== null && str_contains($soloSeite, 'id="taxmod-stock-value-' . $solo) && $leer,
    'Stefan 23.12.: a lot without a value and no mean still gets «Enter value»; empty is refused, 1.20 is written');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['t1'], 'view' => 'bestand'];
$angehakt = preg_match('/name="selected\[\]" form="taxmod-stock-lot-bulk" value="(\d+):(\d+):' . $r['t1'] . '"/', $html, $wert) === 1;
$pruefe($angehakt && str_contains($html, 'value="postenumbuchen"') && str_contains($html, 'value="postenheim"') && str_contains($html, 'value="postenausbuchen"') && str_contains($html, 'value="postenreservieren"')
    && ! str_contains($html, 'taxmod-stock-reserve-' . $r['t1'] . '-0-bestand') && ! str_contains($html, 'notice-error')
    // Live-Check 88: a required field in a closed dialog blocked the whole bar.
    && str_contains($html, '<form novalidate method="post" id="taxmod-stock-lot-bulk"') && preg_match('/name="subject"[^>]*form="taxmod-stock-lot-bulk"|form="taxmod-stock-lot-bulk"[^>]*name="subject"/', $html) === 1 && preg_match('/<select[^>]*name="subject"[^>]*form="taxmod-stock-lot-bulk"[^>]*required|<select[^>]*required[^>]*form="taxmod-stock-lot-bulk"/', $html) !== 1,
    'Stefan 02.12.: «Bestand» ticks lot:place:thing into one bulk bar (Umbuchen, Standard-Lagerort, Ausbuchen, Reservieren); no lone «Reservieren» above');
[$hakLot, $hakOrt] = $angehakt ? [(int) $wert[1], (int) $wert[2]] : [0, 0];
$amPlatz = (new StockService())->ledger()->restAt($hakLot, $hakOrt);
$letzterVorgang = max([0, ...(new StockService())->table('transaction')->ids()]);
$aus     = $amPlatz > 0.0 ? (new StockService())->bookOutLots([[$hakLot, $hakOrt]], Purpose::production(), '2026-12-02', 'Verbrauch, angehakt') : [];
$nachAus = (new StockService())->ledger()->restAt($hakLot, $hakOrt);
$zurueck = isset($aus['act']) ? $undo((int) $aus['act']) : [];
$stornoSeit($letzterVorgang);
$pruefe($amPlatz > 0.0 && $nachAus === 0.0 && $undoAbgelehnt($zurueck)
    && (new StockService())->ledger()->restAt($hakLot, $hakOrt) === $amPlatz,
    'Stefan 02.12.: «Ausbuchen …» takes each ticked lot whole from its place in one act; undo refused, Storno brings it back (D-1701)');
$letzterVorgang = max([0, ...(new StockService())->table('transaction')->ids()]);
$res      = $amPlatz > 0.0 ? (new StockService())->reserveLots($r['t2'], '', [[$hakLot, $hakOrt]], '2026-12-02', 'Reservierung, angehakt') : [];
$gehalten = (new StockService())->reservations()->boundLots()[$hakLot] ?? 0.0;
// Stefan 22.12. (bulk «Umbuchen nach …» on «Eingebucht»): a reserved lot is refused and named, nothing is written — never moved silently.
$vorUmbuchen = count((new StockService())->table('transaction')->ids());
try {
    (new StockService())->moveReceivedLots([[$hakLot, $hakOrt]], $r['lager'] !== $hakOrt ? $r['lager'] : (int) ((new StockService())->createPlace('__E-Umbuchen', 0, false, 0)['refs']['ort'] ?? 0), '2026-12-22', 'Umbuchung, angehakt');
    $pruefe(false, 'Stefan 22.12.: bulk «Umbuchen nach …» refuses a reserved lot');
} catch (StockError $e) {
    $pruefe($amPlatz > 0.0 && $e->reason === 'lot_in_reserved_area' && (int) $e->detail === $hakLot && count((new StockService())->table('transaction')->ids()) === $vorUmbuchen
        && (new StockService())->ledger()->restAt($hakLot, $hakOrt) === $amPlatz, 'Stefan 22.12.: bulk «Umbuchen nach …» refuses a reserved lot, names it and writes nothing');
}
$zurueck  = isset($res['act']) ? $undo((int) $res['act']) : [];
$stornoSeit($letzterVorgang);
$pruefe($gehalten === $amPlatz && $undoAbgelehnt($zurueck) && ((new StockService())->reservations()->boundLots()[$hakLot] ?? 0.0) === 0.0 && (new StockService())->ledger()->restAt($hakLot, $hakOrt) === $amPlatz,
    'Stefan 02.12.: «Reservieren …» holds what lies at the ticked place for the Bezug, stock unchanged; undo refused, Storno frees it (D-1701)');
// Stefan 22.12.: free again, the same lot moves whole with the bulk «Umbuchen nach …» as one Vorgang «Umbuchung», and back.
$ziel     = (int) ((new StockService())->createPlace('__E-Umbuchen-Ziel', 0, false, 0)['refs']['ort'] ?? 0);
$vorUmbuchen = count((new StockService())->table('transaction')->ids());
$amPlatz > 0.0 && (new StockService())->moveReceivedLots([[$hakLot, $hakOrt]], $ziel, '2026-12-22', 'Umbuchung, angehakt');
$pruefe($amPlatz > 0.0 && count((new StockService())->table('transaction')->ids()) === $vorUmbuchen + 1 && (new StockService())->ledger()->restAt($hakLot, $ziel) === $amPlatz
    && (new StockService())->ledger()->restAt($hakLot, $hakOrt) === 0.0, 'Stefan 22.12.: bulk «Umbuchen nach …» moves a free lot whole, one Vorgang');
$amPlatz > 0.0 && (new StockService())->moveLotsWhole([[$hakLot, $ziel]], $hakOrt, '2026-12-22', 'zurück');

// Prüftor 02.12. (D-1611, CD-7): the bulk Vorgang is cancelled whole by its one «Stornieren»; 20 ticked lots cost the reads of one.
$zwanzig = (new StockService())->bookInventory(array_map(static fn (int $i): InventoryRow => new InventoryRow($r['t1'], null, 'Massen-Probe ' . $i, '1', null, ''), range(1, 20)), '2026-12-02', 'Massen-Probe');
$neuLots = array_values(array_filter(array_map('intval', array_values(array_filter($zwanzig['refs'] ?? [], static fn ($v, $k): bool => str_starts_with((string) $k, 'l'), ARRAY_FILTER_USE_BOTH)))));
$ledger  = (new StockService())->ledger();
$hakAlle = array_map(static fn (int $l): array => [$l, (int) array_key_first(array_filter($ledger->placesOf($l), static fn (float $q): bool => $q > 0.0))], $neuLots);
$_GET    = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['t1'], 'view' => 'bestand'];
$seite   = (new StockPage())->render();
// CD-7: what an act reads before it writes — the queries up to the modeller's write (its savepoint or lock); the write itself is the modeller's.
$lesen   = static function (callable $was): int {
    $log = [];
    $mit = static function (string $q) use (&$log): string {
        $log[] = $q;

        return $q;
    };
    add_filter('query', $mit);
    $was();
    remove_filter('query', $mit);

    foreach ($log as $i => $q) {
        if (preg_match('/^\s*(SAVEPOINT|START TRANSACTION|SELECT GET_LOCK|INSERT|UPDATE|DELETE)/i', $q) === 1) {
            return $i;
        }
    }

    return count($log);
};
// *D-1644 S1 (Prüftor 02.12.): the request's one door keeps what it read until a write; each measure starts as a fresh door did
// before, so one lot and nineteen are compared from the same state. A write to the model's shape that changes nothing forgets it all.*
$kalt = static fn (): mixed => $GLOBALS['wpdb']->query('UPDATE ' . \Taxmod\WordPress\Persistence\Schema::table('nodes') . ' SET id = id WHERE 1 = 0');
$kalt();
$fuerEinen   = $lesen(static fn () => (new StockService())->reserveLots($r['t2'], '', array_slice($hakAlle, 0, 1), '2026-12-02', 'Reservierung, einer'));
$resEiner    = (new StockService())->reservations()->forSubject($r['t2']);
$kalt();
$fuerZwanzig = $lesen(static fn () => (new StockService())->reserveLots($r['t2'], '', array_slice($hakAlle, 1), '2026-12-02', 'Reservierung, neunzehn'));
// The reservation's «Stornieren» frees all its positions at once, before the same lots leave.
(new StockService())->cancelReservation((int) (new StockService())->reservations()->forSubject($r['t2']), null, '2026-12-02 12:00', 'check');
$kalt();
$ausEiner      = $lesen(static fn () => (new StockService())->bookOutLots(array_slice($hakAlle, 0, 1), Purpose::production(), '2026-12-02', 'Verbrauch, einer'));
(new StockService())->bookInventory([new InventoryRow($r['t1'], null, 'Massen-Probe 1b', '1', null, '')], '2026-12-02', 'Massen-Probe');
$ausAlle       = [];
$kalt();
$fuerAusbuchen = $lesen(static function () use (&$ausAlle, $hakAlle): void {
    $ausAlle = (new StockService())->bookOutLots(array_slice($hakAlle, 1), Purpose::production(), '2026-12-02', 'Verbrauch, neunzehn');
});
$ausDeal    = (int) (array_values(array_filter((array) ($ausAlle['refs'] ?? []), static fn ($v, $k): bool => preg_match('/^v\d+$/', (string) $k) === 1, ARRAY_FILTER_USE_BOTH))[0] ?? 0);
$nachAus    = array_sum(array_map(static fn (array $at): float => (new StockService())->ledger()->restAt($at[0], $at[1]), array_slice($hakAlle, 1)));
(new StockService())->cancelConsumption($ausDeal, '2026-12-02 12:00', 'check');
$zurueckAlle = array_sum(array_map(static fn (array $at): float => (new StockService())->ledger()->restAt($at[0], $at[1]), array_slice($hakAlle, 1)));
$pruefe(count($hakAlle) === 20 && substr_count($seite, 'form="taxmod-stock-lot-bulk" value="') >= 20 && $resEiner !== null && $nachAus === 0.0 && $zurueckAlle === 19.0 && $ausDeal > 0,
    'Prüftor 02.12. (D-1611): ticked lots leave in one Vorgang «Verbrauch»; its one «Stornieren» brings all of them back');
printf("       bulk on Bestand, reads before the write: reserve 1 lot %d / 19 lots %d, book out 1 lot %d / 19 lots %d\n", $fuerEinen, $fuerZwanzig, $ausEiner, $fuerAusbuchen);
$pruefe($fuerZwanzig <= $fuerEinen && $fuerAusbuchen <= $ausEiner, "CD-7: 19 ticked lots read no more than one before the write (reserve {$fuerEinen}/{$fuerZwanzig}, book out {$ausEiner}/{$fuerAusbuchen})");

// The page renders its tabs from the same data.
foreach (['material' => '>' . $r['lm'] . '</a></td>', 'inventur' => 'Material suchen', 'verbrauch' => 'Bestandsposten'] as $tab => $erwartet) {
    // D-1147: the material list waits for a search; «Alle anzeigen» draws it all.
    $_GET = ['page' => StockPage::PAGE, 'tab' => $tab, 'order' => $r['best']] + ($tab === 'material' ? [ListPage::SHOW_ALL => '1'] : []);
    $html = (new StockPage())->render();
    $pruefe(str_contains($html, $erwartet) && ! str_contains($html, 'notice-error'), "tab «{$tab}» shows «{$erwartet}»");
}

$_GET = ['page' => StockPage::PAGE, 'tab' => 'material'];
$html = (new StockPage())->render();
$pruefe(! str_contains($html, '>' . $r['lm'] . '</a></td>') && str_contains($html, ListPage::SHOW_ALL . '=1') && ! str_contains($html, 'notice-error'), 'D-1147: without a search the material list draws no row and offers «Alle anzeigen»');

// His wish 2026-11-03: «Umbuchen» already in the material list — here the lot lies at two places, so each gets its own
// in the row's details, and the dialog leads back to the list.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', ListPage::SHOW_ALL => '1'];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'taxmod-list-lazy') && str_contains($html, 'data-source="' . StockPage::DETAILS_MATERIAL . '"'), 'D-1147: a material row loads its lots when opened');
$liste = $html;
$html  = (string) (new StockPage())->listDetails(null, StockPage::DETAILS_MATERIAL, ['thing' => (string) $r['lm']]);
$pruefe(str_contains($html, 'taxmod-stock-transfer-' . $lot . '-' . $r['platz'] . '-list') && str_contains($html, 'name="return_tab" value="materialliste"'), '«Umbuchen» sits in the material list for each place of a lot and returns to the list');
// His word 2026-11-05: «das müssten zwei positonen … sein», «bei mehreren positionen den platz in der zusammenfassung weg lassen».
// Stefan 28.12. («Kopf fehlt»): the positions are rows of a table with its own titles.
$pruefe(substr_count($html, '<tr><td>') === 2 && substr_count($html, '<th scope="col">' . __('Storage place', 'taxmod-stock') . '</th>') === 1 && preg_match_all('/<tr><td>[^<]*<\/td><td class="is-number">1<\/td>/', $html) === 1 && substr_count($html, 'taxmod-dialog-open" for="taxmod-stock-transfer-') === 2, 'a lot at two places is two positions, each with its own quantity and «Umbuchen»');

// His wish 2026-11-03: «3 material wählen alle umbuchen nach» — all of each ticked material to one place, one Vorgang.
$pruefe(str_contains($liste, 'value="sammelumbuchen" form="taxmod-stock-bulk"') && str_contains($liste, 'name="bulk" id="taxmod-stock-bulk-action"'), 'the material list has «Umbuchen nach …» joining the bulk form');
(new StockService())->moveThings([$r['lm']], $von, '2026-11-02', 'Sammelumbuchung');
$ledger = (new StockService())->ledger();
$pruefe($ledger->restAt($lot, $von) === $ledger->restOf($lot) && $ledger->restAt($lot, $r['platz']) === 0.0, '«Umbuchen nach …» moves all of a material from every place to the one chosen');

// His word 2026-11-20 20:23: «ich kann nicht zu dem Platz springen. Oder … zu der Gruppe» — both cells of the list are links.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', ListPage::SHOW_ALL => '1', StockPage::ASKS_STOCK => '1'];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'tab=material&#038;group=') && str_contains($html, 'tab=lagerorte&#038;ort=' . $von . '"'), 'the material list: the group leads to the list of that group, the place to what lies there');
// «Wenn ich im Bestand suche, springt er in die Materialübersicht … ich möchte den Bestand wissen».
$suche = \TaxmodStock\WordPress\Admin\MaterialPicker::page(true);
$pruefe(str_contains($suche, 'name="' . StockPage::ASKS_STOCK . '" value="1"') && str_contains($suche, 'name="filter" value="instock"') && ! str_contains(\TaxmodStock\WordPress\Admin\MaterialPicker::page(), 'name="' . StockPage::ASKS_STOCK . '"'), 'the search on «Bestand» keeps to what is in stock; the one on «Stammdaten» does not');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', ListPage::SHOW_ALL => '1', 'filter' => 'instock', StockPage::ASKS_STOCK => '1'];
$html = (new StockPage())->render();
$pruefe(str_contains($html, StockPage::ASKS_STOCK . '=1') && str_contains($html, 'name="' . StockPage::ASKS_STOCK . '" value="1"'), 'a search from «Bestand» stays one: its addresses and the list\'s own search keep it');
// D-1581, Live-Check 29 2026-11-22: «MCEBlaster» found once from «Bestand» stayed the list — a single hit there opens its stock.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'filter' => 'instock', StockPage::ASKS_STOCK => '1', 's' => 'LM2930T'];
$html = (new StockPage())->render();
$pruefe(preg_match('/taxmod-record-view is-active"[^>]*>Bestand</', $html) === 1 && str_contains($html, 'Zur Liste'), 'D-1581: a single hit of a search from «Bestand» opens its stock, whatever «Einzeltreffer öffnen» says');
try {
    (new StockService())->moveThings([$r['lm']], $von, '2026-11-02', 'nichts');
    $pruefe(false, 'a bulk Umbuchung with nothing left to move is refused');
} catch (TaxmodStock\Core\StockError $e) {
    $pruefe(true, 'a bulk Umbuchung with nothing left to move is refused');
}

// D-997 · one thing opened as the modeller's record page (D-1675 (2)): the head «Material – Name», the views as tabs.
foreach (['daten' => 'Taxonomy Modeller', 'einkauf' => 'LM2930T-5.0 ×5', 'lager' => 'Mindestbestand', 'bestand' => 'Umbuchen', 'verkauf' => 'später'] as $view => $erwartet) {
    $_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['lm'], 'view' => $view];
    $html = (new StockPage())->render();
    $pruefe(str_contains($html, '>Material – LM2930T-5.0</span>') && str_contains($html, 'taxmod-record-view is-active') && str_contains($html, $erwartet) && ! str_contains($html, 'notice-error'), "the thing's tab «{$view}» shows its head «Material – …» (D-1526) and «{$erwartet}»");
}

// D-1675 (2), D-1676 (1): summary · bar · key figures · tabs · open view in the first card; the lots stand inside the tab «Bestand» (D-1702)
// (Stefan 04.12. «beim Bestand hätte ich erwartet, dass das in der Tab ist und nicht drunter»).
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['lm'], 'view' => 'bestand'];
$html  = (new StockPage())->render();
$reihe = array_map(static fn (string $teil): int|false => strpos($html, $teil), ['class="taxmod-record-head"', 'class="taxmod-record-bar"', 'class="taxmod-tile', 'class="taxmod-record-views"', 'class="taxmod-record-panel"', '>Bestände (']);
$pruefe(! in_array(false, $reihe, true) && $reihe === array_values(array_unique($reihe)) && $reihe === (static function (array $r): array { sort($r); return $r; })($reihe)
    && ! str_contains($html, 'style="display:flex;gap:16px'), 'D-1675 (2): a material reads summary · bar · tiles · tabs, its lots «Bestände (n)» inside the tab «Bestand»');

// Stefan 2026-12-12 «das Hauptbild wird nicht komplett gezeigt … die Bilder sollen rechts neben den Text direkt»: the head
// shows every picture of «Bilder» behind its text, the title picture first, each whole — WordPress' size «medium», never the
// «thumbnail» it cuts square — and each a link to the picture itself. A material without a picture has no picture box.
$kopfOhne = ! str_contains($html, 'taxmod-record-head-image');
require_once ABSPATH . 'wp-admin/includes/image.php';
$kopfBilder = [];

foreach ([[400, 200], [200, 400]] as [$breit, $hoch]) {
    $datei = wp_upload_bits('taxmod-kopf-' . wp_generate_password(6, false) . '.png', null, (static function () use ($breit, $hoch): string {
        if (! function_exists('imagecreatetruecolor')) {
            return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        }

        ob_start();
        imagepng(imagecreatetruecolor($breit, $hoch));

        return (string) ob_get_clean();
    })());
    $bild  = (int) wp_insert_attachment(['post_mime_type' => 'image/png', 'post_title' => 'taxmod kopf', 'post_status' => 'inherit'], $datei['file']);
    wp_update_attachment_metadata($bild, wp_generate_attachment_metadata($bild, $datei['file']));
    $kopfBilder[] = $bild;
}

$kopfVorher = (new StockService())->picturesOf([$r['lm']])[$r['lm']]['pictures'];
// Stefan 2026-12-18: the head is the modeller's now; it finds the pictures by the shared role «images», here the run's own field.
$kopfRollen = get_option(\Taxmod\WordPress\Roles::OPTION, []);
update_option(\Taxmod\WordPress\Roles::OPTION, array_replace_recursive(is_array($kopfRollen) ? $kopfRollen : [], ['fields' => ['images' => $r['bilder']]]));
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
(new StockService())->write([['op' => 'set_values', 'record' => (string) $r['lm'], 'values' => [(string) $r['bilder'] => ['values' => array_map(static fn (int $b): string => 'media:' . $b, $kopfBilder)]]]]);
// This check is about the head's own strip; with WP Usefull Blocks the modeller draws its gallery instead (Stefan 31.12., checked
// in the modeller's record-head-check), so its answer is set aside for this one render.
global $wp_filter;
$kopfGalerie = $wp_filter['wp_usefull_blocks_gallery_html'] ?? null;
remove_all_filters('wp_usefull_blocks_gallery_html');
$html     = (new StockPage())->render();

if ($kopfGalerie !== null) {
    $wp_filter['wp_usefull_blocks_gallery_html'] = $kopfGalerie;
}

$kopf     = preg_match('~<div class="taxmod-record-head">.*?<div class="taxmod-record-head-images">(.*?)</div></div>~s', $html, $kopfTeil) === 1 ? $kopfTeil[1] : '';
$kopfGanz = $kopf !== '' && strpos($html, 'class="taxmod-record-head-text"') < strpos($html, 'class="taxmod-record-head-images"') && substr_count($kopf, '<a ') === 2;
$kopfOrt  = 0;

foreach ($kopfBilder as $bild) {
    $mittel   = basename((string) (wp_get_attachment_image_src($bild, 'medium')[0] ?? ''));
    $klein    = basename((string) (wp_get_attachment_image_src($bild, 'thumbnail')[0] ?? ''));
    $stelle   = strpos($kopf, 'href="' . esc_url((string) wp_get_attachment_url($bild)) . '"');
    $kopfGanz = $kopfGanz && $stelle !== false && $stelle >= $kopfOrt && str_contains($kopf, '/' . $mittel . '"') && ($klein === $mittel || ! str_contains($kopf, '/' . $klein . '"'));
    $kopfOrt  = (int) $stelle;
}

$pruefe($kopfOhne && $kopfGanz && str_contains($kopf, 'class="taxmod-record-head-image"') && str_contains($kopf, 'rel="noopener"'),
    'Stefan 12.12.: the material\'s head shows all its pictures behind the text, the title picture first, each whole (size «medium») and linked to the picture; without a picture no box');
(new StockService())->write([['op' => 'set_values', 'record' => (string) $r['lm'], 'values' => [(string) $r['bilder'] => ['values' => $kopfVorher]]]]);
update_option(\Taxmod\WordPress\Roles::OPTION, $kopfRollen);
(new ReflectionProperty(\Taxmod\WordPress\Roles::class, 'current'))->setValue(null, null);
array_map(static fn (int $b) => wp_delete_attachment($b, true), $kopfBilder);

$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $r['lm'], 'view' => 'daten'];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'tab=gruppenbestand&#038;group=' . $r['teile'] . '"') || str_contains($html, 'tab=gruppenbestand&amp;group=' . $r['teile'] . '"'), 'each group of the head path links to its «Gruppenbestand» (2026-11-06)');

$_GET = ['page' => StockPage::PAGE, 'tab' => 'material'];
$html = (new StockPage())->render();
// D-1433 G (modeller 0.2.134): the empty choice now carries WordPress' words, so the check asks for the empty option, not its text.
$pruefe(str_contains($html, '<option value="">') && str_contains($html, 'data-taxmod-ask="taxmod-stock-bulk-transfer"') && str_contains($html, 'taxmod-bulk-asks'), 'D-1202: «Umbuchen nach …» stands in the one bulk choice, its dialog opens from there');

$pruefeEtikett(! class_exists(Taxmod\Core\Renderer\DialogMarkup::class) || (str_contains($html, 'data-taxmod-ask="taxmod-stock-material-labels"') && str_contains($html, 'value="materialetiketten-pdf"') && str_contains($html, '>Material 40×30</option>')), 'D-1202: «Etiketten drucken …» for the ticked materials stands in the one bulk choice, with the material labels');

// His word 2026-11-08: «kein Standard-Int-Feld. Sondern wieder was Eigenes.» — the label count is the model's integer field.
$pruefeEtikett(! class_exists(Taxmod\WordPress\Draw\DialogNumber::class) || (str_contains($html, '<input type="number" name="copies" form="') && ! str_contains($html, 'name="copies" min="1" max="50" step="1" placeholder=')), 'the label count in «Etiketten drucken …» is the model\'s integer field');

// D-1439 (moved from the modeller's LabelButton, PR-9): the stock hands its list to the labels module's one render path.
if (class_exists(TaxmodLabel\WordPress\LabelButton::class)) {
    $vorlagen = (new StockService())->labelTemplates();
    $dialog   = array_diff_key($vorlagen->dialog($r['etk40'], ['record' => $r['lm']]), ['choices' => 1, 'chosen' => 1, 'printers' => 1]);
    // ⚠️ The check's own «Bezeichnung» stands beside the model's shipped one at the material, and a layout naming the field by
    // name gets the first — the shipped, composed one, empty here (measured 2026-11-20). By id the layout reads the check's field.
    $dialog['layout'] = str_replace('"field":"Bezeichnung"', '"field":"' . $r['label'] . '"', (string) $dialog['layout']);
    $gefuellt = TaxmodLabel\WordPress\LabelButton::filled(new TaxmodLabel\Core\LabelContent('M-' . $r['lm'], 'LM2930T-5.0'), $dialog);
    $gut = $gefuellt !== null && ($gefuellt->values[(string) $r['label']] ?? '') === 'LM2930T-5.0' && $gefuellt->format->widthMm === 40.0;
    $pruefe($gut, 'D-1202: a ticked material\'s label reads its own «Bezeichnung», on the 40×30 label');
    if (! $gut) {
        // What the labels module answered, so a red line says where it broke: the catalog, the record's fields or the format.
        echo '       catalog: ', get_class($vorlagen), ', dialog keys: ', implode(',', array_keys($dialog)), ', filled: ', $gefuellt === null ? 'null' : json_encode(['values' => $gefuellt->values, 'width' => $gefuellt->format->widthMm], JSON_UNESCAPED_UNICODE), "\n";
        echo '       record fields: ', json_encode(TaxmodLabel\WordPress\LabelButton::recordValues($r['lm'], [(string) $r['label']]), JSON_UNESCAPED_UNICODE), "\n";
    }
    $pdf = apply_filters('taxmod_label_render', null, [['code' => 'M-' . $r['lm'], 'title' => 'LM2930T-5.0', 'copies' => 2, 'template' => $dialog]], 'pdf');
    $pruefe(is_array($pdf) && str_starts_with((string) ($pdf['pdf'] ?? ''), '%PDF') && ($pdf['labels'] ?? 0) === 2, 'D-1439: the material labels go through taxmod_label_render, one PDF for the list');
} else {
    $etikettUebersprung += 2;
}

// D-1238: «print-label» reaches the place label through the filter, not only material and lot.
$platzEtikett = apply_filters('taxmod_label_for', null, 'O', $r['platz'], $r['etk40'], 0);
$pruefeEtikett(is_array($platzEtikett) && isset($platzEtikett['template']), 'D-1238: a place label (O-) comes back through taxmod_label_for');
// Stefan 13.12.: the letter is the place's own, as the print button prints it — asked with the wrong one, the right one comes back.
$soll   = ((new StockService())->locationTree()->isMovable($r['platz']) ? 'K' : 'O') . '-' . $r['platz'];
$falsch = apply_filters('taxmod_label_for', null, $soll[0] === 'K' ? 'O' : 'K', $r['platz'], $r['etk40'], 0);
$pruefeEtikett(($platzEtikett['code'] ?? '') === $soll && ($falsch['code'] ?? '') === $soll, 'Stefan 13.12.: taxmod_label_for names the place\'s own letter (K box, O fixed), whichever was asked');
// Stefan 07.12. («bei der Box müssten 2 Etiketten hinterlegt sein»): the count comes back with the label; without a label named, the
// print rule of the place type chooses — and where none holds, nothing (D-1519: no preselection without a rule).
$ohneVorlage = apply_filters('taxmod_label_for', null, 'O', $r['platz'], 0, 0);
$regel       = (new StockService())->labelRule('location', $r['platz'], 0);
$pruefeEtikett(is_int($platzEtikett['copies'] ?? null) && $platzEtikett['copies'] >= 1
    && ($regel === null ? $ohneVorlage === null : is_array($ohneVorlage) && ($ohneVorlage['copies'] ?? 0) === ($regel['copies'] ?? $ohneVorlage['copies'])), 'D-1519: «print-label» without a label takes the print rule\'s label and count, as the print button preselects');

// D-1239: the label abilities moved to the labels module (taxmod-label/labels, label-save, label-remove; D-1296) — their check went with them.

if (method_exists(ListPage::class, 'thumbnails')) {
    $_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'group' => (string) $r['teile']];
    $mit  = (new StockPage())->render();
    update_option('taxmod_list_images', '0');
    $ohne = (new StockPage())->render();
    delete_option('taxmod_list_images');
    $pruefe(str_contains($mit, '>Bild<') && ! str_contains($ohne, '>Bild<'), 'D-1204: the material list has a picture column, and none with pictures switched off');
}

$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'group' => (string) $r['teile']];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'value="' . $r['teile'] . '" selected') && str_contains($html, 'LM2930T-5.0') && ! str_contains($html, 'notice-error'), 'the list filters by group');

// D-1174: «Gruppenbestand» — nothing until a group is picked in the tree; then everything in it and below it, with the totals.
// The group kept in the tree is his (user meta); the check starts without one.
delete_user_meta(get_current_user_id(), 'taxmod_tree_state');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'gruppenbestand'];
$html = (new StockPage())->render();
// F21 (BAU-1), Stefan 17.12.2026: without a group the tree stands over the whole width (Baumübersicht), no list beside it.
$pruefe(str_contains($html, 'Materialgruppen') && str_contains($html, 'class="taxmod-card taxmod-stock-tree-overview"') && ! str_contains($html, 'LM2930T-5.0</a>') && ! str_contains($html, 'notice-error'), 'D-1174, F21: «Gruppenbestand» shows the tree over the whole width until a group is clicked');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'gruppenbestand', 'group' => (string) $r['teile']];
$html = (new StockPage())->render();
$pruefeEtikett(! class_exists(Taxmod\Core\Renderer\DialogMarkup::class) || str_contains($html, 'value="materialetiketten-pdf"'), 'D-1202: the group stock offers the same bulk label print');
$pruefe(str_contains($html, 'LM2930T-5.0') && str_contains($html, 'Menge gesamt') && str_contains($html, 'data-source="' . StockPage::DETAILS_MATERIAL . '"') && ! str_contains($html, 'notice-error'), 'D-1174: a group shows its materials, the totals as tiles and lots loaded when a row opens');
// D-1174, his screenshot 2026-11-19 05:47: the group the tree holds for him is the list's group, also without «group» in the
// address — never «Links eine Materialgruppe wählen» beside a chosen group.
$ohneAdresse = (static function (): string { $_GET = ['page' => StockPage::PAGE, 'tab' => 'gruppenbestand']; return (new StockPage())->render(); })();
// F21 (BAU-1): «Zurück zum Baum» leads to the tree — a group from before is not opened again; the opened group has the way back.
$pruefe(! str_contains($ohneAdresse, 'LM2930T-5.0') && str_contains($ohneAdresse, 'class="taxmod-card taxmod-stock-tree-overview"'), 'F21: «Gruppenbestand» without a group in the address is the tree, never the group opened before');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'gruppenbestand', 'group' => (string) $r['teile']];
$mitGruppe = (new StockPage())->parts();
$pruefe($mitGruppe['side'] === '' && str_contains($mitGruppe['main'], 'taxmod-tree-back') && str_contains($mitGruppe['main'], 'tab=gruppenbestand"') && ! str_contains($mitGruppe['main'], 'taxmod-stock-tree-overview'), 'F21: an opened group stands over the whole width with «Zurück zum Baum», no tree beside it');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'gruppenbestand', 'group' => (string) $r['teile']];
// D-1470, his report 2026-11-18 19:52: the current branch stands chosen in «Material in andere Gruppe …», the two bulk moves
// name what they move, each row is an anchor the way back lands on, and the side column takes part when an act redraws the page.
$pruefe((bool) preg_match('/name="group"[^>]*value="' . $r['teile'] . '"[^>]*checked|value="' . $r['teile'] . '"[^>]*name="group"[^>]*checked/', $html), 'D-1470: «Material in andere Gruppe …» opens on the group shown');
$pruefe(str_contains($html, 'Material in andere Gruppe …') && str_contains($html, 'Bestand an anderen Lagerort …') && ! str_contains($html, '>Verschieben nach …<') && ! str_contains($html, '>Umbuchen nach …<'), 'D-1470: the bulk moves say «Material in andere Gruppe …» and «Bestand an anderen Lagerort …»');
$pruefe(str_contains($html, 'id="taxmod-stock-row-' . $bc . '"'), 'D-1470: each material row is an anchor');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $bc, 'view' => 'daten'];
$zurueck = (new StockPage())->render();
$pruefe((bool) preg_match('/class="button taxmod-button[^"]*" href="[^"]*tab=gruppenbestand(&#038;|&amp;|&)group=' . $r['teile'] . '[^"]*#taxmod-stock-row-' . $bc . '"/', $zurueck), 'D-1470: back from a material opened in «Gruppenbestand» leads to that group, at its row');
$pruefe(str_contains(LogisticsShell::wrap(StockPage::PAGE, '<p>x</p>', '<p>side</p>'), 'id="taxmod-shell-side" data-taxmod-morph'), 'D-1470: the side column is redrawn with the page after an act (data-taxmod-morph)');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'gruppenbestand', 'group' => (string) $r['teile']];
// D-1259, his word «wir müssen einstellungen auch an der material gruppe ermöglichen»: the group's Lager view sets its properties.
$pruefe(str_contains($html, 'value="' . StockPage::GROUP_PROPERTIES . '"') && str_contains($html, 'id="taxmod-stock-group-test"') && str_contains($html, 'name="place"'), 'D-1259: the group\'s Lager view offers «Nach Wareneingang testen» and «Standard-Lagerort»');
(new StockService())->setGroupProperty($r['teile'], StockService::TEST_PROPERTY, true);
$html = (new StockPage())->render();
// Grenzlauf 2026-11-17 (modeller D-1427, PR-9): the field is drawn by the modeller's form renderer now, which writes a bare `selected`.
$jaGewaehlt = static fn (string $html): bool => (bool) preg_match('/<option value="1" selected(?:=\'selected\')?>Ja<\/option>/', $html);
$pruefe($jaGewaehlt($html), 'D-1259: a group\'s own «Ja» stands chosen');
$above = (new StockService())->groupParents()[$r['teile']] ?? 0;
$above > 0 ? (new StockService())->setGroupProperty($above, StockService::TEST_PROPERTY, true) : null;
$html = (new StockPage())->render();
$pruefe($above > 0 && $jaGewaehlt($html), 'D-1259: an own «Ja» equal to the one above still stands as its own, so saving keeps it');
$above > 0 ? (new StockService())->setGroupProperty($above, StockService::TEST_PROPERTY, null) : null;
(new StockService())->setGroupProperty($r['teile'], StockService::TEST_PROPERTY, null);
// INF-137 (changes D-1266, PR-9): the label is the print rules' alone — the group's Lager view offers no default labels any more.
$pruefe(! str_contains($html, 'name="' . StockService::MATERIAL_LABEL_PROPERTY . '"') && ! str_contains($html, 'name="' . StockService::LOT_LABEL_PROPERTY . '"') && ! str_contains($html, 'Standard-Etikett'), 'INF-137: the group\'s Lager view has no «Standard-Etikett Material/Posten»');

// D-1440, his words 2026-11-18 11:33/11:36: «Einbuchen» is no item of its own — booking is part of «Angekommen», one row per
// purchase under its order's line, one bar, nothing to open. ⚠️ Changed with D-1440: the checks of the old order list with
// «Gleich aufgeklappt» (D-989) are gone with that list; «Wareneingang» is no longer a choice of «Ansicht der Reiter».
// Gone too: «the goods receipt finds an order by what its purchases are» — «Angekommen» searches with the cockpit's own search.
$links = array_column(array_merge(...array_column(TaxmodStock\WordPress\Admin\LogisticsShell::navigation()->areas(), 'items')), 'tab');
$pruefe(! in_array('wareneingang', $links, true) && in_array('arrived', $links, true), 'D-1440: the navigation has no «Einbuchen»; booking stands under «Angekommen»');
$pruefe(! array_key_exists('wareneingang', TaxmodStock\Core\ViewSettings::DEFAULTS), 'D-1440: «Gleich aufgeklappt» is no choice for the goods receipt any more');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material'];
$tabs = (new StockPage())->render();
// D-1243: the tabs of «Bestand» are gone; every one of its pages is still an item of the navigation on the left.
$pruefe(! str_contains($tabs, 'nav-tab-wrapper') && array_diff(['material', 'gruppenbestand', 'inventur', 'verbrauch', 'reservierungen', 'lagerorte'], $links) === [], 'D-1243: «Bestand» has no tabs; Material, Gruppenbestand, Inventur, Verbrauch, Reservierungen, Platzbestand stand in the navigation');
$html = (new StockPage())->receiptTable([$r['best'] => 'Bestellung 1', $r['best2'] => 'Bestellung 2'], InboundPage::BACK, '');
$pruefe(substr_count($html, 'taxmod-stock-order-head') === 0 && str_contains($html, '<td>Bestellung 1</td>') && str_contains($html, '<td>Bestellung 2</td>') && substr_count($html, 'id="taxmod-stock-receipt-all"') === 1 && substr_count($html, 'taxmod-stock-receipt-bulk-0') >= 1
    && substr_count($html, 'Je Bestellposition das Material:') === 1 && ! str_contains($html, '<tr class="taxmod-list-details') && str_contains($html, 'name="order_of[' . $r['kaufC'] . ']" value="' . $r['best2'] . '"'),
    'D-1448 (changes D-1440): the purchases of several orders stand in one table, each naming its order in its own column, with one bar, one form and the explanation once');
$pruefe(str_contains($html, 'Angehakte einlagern …') && str_contains($html, 'Lagerort für alle …') && str_contains($html, 'value="zuordnen"'), 'D-1440: the one bar has «Angehakte einlagern …», «Lagerort für alle …» and saving');
// An open row drawn on its own: by now the fixture's purchases are booked, so the row is given as open (lock none, no material).
$zeile = new ReflectionMethod(StockPage::class, 'receiptRow');
$suche = new ReflectionMethod(StockPage::class, 'receiptLookups');
$offen = [$r['kaufC'] => ['model' => null, 'lock' => null, 'proposal' => null]];
delete_option(StockService::RECEIPT_INBOUND);
$seite = new StockPage();
$ohne  = (string) $zeile->invoke($seite, $r['best2'], $r['kaufC'], $offen[$r['kaufC']], ['where' => []] + $suche->invoke($seite, $offen, false), false, [], InboundPage::BACK, true);
update_option(StockService::RECEIPT_INBOUND, $r['platz'], false);
$seite = new StockPage();
$mit   = (string) $zeile->invoke($seite, $r['best2'], $r['kaufC'], $offen[$r['kaufC']], ['where' => []] + $suche->invoke($seite, $offen, false), false, [], InboundPage::BACK, true);
$pruefe(str_contains($mit, 'value="positioneinlagern-' . $r['kaufC'] . '"') && ! str_contains($ohne, 'value="positioneinlagern-' . $r['kaufC'] . '"')
    && str_contains($ohne, '«Lagerort Wareneingang» in den Einstellungen') && str_contains($mit, 'name="order_of[' . $r['kaufC'] . ']"'),
    'D-1440: each open row has «Einlagern»; without a place and without «Lagerort Wareneingang» it is greyed and says why');
delete_option(StockService::RECEIPT_INBOUND);
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material'];
// D-1675 (1): the head reads its module from the page WordPress is on ($plugin_page, set by wp-admin), as on the site.
$GLOBALS['plugin_page'] = StockPage::PAGE;
$html = (new StockPage())->render();
unset($GLOBALS['plugin_page']);
// D-1462 (Modeller 0.2.152): the foot repeats the head only below rows — a search prompt or an empty list has none (PR-9: the
// check follows the current target state).
$fehlt = array_keys(array_filter(['taxmod-list' => true, 'search-box' => true, '<tfoot>' => ! str_contains($html, 'class="no-items'), 'sortable' => true, 'taxmod-stock-pagetabs' => false, 'taxmod-masthead-module">Logistik<' => true, 'taxmod-masthead-screen">' . __('Material', 'taxmod-stock') . '<' => true], static fn (bool $soll, string $teil): bool => str_contains($html, $teil) !== $soll, ARRAY_FILTER_USE_BOTH));
$pruefe($fehlt === [], 'the material list is the shared list page with search and sortable columns, without the tabs of «Bestand» (D-1243)' . ($fehlt === [] ? '' : ' — wrong: ' . implode(', ', $fehlt)));
// Kamera-Scan (Stefan 2026-12-18, S5/S6), changed by Stefan 2026-12-28 «Scan-Modul zentral in den Kopf»: the camera sits in the head's
// scan field only; a list search keeps no camera button of its own (its search still opens a scanned code's one record).
$nurKopf = static fn (string $seite): bool => substr_count($seite, 'taxmod-scan-button') === substr_count($seite, 'data-taxmod-scan-for="taxmod-head-scan-code"');
$pruefe($nurKopf($html), 'the material list\'s search has no camera button of its own — the head has it');
$_GET = ['page' => InboundPage::PAGE];
$pruefe($nurKopf((new InboundPage())->render()), 'the goods-receipt search has no camera button of its own — the head has it');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 's' => 'LM2930'];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'LM2930T-5.0') && ! str_contains($html, 'BC640'), 'the search narrows the material list');
// Plan 2.0 (Stefan 23.12.): the stock columns stand in the list asked from «Bestand»; under Stammdaten › Material they are off.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'filter' => 'instock', 'orderby' => 'free', 'order' => 'desc', StockPage::ASKS_STOCK => '1'];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'sorted desc') && str_contains($html, 'value="instock" selected') && ! str_contains($html, 'notice-error'), 'the material list sorts by stock and filters');

// Concept R3 · a lot purchase told apart: its parts become purchases of the order, each with its material, and can then be received.
$pruefe(str_contains($einbuchen($r['best']), 'split=' . $r['kaufA']), 'a lot purchase offers «Aufteilen»');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'wareneingang', 'order' => $r['best'], 'split' => $r['kaufA']];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'Konvolut aufteilen: Konvolut unbestimmt') && str_contains($html, 'name="rows[0][quantity]"') && ! str_contains($html, 'notice-error'), 'the split form names the lot purchase and offers rows');
(new StockService())->splitPurchase($r['best'], $r['kaufA'], [
    new SplitRow($r['t1'], null, 'BC640 aus Konvolut', '2', null),
    new SplitRow(null, new NewThing($r['teile'], 'MPSA42'), 'MPSA42', '3', '0,30'),
]);
$s     = new StockService();
$teile = $s->table('order')->all($r['best'], $r['o_pos']);
$plan  = $s->receiptPlan($r['best']);
$neuK  = (int) (array_values(array_diff($teile, [(string) $r['kaufA'], (string) $r['kaufB']]))[0] ?? 0);
$pruefe(count($teile) === 3 && $neuK > 0, 'the second part joins the order as a purchase of its own');
$pruefe($plan[$r['kaufA']]['lock'] === null && $plan[$r['kaufA']]['model'] === $r['t1'] && $s->table('purchase')->first($r['kaufA'], $r['label']) === 'BC640 aus Konvolut', 'the lot purchase became its first part, determined, with its material');
$pruefe(isset($plan[$neuK]) && $plan[$neuK]['lock'] === null && ($plan[$neuK]['model'] ?? 0) > 0 && $s->table('purchase')->first($neuK, $r['k_anz']) === '3', 'the new part has its new material and its quantity');
$vor = $s->ledger()->stockOf($r['t1']);
(new StockService())->bookReceipt($r['best'], [$r['kaufA'] => ReceiptChoice::keep(), $neuK => ReceiptChoice::keep()], '2026-10-28', 'WE Konvolut');
$s = new StockService();
$pruefe($s->ledger()->stockOf($r['t1']) === $vor + 2.0 && $s->ledger()->stockOf((int) $plan[$neuK]['model']) === 3.0 && $s->table('order')->first($r['best'], $r['o_stat']) === (string) $r['s_ganz'], 'both parts are received and the order is complete');

// D-1090/D-1091, his words «links baum rechts detail» and «Ja das passt»: places in the modeller's tree, a box is a carrier.
$ort = static fn (string $name, int $parent, bool $movable = false): int => (int) ((new StockService())->createPlace($name, $parent, $movable, 0)['refs']['ort'] ?? 0);
$schrank = $ort('__Schrank', $r['lager']);
$fach1   = $ort('__Schublade 1', $schrank);
$fach2   = $ort('__Schublade 2', $schrank);
$kiste   = $ort('__Kiste', $fach1, true);
$s       = new StockService();
$posten  = (int) ($s->ledger()->lotsOf($bc)[0] ?? 0);
$wo      = $s->ledger()->placesOf($posten);
$menge   = (float) reset($wo);
$s->moveLot($posten, (int) key($wo), $kiste, (string) $menge, '2026-11-02', 'Umbuchung in die Kiste');
$bestand = (new StockService())->ledger()->stockOf($bc);
$vorgaenge = count((new StockService())->table('transaction')->ids());
(new StockService())->movePlace($kiste, $fach2, '2026-11-02', 'Umlagerung');
$s = new StockService();
$pruefe($s->locationTree()->parentOf($kiste) === $fach2, 'a box from Schublade 1 to Schublade 2 of the same Schrank hangs there');
$pruefe(array_map(static fn (array $m): array => [substr($m['date'], 0, 10), $m['from'], $m['to']], $s->relocationsOf($kiste)) === [['2026-11-02', $fach1, $fach2]], 'its move is a Vorgang «Umlagerung» with the box, from and to (D-1091)');
$pruefe(($s->ledger()->placesOf($posten)[$kiste] ?? 0.0) === $menge && $s->ledger()->stockOf($bc) === $bestand, 'what lies in the box stays in it; no lot is rebooked');
(new StockService())->movePlace($fach1, 0, '2026-11-02', 'Umlagerung');
$pruefe(count((new StockService())->table('transaction')->ids()) === $vorgaenge + 1, 'a fixed place hung elsewhere is a change of the structure, no Vorgang');
(new StockService())->movePlace($fach1, $schrank, '2026-11-02', 'Umlagerung');

// His wish 2026-11-04: «liste mit kindern und massen funktion … verschieben» — the ticked Unterorte move in one write.
$vorgaenge = count((new StockService())->table('transaction')->ids());
(new StockService())->movePlaces([$fach1, $fach2], $r['lager'], '2026-11-04', 'Umlagerung');
$s = new StockService();
$pruefe($s->locationTree()->parentOf($fach1) === $r['lager'] && $s->locationTree()->parentOf($fach2) === $r['lager'] && $s->locationTree()->parentOf($kiste) === $fach2 && count($s->table('transaction')->ids()) === $vorgaenge, 'Verschieben of ticked Unterorte: both hang there with what is in them; fixed places make no Vorgang');
(new StockService())->movePlaces([$fach1, $fach2], $schrank, '2026-11-04', 'Umlagerung');
(new StockService())->movePlaces([$kiste], $fach1, '2026-11-04', 'Umlagerung');
$pruefe(count((new StockService())->table('transaction')->ids()) === $vorgaenge + 1, 'a ticked box moved is a Vorgang «Umlagerung» (D-1091)');
(new StockService())->movePlace($kiste, $fach2, '2026-11-04', 'Umlagerung');
try {
    (new StockService())->movePlaces([$fach1], $schrank, '2026-11-04', 'Umlagerung');
    $pruefe(false, 'ticked places already there move nothing');
} catch (StockError $e) {
    $pruefe($e->reason === 'nothing_to_book', 'ticked places already there move nothing');
}

// D-1134, his word «plätze im layoout zuletzt erstellten 3 plätze ? … od er5»: the Layout tile counts the places and names the newest.
$_GET  = ['page' => TaxmodStock\WordPress\Admin\CockpitPage::PAGE, TaxmodStock\WordPress\Admin\CockpitPage::AREA => 'masterdata', TaxmodStock\WordPress\Admin\CockpitPage::GROUP => 'Lagerstruktur'];
$kachel = (new TaxmodStock\WordPress\Admin\CockpitPage())->render();
$_GET  = [];
$pruefe(str_contains($kachel, '<span class="taxmod-tile-label">Layout</span><span class="taxmod-tile-figure">' . count((new StockService())->places()) . '</span>') && str_contains($kachel, '<span class="taxmod-tile-line">Zuletzt angelegt:</span><span class="taxmod-tile-line">Lager › __Schrank › __Schublade 2 › __Kiste</span><span class="taxmod-tile-line">Lager › __Schrank › __Schublade 2</span>'), 'the Layout tile counts the places and names the newest first');

// D-1692: the cockpit carries «Langsame Seiten (7 Tage)» from the modeller's days' counts (left out against an older modeller).
$_GET    = ['page' => TaxmodStock\WordPress\Admin\CockpitPage::PAGE];
$cockpit = (new TaxmodStock\WordPress\Admin\CockpitPage())->render();
$_GET    = [];
$pruefe(! method_exists(\Taxmod\WordPress\Admin\PageTimesLog::class, 'slowPages') || str_contains($cockpit, '<span class="taxmod-tile-label">Langsame Seiten (7 Tage)</span>'), 'D-1692: the cockpit shows the tile of slow pages');

// D-1167, his word «eine Zeitraumübersicht … Umschalter über den Zeitraum … Tage vor- und zurückwählen»: the day of the
// receipts above shows them, against the day before, with a chart and the list of what happened.
$_GET     = ['page' => TaxmodStock\WordPress\Admin\CockpitPage::PAGE, 'span' => 'day', 'day' => '2026-10-21'];
$zeitraum = (new TaxmodStock\WordPress\Admin\CockpitPage())->render();
$_GET     = [];
$pruefe(! str_contains($zeitraum, 'notice-error') && str_contains($zeitraum, '<span class="taxmod-tile-label">Wareneingang</span>') && str_contains($zeitraum, 'class="taxmod-chart"'), 'Zeitraum: the day of the receipts has its tiles and its chart (D-1167)');
// Live-Check 53 (the cockpit 214 MB for one day): the period reads the book of its window by id, never a whole node of the book;
// «Verbrauch nach Art und Jahr» reads it once and keeps the figures until a record changes (D-1198).
$buchKnoten = array_map(static fn (string $k): int => (new StockService())->structure()->node($k), ['transaction', 'line', 'lot', 'order', 'lager']);
$ganzGelesen = [];
$horcher     = static function (string $q) use (&$ganzGelesen, $buchKnoten): string {
    // The first statement of reading a node whole (`ModelDoor::records`): its record ids.
    if (preg_match('/SELECT id FROM \S*taxmod_node_records WHERE node_id = (\d+) AND relation_id = 0 ORDER BY id ASC/', $q, $m) === 1) {
        $ganzGelesen = [...$ganzGelesen, ...array_intersect($buchKnoten, [(int) $m[1]])];
    }

    return $q;
};
$_GET = ['page' => TaxmodStock\WordPress\Admin\CockpitPage::PAGE, 'span' => 'day', 'day' => '2026-10-21'];
(new TaxmodStock\WordPress\Admin\CockpitPage())->render();
add_filter('query', $horcher);
$fenster = (new TaxmodStock\WordPress\Admin\CockpitPage())->render();
remove_filter('query', $horcher);
$_GET = [];
$pruefe(! method_exists(\Taxmod\WordPress\ModelDoor::class, 'recordsDated') || ($ganzGelesen === [] && $fenster === $zeitraum),
    'Live-Check 53: the cockpit\'s period reads no whole node of the book, and shows the same' . ($ganzGelesen === [] ? '' : ' (read whole: ' . implode(',', array_map(static fn (int $n): string => (string) array_search($n, array_combine(['transaction', 'line', 'lot', 'order', 'lager'], $buchKnoten), true), array_unique($ganzGelesen))) . ')') . ($fenster === $zeitraum ? '' : ' (drawn differently)'));
// D-1500: the day stands in the shared date cell (the site's date format, sortable by its moment).
$pruefe(substr_count($zeitraum, '<td>' . ListPage::dateCell('2026-10-21') . '</td>') >= 2 && str_contains($zeitraum, 'aria-current="true">' . __('Day', 'taxmod') . '</a>'), 'Zeitraum: the Vorgänge of the day are listed, the span «Day» is marked');

// D-1139, his word «projekt gebinde … haben die ja ein bom und auch evtl einen bestand … ob der übereinstimmt bzw was fehlt».
$bom = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'proj', 'name' => '__Projekte', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'plat', 'name' => '__Platinen', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'rev', 'name' => '__Revisionen', 'parent' => $r['stock']],
    ['op' => 'create_node', 'ref' => 'sl', 'name' => '__Part List Item', 'parent' => $r['stock']],
    $field('lo_proj', $r['lo'], 'Projekt', '@proj', 'aggregation', '0..1'),
    $field('pj_plat', '@proj', 'Platinen', '@plat', 'aggregation', '0..*'),
    $field('pl_rev', '@plat', 'Revisionen', '@rev', 'aggregation', '1..*'),
    $field('rv_pos', '@rev', 'Positionen', '@sl', 'aggregation', '0..*'),
    $field('sl_part', '@sl', 'Part', 402, 'aggregation', '1..1'),
    $field('sl_anz', '@sl', 'Anzahl', $int, 'composition', '1..1'),
    ['op' => 'create_record', 'ref' => 'alt', 'node' => '@sl'],
    ['op' => 'set_values', 'record' => '@alt', 'values' => ['@sl_part' => (string) $r['lm'], '@sl_anz' => '9']],
    ['op' => 'create_record', 'ref' => 'sl1', 'node' => '@sl'],
    ['op' => 'set_values', 'record' => '@sl1', 'values' => ['@sl_part' => (string) $bc, '@sl_anz' => (string) ((int) $menge + 1)]],
    ['op' => 'create_record', 'ref' => 'sl2', 'node' => '@sl'],
    ['op' => 'set_values', 'record' => '@sl2', 'values' => ['@sl_part' => (string) $r['t2'], '@sl_anz' => '1']],
    ['op' => 'create_record', 'ref' => 'r1', 'node' => '@rev'],
    ['op' => 'set_values', 'record' => '@r1', 'values' => [(string) $r['label'] => 'Rev 1.0', '@rv_pos' => ['values' => ['@alt']]]],
    ['op' => 'create_record', 'ref' => 'r2', 'node' => '@rev'],
    ['op' => 'set_values', 'record' => '@r2', 'values' => [(string) $r['label'] => 'Rev 1.1', '@rv_pos' => ['values' => ['@sl1', '@sl2']]]],
    ['op' => 'create_record', 'ref' => 'pl', 'node' => '@plat'],
    ['op' => 'set_values', 'record' => '@pl', 'values' => [(string) $r['label'] => 'Hauptplatine', '@pl_rev' => ['values' => ['@r1', '@r2']]]],
    ['op' => 'create_record', 'ref' => 'pj', 'node' => '@proj'],
    ['op' => 'set_values', 'record' => '@pj', 'values' => [(string) $r['label'] => '__Testkarte', '@pj_plat' => ['values' => ['@pl']]]],
    ['op' => 'set_values', 'record' => $schrank, 'values' => ['@lo_proj' => '@pj']],
]]);
$b = is_wp_error($bom) ? [] : $bom['refs'];
$pruefe($b !== [], 'the parts list of a project is set up' . (is_wp_error($bom) ? ': ' . $bom->get_error_message() : ''));
$struktur['nodes']  += ['project' => $b['proj'] ?? 0, 'board' => $b['plat'] ?? 0, 'board_revision' => $b['rev'] ?? 0, 'bom_position' => $b['sl'] ?? 0];
$struktur['fields'] += ['location_project' => $b['lo_proj'] ?? 0, 'project_boards' => $b['pj_plat'] ?? 0, 'board_revisions' => $b['pl_rev'] ?? 0, 'revision_positions' => $b['rv_pos'] ?? 0, 'position_part' => $b['sl_part'] ?? 0, 'position_count' => $b['sl_anz'] ?? 0];
update_option(StockService::OPTION, $struktur);
$s     = new StockService();
$boxes = $s->projectBoxes();
$bill  = $s->projectBill((int) ($b['pj'] ?? 0));
$rows  = $bill === null ? [] : array_column($bill->compare($s->presentIn($schrank)), null, 'thing');
$pruefe($boxes === [$schrank => (int) ($b['pj'] ?? 0)], 'the Schrank with a project is a project box');
$pruefe($bill?->revisions === [(int) ($b['r2'] ?? 0)] && ! isset($rows[$r['lm']]), 'the newest revision makes the list; the older one does not count');
$pruefe(($rows[$bc]['present'] ?? null) === $menge && ($rows[$bc]['missing'] ?? null) === 1.0 && ($rows[$r['t2']]['missing'] ?? null) === 1.0, 'what lies in the box inside the Schrank counts; one piece short and one part missing');
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'fertigung'];
$seite = implode('', (new StockPage())->parts());
// D-1301 (changes this check, PR-9; Grenzlauf 22.11. red with the manufacturing active): with the manufacturing module the
// tab leads there; the list itself is still the stock's and is checked directly.
$liste = (new ReflectionMethod(StockPage::class, 'projectBoxList'))->invoke(new StockPage());
$pruefe(str_contains($liste, '__Testkarte') && str_contains($liste, '2 Teile fehlen') && str_contains($liste, 'Stückliste aus: Rev 1.1'), 'Fertigung › Projekt-Gebinde shows the box, its project and what is missing');
$pruefe(StockPage::boxesInModule() === null ? str_contains($seite, '__Testkarte') : str_contains($seite, 'Projekt-Gebinde in der Fertigung öffnen'), 'D-1301: the tab shows the list, or with the manufacturing module leads to its project boxes');
$summary = apply_filters('taxmod_stock_project_boxes', null, []);
$pruefe(is_array($summary) && ($summary[$schrank]['project'] ?? 0) === (int) ($b['pj'] ?? 0) && ($summary[$schrank]['pieces'] ?? null) === array_sum($s->presentIn($schrank)) && ($summary[$schrank]['label'] ?? '') === $s->locationTree()->pathOf($schrank), 'D-1301: project_boxes answers each box with its project, its path and the pieces in it and below it');
$_GET  = [];

try {
    (new StockService())->movePlace($schrank, $kiste);
    $pruefe(false, 'a place does not go into what lies in it');
} catch (StockError $e) {
    $pruefe($e->reason === 'place_into_itself', 'a place does not go into what lies in it');
}

// D-1130: «Kopieren» — a place with or without its places inside, a material with its Lager view; nothing in stock comes along.
$s       = new StockService();
$orte    = count($s->places());
$kopie   = $s->copyPlace($schrank, '__Schrank (Kopie)', false);
$s       = new StockService();
$pruefe($kopie > 0 && count($s->places()) === $orte + 1 && $s->locationTree()->parentOf($kopie) === $r['lager'] && $s->locationTree()->pathOf($kopie) === $s->locationTree()->pathOf($r['lager']) . ' › __Schrank (Kopie)', 'Kopieren: the place stands beside itself under its new name, alone');
$tief    = (new StockService())->copyPlace($schrank, '__Schrank 2', true);
$s       = new StockService();
$baum    = $s->locationTree();
$pruefe(count($s->places()) === $orte + 1 + 4 && count($baum->withAllBelow($tief)) === 4 && in_array('Lager › __Schrank 2 › __Schublade 2 › __Kiste', array_map($baum->pathOf(...), $baum->withAllBelow($tief)), true), 'Kopieren with Unterorte: each place inside hangs in the copy of its parent');
$pruefe($baum->isMovable((int) array_values(array_filter($baum->withAllBelow($tief), static fn (int $p): bool => str_ends_with($baum->pathOf($p), '__Kiste')))[0]), 'the copied box is still a box');
$pruefe(array_sum(array_map(static fn (int $p): float => array_sum(array_map(static fn (array $at): float => (float) ($at[$p] ?? 0.0), $s->ledger()->stockByPlace())), $baum->withAllBelow($tief))) === 0.0 && $s->ledger()->stockOf($bc) === $bestand, 'nothing that lay in the original lies in the copy; the stock is unchanged');
(new StockService())->saveLager($bc, new LagerInput(true, null, $schrank, 7));
$teil  = (new StockService())->copyThing($bc);
$s     = new StockService();
$lager = $s->things()->lagerOf($teil);
$pruefe($teil > 0 && $teil !== $bc && $s->tableOf($r['teile'])->first($teil, $r['label']) === 'BC547C (Kopie)', 'Kopieren: the material stands beside itself with «(Kopie)» after its own name');
$pruefe($lager !== null && $lager !== $s->things()->lagerOf($bc) && $s->table('lager')->first($lager, $r['m_min']) === '7' && $s->table('lager')->first($lager, $r['m_ort']) === (string) $schrank && $s->table('lager')->first($lager, $r['m_einz']) === '1', 'the copy has a Lager view of its own with the same minimum, place and single flag');
$pruefe($s->ledger()->stockOf($teil) === 0.0 && $s->ledger()->stockOf($bc) === $bestand, 'the copy has no stock; the original keeps its own');

// F21 (BAU-1), Stefan 17.12.2026: the tree over the whole width (Baumübersicht), a click opens the place over the whole width.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'lagerstruktur'];
$uebersicht = (new StockPage())->parts();
$pruefe($uebersicht['side'] === '' && str_contains($uebersicht['main'], 'class="taxmod-card taxmod-stock-tree-overview"') && str_contains($uebersicht['main'], 'taxmod-record-tree') && str_contains($uebersicht['main'], 'data-taxmod-drag="1"') && str_contains($uebersicht['main'], 'tab=lagerstruktur&amp;ort=__ID__') && str_contains($uebersicht['main'], '__Kiste (1)'), 'F21: Lagerstruktur is the tree over the whole width, a click opens a place, the count follows the name');
$pruefe(str_contains($uebersicht['main'], 'data-taxmod-drop-record="0"') && str_contains($uebersicht['main'], 'taxmod-stock-drop-place') && str_contains($uebersicht['main'], 'for="taxmod-stock-new-place-0"') && str_contains($uebersicht['main'], 'id="taxmod-stock-new-place-0"'), 'F21: in the tree the top level takes a drop, a drop asks first, «Neuer Lagerort» opens its dialog there');
// F52 (Stefan 19.12.): «Zurück zum Baum» from an opened place lands on that place — chosen in the tree.
$_GET    = ['page' => StockPage::PAGE, 'tab' => 'lagerstruktur', 'ort' => $kiste];
$geoeffnet = (new StockPage())->parts();
$_GET    = ['page' => StockPage::PAGE, 'tab' => 'lagerstruktur', 'zuletzt' => $kiste];
$zurueck = (new StockPage())->parts();
$pruefe(str_contains($geoeffnet['main'], 'zuletzt=' . $kiste) && (bool) preg_match('/<input[^>]*name="taxmod_stock_place"[^>]*value="' . $kiste . '"[^>]*checked|<input[^>]*checked[^>]*name="taxmod_stock_place"[^>]*value="' . $kiste . '"/', $zurueck['main']),
    'F52: «Zurück zum Baum» names the place it came from, and the tree has it chosen');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'lagerstruktur', 'ort' => $kiste];
$html = (new StockPage())->render();
// Stefan 21.12. «gleiche Darstellung = gleicher Baustein»: the opened place is the modeller's record page, its way back «Zurück zum Baum».
$pruefe(str_contains($html, 'taxmod-back') && str_contains($html, 'Zurück zum Baum') && ! str_contains($html, 'data-taxmod-pick=') && ! str_contains($html, 'id="taxmod-stock-new-place-0"'), 'F21: an opened place stands alone with «Zurück zum Baum», no tree and no second «Neuer Lagerort» beside it');
$pruefe(str_contains($html, '>Lagerort – __Kiste<') && str_contains($html, 'Lager › __Schrank › __Schublade 2') && str_contains($html, 'Umlagerungen') && str_contains($html, 'taxmod-stock-move-place-' . $kiste) && str_contains($html, 'taxmod-stock-new-place-' . $kiste), 'Lagerstruktur: the place on the right with where it lies, its moves and its actions');
$pruefe(str_contains($html, 'name="return_ort" value="' . $kiste . '"'), 'Lagerstruktur: the forms come back to the place');
$pruefe(! str_contains($html, 'name="parent[' . $kiste . ']" value="' . $kiste . '"'), 'Verschieben does not offer the box itself');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'lagerstruktur', 'ort' => $schrank];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'id="taxmod-stock-children"') && str_contains($html, 'value="' . $fach1 . '" form="taxmod-stock-children"') && str_contains($html, 'value="' . $fach2 . '" form="taxmod-stock-children"') && ! str_contains($html, 'value="' . $kiste . '" form="taxmod-stock-children"'), 'Lagerstruktur: the Unterorte right inside the place stand in a list with checkboxes');
$pruefe(str_contains($html, 'taxmod-stock-children-move') && str_contains($html, 'value="orteverschieben"') && (! has_filter('taxmod_label_formats') || str_contains($html, 'value="etiketten-pdf"')), 'Lagerstruktur: «Verschieben nach …» and «Etiketten drucken …» for the ticked Unterorte');
// D-1380, his report 2026-11-15 «62x20 wird nicht angeboten … anstatt im text leer 2 oder 1 zu zeigen das sagt nix aus».
$pruefe(! has_filter('taxmod_label_formats') || (preg_match('/<option value="vorlage-\d+"[^>]*>Material 40×30 · 40 × 30 mm<\/option>.*<option value="holder62"/s', $html) === 1 && ! str_contains($html, 'leer: 2 bei beweglichen, sonst 1')
    && (str_contains($html, 'leer: je Ort die Anzahl seiner Druckregel') || str_contains($html, 'wie in der Druckregel'))), 'D-1380, INF-137: the Unterorte\'s «Etiketten drucken …» offers the label templates before the shipped formats, and the count says what the print rules hold');
$parts = (new StockPage())->parts();
// F21 (BAU-1) replaces D-1092 «the tree under the navigation»: nothing stands beside the navigation any more.
$pruefe($parts['side'] === '' && ! str_contains($parts['main'], 'data-taxmod-pick='), 'F21: no tree under the navigation, the opened place alone');
$framed = LogisticsShell::wrap(StockPage::PAGE, $parts['main'], $parts['side']);
$pruefe(! str_contains($framed, 'class="taxmod-shell has-side"') && ! str_contains($framed, 'class="taxmod-shell-side"'), 'F21: in the frame no second box in the navigation column');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'lagerorte', 'ort' => $schrank];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'data-taxmod-stock-lot="' . $posten . ':' . $kiste . ':' . rtrim(rtrim(number_format($menge, 3, '.', ''), '0'), '.') . ':' . $bc . '"') && str_contains($html, '__Schublade 2 › __Kiste') && str_contains($html, 'BC547C'), 'Lagerorte: what lies at the place and below it, each row draggable onto a place');
// His question 2026-11-08: «müsste dann nicht eigentlich der Bestand angezeigt werden, anstatt das Material?»
// D-1682: the lot stands under Stammdaten › Material, so from the Platzbestand both links open that area's tab (↗).
$lotLink = '~<a href="' . preg_quote(esc_url(StockPage::lotUrl($bc, $posten)), '~') . '"[^>]*>';
$pruefe(preg_match($lotLink . '#' . $posten . '\b.*?</a></td><td>' . substr($lotLink, 1) . 'BC547C~', $html) === 1, 'Platzbestand: each row starts with its lot, and lot and material both lead to that lot in the material\'s Bestand');
$pruefe(! has_filter('taxmod_label_button') || str_contains($html, 'value="P-' . $posten . '"'), 'Platzbestand: each lot has its own «Etikett drucken» (his word 2026-11-08: «das Drucken pro Posten»)');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $bc, 'view' => 'bestand'];
$bestandHtml = (new StockPage())->render();
$pruefe(str_contains($bestandHtml, 'id="taxmod-stock-lot-' . $posten . '"'), 'the material\'s Bestand marks each lot\'s line, so the link lands on it');
// Stefan 09.12. replaces his wish of 2026-11-08: «Link zum Material brauchen wir nicht, weil wir im Material uns befinden … warum nochmal
// auflisten?» — the lot's line does not repeat the material of the page; the purchase follows the lot, before the place.
$pruefe(preg_match('~>#' . $posten . '</td><td>(?!BC547C)~', $bestandHtml) === 1 && preg_match('~<th[^>]*>Posten.*?<th[^>]*>Bestellposition.*?<th[^>]*>Ort~s', $bestandHtml) === 1, 'the material\'s Bestand does not repeat the material; «Bestellposition» stands between «Posten» and «Ort» (his word 2026-12-09)');
// D-1230, his word «drucken knopf durch icon drucker … umbuchen zwei gegenläufige pfeile … ein icon für ausbuchen».
if (defined(Taxmod\WordPress\Admin\ListPage::class . '::ICON_TRANSFER')) {
    $pruefe(str_contains($bestandHtml, 'dashicons-leftright') && str_contains($bestandHtml, 'dashicons-migrate') && (str_contains($bestandHtml, '<span class="screen-reader-text">Ausbuchen</span>') || str_contains($bestandHtml, 'aria-label="Ausbuchen"')), 'D-1230: Umbuchen and Ausbuchen of a lot are drawn as their icons, the word kept for the screen reader');
}

// D-1146, his choice «Ja, so bauen»: the manufacturing module books a build's consumption from the box, and takes it back.
add_filter(TaxmodStock\WordPress\Plugin::BOOK_BUILD, [TaxmodStock\WordPress\Plugin::class, 'bookBuild'], 10, 2);
$auftrag = (int) ($b['pj'] ?? 0);
$vorher  = (new StockService())->ledger()->stockOf($bc);
$vorgang = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BUILD, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$bc => 1], 'title' => 'Fertigung Testkarte', 'date' => '2026-11-04']);
$s       = new StockService();
$pruefe(is_int($vorgang) && $s->ledger()->stockOf($bc) === $vorher - 1.0 && (int) $s->table('transaction')->first($vorgang, $s->structure()->field('transaction_reference')) === $auftrag, 'a build takes one piece from the box, one Vorgang «Verbrauch» naming the order' . ($vorgang instanceof WP_Error ? ': ' . $vorgang->get_error_message() : ''));
$zurueck = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BUILD, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$bc => -1], 'title' => 'Fertigung Testkarte zurück', 'date' => '2026-11-04']);
$s       = new StockService();
$pruefe(is_int($zurueck) && $s->ledger()->stockOf($bc) === $vorher && ($s->presentIn($schrank)[$bc] ?? 0.0) === $menge, 'giving it back puts it into the box again' . ($zurueck instanceof WP_Error ? ': ' . $zurueck->get_error_message() : ''));
$zuviel  = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BUILD, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$bc => $menge + 5], 'title' => 'zu viel', 'date' => '2026-11-04']);
$pruefe($zuviel instanceof WP_Error && $zuviel->get_error_code() === 'taxmod_stock_not_enough_for_build' && (new StockService())->ledger()->stockOf($bc) === $vorher, 'more than lies in the box is refused, nothing booked');
$mehr    = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BUILD, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$bc => -1], 'title' => 'nichts entnommen', 'date' => '2026-11-04']);
$pruefe($mehr instanceof WP_Error && $mehr->get_error_code() === 'taxmod_stock_not_taken_for_build', 'giving back more than the order took is refused');
// D-1146, his choice «Pickliste am Bildschirm + Druck, abgehakte Zeilen ins Gebinde umbuchen»: read where it lies free, move it in.
add_filter(TaxmodStock\WordPress\Plugin::PLACES_OF, [TaxmodStock\WordPress\Plugin::class, 'placesOf'], 10, 2);
add_filter(TaxmodStock\WordPress\Plugin::BOOK_PICK, [TaxmodStock\WordPress\Plugin::class, 'bookPick'], 10, 2);
$frei   = apply_filters(TaxmodStock\WordPress\Plugin::PLACES_OF, null, ['things' => [$r['t1'], $bc], 'except' => $schrank]);
$von    = is_array($frei) ? (int) array_key_first($frei[$r['t1']] ?? []) : 0;
$pruefe(is_array($frei) && $von > 0 && ! isset($frei[$bc][$kiste]) && ! in_array($von, (new StockService())->locationTree()->withAllBelow($schrank), true), 'the pick list reads where a part lies free, never inside the box');
$pick   = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_PICK, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [['thing' => $r['t1'], 'from' => $von, 'qty' => 1]], 'title' => 'Pickliste Testkarte', 'date' => '2026-11-04']);
$s      = new StockService();
$pruefe(is_int($pick) && ($s->presentIn($schrank)[$r['t1']] ?? 0.0) === 1.0 && (int) $s->table('transaction')->first($pick, $s->structure()->field('transaction_kind')) === $s->structure()->value('kind_transfer') && (int) $s->table('transaction')->first($pick, $s->structure()->field('transaction_reference')) === $auftrag, 'a ticked line moves into the box as an Umbuchung naming the order' . ($pick instanceof WP_Error ? ': ' . $pick->get_error_message() : ''));
$pick   = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_PICK, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [['thing' => $r['t1'], 'from' => $von, 'qty' => 999]], 'title' => 'zu viel', 'date' => '2026-11-04']);
$pruefe($pick instanceof WP_Error && $pick->get_error_code() === 'taxmod_stock_not_enough_to_pick', 'more than lies free at the place is refused, nothing moved');
// «Aus Bestand zuweisen» (his wish 2026-11-13): the materials with free stock below a group, outside the box, with their stock.
add_filter(TaxmodStock\WordPress\Plugin::THINGS_IN_STOCK, [TaxmodStock\WordPress\Plugin::class, 'thingsInStock'], 10, 2);
$gruppe  = (int) ((new StockService())->nodesOf([$r['t1']])[$r['t1']] ?? 0);
$imLager = apply_filters(TaxmodStock\WordPress\Plugin::THINGS_IN_STOCK, null, ['group' => $gruppe, 'except' => $schrank]);
$freiT1  = array_sum(is_array($frei) ? ($frei[$r['t1']] ?? []) : []) - 1;
$pruefe(is_array($imLager) && isset($imLager[$r['t1']]) && abs($imLager[$r['t1']] - $freiT1) < 0.001 && $imLager === apply_filters(TaxmodStock\WordPress\Plugin::THINGS_IN_STOCK, null, ['node' => $gruppe, 'except' => $schrank]),
    'things_in_stock: a group names its materials with free stock outside the box, «node» the same' . (is_array($imLager) ? '' : ': ' . $imLager->get_error_message()));
// D-1539 (CD-7): several nodes in one call — node → thing → free pieces, each as asked one by one, the queries not growing with the nodes.
$oben    = (int) ((new StockService())->pickerTree()[$gruppe]['parent'] ?? 0);
$knoten  = array_values(array_filter([$gruppe, $oben]));
global $wpdb;
$vorher  = $wpdb->num_queries;
$einer   = apply_filters(TaxmodStock\WordPress\Plugin::THINGS_IN_STOCK, null, ['nodes' => [$gruppe], 'except' => $schrank]);
$fuerEin = $wpdb->num_queries - $vorher;
$vorher  = $wpdb->num_queries;
$alle    = apply_filters(TaxmodStock\WordPress\Plugin::THINGS_IN_STOCK, null, ['nodes' => $knoten, 'except' => $schrank]);
$fuerAll = $wpdb->num_queries - $vorher;
$pruefe(is_array($einer) && $einer === [$gruppe => $imLager] && is_array($alle) && ($alle[$gruppe] ?? null) === $imLager
    && (count($knoten) < 2 || isset($alle[$oben][$r['t1']])) && $fuerAll <= $fuerEin,
    "things_in_stock with 'nodes': node → thing → free pieces, the same as one node at a time, no more queries for more nodes ({$fuerEin}/{$fuerAll})");
$_GET = ['page' => StockPage::PAGE, 'tab' => 'lagerorte'];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'class="taxmod-card taxmod-stock-tree-overview"') && str_contains($html, 'taxmod-stock-drop-lot') && ! str_contains($html, 'taxmod-stock-move-place-'), 'F21: Lagerorte is the tree over the whole width, a lot dropped on a place asks for the Umbuchung; no structure actions here');

// D-1143: the finished board — a material created for it, brought into stock naming the order, cancelled again.
add_filter(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, [TaxmodStock\WordPress\Plugin::class, 'bookOutput'], 10, 2);
add_filter(TaxmodStock\WordPress\Plugin::CREATE_THING, [TaxmodStock\WordPress\Plugin::class, 'createThing'], 10, 2);
$gruppe  = (int) (\Taxmod\WordPress\ModelDoor::shared()->nodesOf([$bc])[$bc] ?? 0);
$platine = apply_filters(TaxmodStock\WordPress\Plugin::CREATE_THING, null, ['name' => 'Testkarte bestückt 0.7', 'group' => $gruppe]);
$pruefe(is_int($platine) && $platine > 0 && isset((new StockService())->tree()[$gruppe]), 'D-1143: a material for the finished board is created in a group of the things' . ($platine instanceof WP_Error ? ': ' . $platine->get_error_message() : ''));
$platine = is_int($platine) ? $platine : 0;
// D8 (D-1320), D-1331: a subgroup made in the Lager where the modeller can; ticked materials move into it and back, one act each.
if ((new StockService())->canCreateGroup()) {
    $andere = (new StockService())->createGroup($gruppe, '__Untergruppe');
    $pruefe($andere > 0 && isset((new StockService())->tree()[$andere]), 'D8: «+ Neue Untergruppe» stands in the tree below its group');
} else {
    $andere = (int) ((new StockService())->tree()[$gruppe]['parent'] ?? 0);
}
$hin    = (new StockService())->moveThingsToGroup([$platine], $andere);
$dort   = (int) (\Taxmod\WordPress\ModelDoor::shared()->nodesOf([$platine])[$platine] ?? 0);
(new StockService())->moveThingsToGroup([$platine], $gruppe);
$pruefe($andere > 0 && $dort === $andere && (int) (\Taxmod\WordPress\ModelDoor::shared()->nodesOf([$platine])[$platine] ?? 0) === $gruppe, 'D8: ticked materials move into another group and back, one act each');
$zugang  = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$platine => 2], 'title' => 'Fertigung Testkarte fertig', 'date' => '2026-11-04']);
$s       = new StockService();
$pruefe(is_int($zugang) && ($s->presentIn($schrank)[$platine] ?? 0.0) === 2.0 && (int) $s->table('transaction')->first($zugang, $s->structure()->field('transaction_reference')) === $auftrag && (int) $s->table('transaction')->first($zugang, $s->structure()->field('transaction_kind')) === $s->structure()->value('kind_receipt'), 'D-1143: two finished boards come in at the place, one Vorgang «Zugang» naming the order' . ($zugang instanceof WP_Error ? ': ' . $zugang->get_error_message() : ''));
$neuLos  = array_values(array_filter($s->table('lot')->ids(), static fn (int $l): bool => (int) $s->table('lot')->first($l, $s->structure()->field('lot_thing')) === $platine));
$pruefe($neuLos !== [] && (! $s->structure()->hasField('lot_condition') || (int) $s->table('lot')->first($neuLos[0], $s->structure()->field('lot_condition')) === $s->structure()->value('condition_untested')), 'D-1143: the finished board comes in untested');
$storno  = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$platine => -1], 'title' => 'Fertigung Testkarte Storno', 'date' => '2026-11-04']);
$pruefe(is_int($storno) && ((new StockService())->presentIn($schrank)[$platine] ?? 0.0) === 1.0, 'D-1143: a negative count takes one back from what this order brought in' . ($storno instanceof WP_Error ? ': ' . $storno->get_error_message() : ''));
$geprueft = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$platine => 1], 'title' => 'Fertigung geprüft', 'date' => '2026-11-05', 'tested' => true]);
$s        = new StockService();
$geprLos  = max(array_values(array_filter($s->table('lot')->ids(), static fn (int $l): bool => (int) $s->table('lot')->first($l, $s->structure()->field('lot_thing')) === $platine)) ?: [0]);
$pruefe(is_int($geprueft) && (! $s->structure()->hasField('lot_condition') || ! $s->structure()->hasValue('test_ok') || (int) $s->table('lot')->first($geprLos, $s->structure()->field('lot_condition')) === $s->structure()->value('test_ok')), 'D-1177: a board tested in the manufacturing comes in as «funktioniert»' . ($geprueft instanceof WP_Error ? ': ' . $geprueft->get_error_message() : ''));
$zuviel  = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, null, ['reference' => $auftrag + 1, 'place' => $schrank, 'lines' => [$platine => -1], 'title' => 'fremd', 'date' => '2026-11-04']);
$pruefe($zuviel instanceof WP_Error && $zuviel->get_error_code() === 'taxmod_stock_not_produced_for_order', 'D-1143: cancelling what another order brought in is refused');

// D-1168, his word «das ist dann ein verlust»: the goods of a resend leave as a consumption naming its Bezug, and come back with the Storno.
add_filter(TaxmodStock\WordPress\Plugin::LOSS_LOTS, [TaxmodStock\WordPress\Plugin::class, 'lossLots'], 10, 2);
add_filter(TaxmodStock\WordPress\Plugin::BOOK_LOSS, [TaxmodStock\WordPress\Plugin::class, 'bookLoss'], 10, 2);
add_filter(TaxmodStock\WordPress\Plugin::CANCEL_LOSS, [TaxmodStock\WordPress\Plugin::class, 'cancelLoss'], 10, 2);
$s       = new StockService();
$lose    = apply_filters(TaxmodStock\WordPress\Plugin::LOSS_LOTS, []);
$losLot  = (int) (array_values(array_filter(array_keys($lose), static fn (int $lot): bool => $s->ledger()->thingOf($lot) === $r['t1']))[0] ?? 0);
$pruefe($losLot > 0 && str_contains((string) $lose[$losLot], ' · '), 'a resend offers the lots with a rest, named by material, date and rest');
$pruefe(array_filter($lose, static fn (string $word): bool => str_contains($word, ' ·  · ')) === [] && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/StockService.php'), "(\$day === '' ? '' : ' · ' . \$day)"), 'Live-Check 57: a lot without a date leaves the date out, no empty «· ·»');
// Live-Check 50 (70–78 MB on eBay's «Versendet»): asked for the sale's materials, only their lots, read by id — not the whole book.
$ledger  = (new StockService())->ledger();
$sollLos = array_filter($lose, static fn (string $word, int $lot): bool => $ledger->thingOf($lot) === $r['t1'], ARRAY_FILTER_USE_BOTH);
$vorher  = $wpdb->num_queries;
$ganz    = (new StockService())->lotChoices();
$fuerAll = $wpdb->num_queries - $vorher;
$vorher  = $wpdb->num_queries;
$gezielt = apply_filters(TaxmodStock\WordPress\Plugin::LOSS_LOTS, [], ['things' => [$r['t1'], 0]]);
$fuerEin = $wpdb->num_queries - $vorher;
printf("       loss lots: whole book %d lots / %d queries, one material %d lots / %d queries\n", count($ganz), $fuerAll, count($gezielt), $fuerEin);
$pruefe($sollLos !== [] && $gezielt === $sollLos && apply_filters(TaxmodStock\WordPress\Plugin::LOSS_LOTS, [], ['things' => []]) === $lose,
    'Live-Check 50: «things» answers just the lots of those materials, the same words as the whole book; without it, the whole book');
$vorher  = $s->ledger()->stockOf($r['t1']);
$verlust = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_LOSS, null, ['sale' => $auftrag, 'lot' => $losLot, 'quantity' => '1', 'reason' => 'Verlust: Ersatzversand', 'date' => '2026-11-04', 'title' => 'Verlust Ersatzversand']);
$s       = new StockService();
$pruefe(is_int($verlust) && $s->ledger()->stockOf($r['t1']) === $vorher - 1.0
    && (int) $s->table('transaction')->first($verlust, $s->structure()->field('transaction_kind')) === $s->structure()->value('kind_consumption')
    && (int) $s->table('transaction')->first($verlust, $s->structure()->field('transaction_reference')) === $auftrag
    && (! $s->structure()->hasField('description') || (string) $s->table('transaction')->first($verlust, $s->structure()->field('description')) === 'Verlust: Ersatzversand'), 'the goods sent again leave as one Vorgang «Verbrauch» with the Bezug and the Grund «Verlust»' . ($verlust instanceof WP_Error ? ': ' . $verlust->get_error_message() : ''));
$storno  = is_int($verlust) ? apply_filters(TaxmodStock\WordPress\Plugin::CANCEL_LOSS, null, ['deal' => $verlust, 'who' => 'check']) : null;
$pruefe(is_int($storno) && (new StockService())->ledger()->stockOf($r['t1']) === $vorher, 'taking the resend back cancels the loss: the piece is in stock again' . ($storno instanceof WP_Error ? ': ' . $storno->get_error_message() : ''));
$davor   = (new StockService())->ledger()->stockOf($r['t1']);
$zuviel  = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_LOSS, null, ['sale' => $auftrag, 'lot' => $losLot, 'quantity' => '999', 'reason' => 'x', 'date' => '2026-11-04']);
$pruefe($zuviel instanceof WP_Error && (new StockService())->ledger()->stockOf($r['t1']) === $davor, 'a loss larger than the lot is refused, nothing booked');
$keinLot = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_LOSS, null, ['sale' => $auftrag, 'lot' => 0, 'quantity' => '1', 'reason' => 'x', 'date' => '2026-11-04']);
$pruefe($keinLot instanceof WP_Error, 'a loss without a lot is refused');


// D-1027 with D-1097/D-1098: a demand, a source and back, a position removed — the same before and after the switch.
$offen = static function (StockService $s): array {
    $orders = $s->table('order');

    return array_values(array_filter($orders->ids(), static fn (int $o): bool => $s->purchasing()->isDemand($o, $orders)));
};
(new StockService())->reorder([$r['t1'] => '2', $r['t2'] => '1'], null, '__Bedarf');
$s      = new StockService();
$bedarf = $offen($s)[0] ?? 0;
$pos    = array_map('intval', $s->table('order')->all($bedarf, $r['o_pos']));
$nachT1 = array_values(array_filter($pos, static fn (int $k): bool => $s->table('purchase')->first($k, $r['k_mod']) === (string) $r['t1']))[0] ?? 0;
$pruefe(count($pos) === 2 && $nachT1 > 0 && $s->table('purchase')->first($nachT1, $r['k_anz']) === '2', '«Nachbestellen» makes a demand with one purchase per thing');
(new StockService())->reorder([$r['t1'] => '3'], $bedarf, '');
$pruefe((new StockService())->table('purchase')->first($nachT1, $r['k_anz']) === '5' && count((new StockService())->table('order')->all($bedarf, $r['o_pos'])) === 2, 'the same thing again raises the quantity, no second position');
(new StockService())->sourcePosition($bedarf, $nachT1, null, 'Reichelt', '', null);
$s       = new StockService();
$entwurf = $s->purchasing()->draftOf('Reichelt', $s->table('order')) ?? 0;
$pruefe($entwurf > 0 && $s->table('order')->all($entwurf, $r['o_pos']) === [(string) $nachT1] && ! in_array((string) $nachT1, $s->table('order')->all($bedarf, $r['o_pos']), true), 'a source moves the position into the supplier\'s new draft, keeping its id (D-1098)');
$pruefe($s->table('purchase')->first($nachT1, $r['k_bedarf']) === (string) $bedarf && $s->table('purchase')->first($nachT1, $r['k_anz']) === '5', 'the position points back at its demand and keeps its values');
(new StockService())->unsourcePosition($entwurf, $nachT1);
$s = new StockService();
$pruefe(in_array((string) $nachT1, $s->table('order')->all($bedarf, $r['o_pos']), true) && $s->table('order')->all($entwurf, $r['o_pos']) === [] && $s->table('order')->first($entwurf, $r['o_stat']) === (string) $r['s_storn'], 'back into the demand; the emptied draft is cancelled');
// E34 (e2e 12.12.): a merchant typed into «oder Händler» wins over the firm the form preselected from the material's source.
$eineFirma = (int) (array_key_first(array_replace([], ...array_values((new StockService())->firms() ?: [[]]))) ?? 0);
if ($eineFirma > 0) {
    (new StockService())->sourcePosition($bedarf, $nachT1, $eineFirma, '__E34 Händler', '', null);
    $s      = new StockService();
    $getippt = $s->purchasing()->draftOf('__E34 Händler', $s->table('order')) ?? 0;
    $pruefe($getippt > 0 && $s->table('order')->all($getippt, $r['o_pos']) === [(string) $nachT1], 'the merchant typed in takes the position, not the preselected firm (E34)');
    (new StockService())->unsourcePosition($getippt, $nachT1);
}

// Stefan 30.12. (Bild «Vorschlag A/B»): the demand's stage bar counts positions only, each stage a link that shows its positions;
// the head's «Status» is the stage the demand stands in; the tab «Änderungen» lists its acts in words with «Rückgängig».
$_GET   = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $bedarf];
$stufen = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$_GET['stufe'] = 'bestellt';
$gefiltert = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$_GET   = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $bedarf, 'ansicht' => 'aenderungen'];
$verlauf = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$_GET   = [];
$pruefe(str_contains($stufen, 'stufe=angebot') && str_contains($stufen, 'stufe=bestellung') && str_contains($stufen, 'Alle') && ! str_contains($stufen, 'Angebot angefragt'),
    'Stefan 30.12.: the demand\'s stages are links over positions, «Alle» at the end, no shop count «Angebot angefragt»');
$pruefe(preg_match('/Stand: <strong>Offen<\/strong>|Status: <strong>Offen<\/strong>/u', $stufen) === 1 && ! str_contains($stufen, 'Entwurf</strong>'), 'the head shows the stage the demand stands in, not the stored «Entwurf»');
$pruefe(! str_contains($gefiltert, 'name="quantity[' . $nachT1 . ']"'), 'a stage without positions shows none of the open ones');
$pruefe(str_contains($stufen, 'ansicht=aenderungen') && (TaxmodStock\WordPress\Plugin::changesOfRecords()
        ? str_contains($verlauf, 'Position hinzugefügt') && str_contains($verlauf, 'name="action" value="taxmod_undo_act"') && str_contains($verlauf, 'name="act" value="')
        : str_contains($verlauf, 'neueren Taxonomy Modeller')),
    'the tab «Änderungen» lists what was added in words, each act with «Rückgängig» (the modeller\'s undo action)');
// Prüftor 30.12. (#892): a real undo from the tab — a position removed, its act taken back the way the button does, the position is back.
if (TaxmodStock\WordPress\Plugin::changesOfRecords()) {
    (new StockService())->reorder([$r['t2'] => '1'], $bedarf, '');
    $s       = new StockService();
    $vorher  = array_map('intval', $s->table('order')->all($bedarf, $r['o_pos']));
    $weg     = $vorher[count($vorher) - 1] ?? 0;
    $s->removePositions($bedarf, [$weg]);
    $akt     = (int) (Taxmod\WordPress\ModelDoor::actsOf([$bedarf], 1)[0]['act'] ?? 0);
    $_GET    = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $bedarf, 'ansicht' => 'aenderungen'];
    $knopf   = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET    = [];
    $pruefe($akt > 0 && str_contains($knopf, 'Position entfernt') && str_contains($knopf, 'name="act" value="' . $akt . '"'), 'the removal is the newest change, in words, with «Rückgängig» for its act');
    $zurueck = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => $akt]], 'brief' => true]);
    $s       = new StockService();
    $_GET    = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $bedarf, 'ansicht' => 'aenderungen'];
    $danach  = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET    = [];
    $pruefe(! is_wp_error($zurueck) && in_array((string) $weg, $s->table('order')->all($bedarf, $r['o_pos']), true) && ! str_contains($danach, 'name="act" value="' . $akt . '"'),
        'undone, the position is back in the demand and its row offers no second «Rückgängig»' . (is_wp_error($zurueck) ? ': ' . $zurueck->get_error_message() : ''));
    $ich = get_current_user_id();
    wp_set_current_user(0);
    $_GET    = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $bedarf, 'ansicht' => 'aenderungen'];
    $fremd   = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET    = [];
    wp_set_current_user($ich);
    $pruefe(! str_contains($fremd, 'name="action" value="taxmod_undo_act"'), 'without the right to configure the tab offers no «Rückgängig»');
}

// F59 rest (coordinator 22.12.): «Angehakte einlagern …» with a ticked order item without a material books the others and names the
// one left out; with only such items ticked it is refused, naming them — the real handler, its redirect caught.
if ($kind !== 'composition') {
    $f59 = wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'create_record', 'ref' => 'pm', 'node' => (string) $r['pur'], 'values' => [(string) $r['label'] => '__F59 mit', (string) $r['k_mod'] => (string) $bc, (string) $r['k_anz'] => '1']],
        ['op' => 'create_record', 'ref' => 'pn', 'node' => (string) $r['pur'], 'values' => [(string) $r['label'] => '__F59 ohne', (string) $r['k_anz'] => '1']],
        ['op' => 'create_record', 'ref' => 'po', 'node' => (string) $r['ord'], 'values' => [(string) $r['label'] => '__F59', (string) $r['o_pos'] => ['values' => ['@pm', '@pn']]]],
    ]]);
    [$f59m, $f59n, $f59o] = [(int) ($f59['refs']['pm'] ?? 0), (int) ($f59['refs']['pn'] ?? 0), (int) ($f59['refs']['po'] ?? 0)];
    update_option(StockService::RECEIPT_INBOUND, $r['platz'], false);
    $sammel = static function (array $ticked) use ($f59m, $f59n, $f59o, $bc): array {
        delete_transient(StockPage::NOTICE . get_current_user_id());
        $_POST = $_REQUEST = ['action' => StockPage::ACTION, '_wpnonce' => wp_create_nonce(StockPage::ACTION), 'booking' => 'wareneingang', 'multi' => '1', 'stage' => 'arrived',
            'purchases' => array_map('strval', $ticked), 'order_of' => [$f59m => (string) $f59o, $f59n => (string) $f59o],
            'thing' => [$f59m => (string) $bc, $f59n => ''], 'model' => [$f59m => (string) $bc, $f59n => ''], 'quantity' => [$f59m => '1', $f59n => '1']];
        $weg = static function (string $to): never {
            throw new RuntimeException('F59 redirect ' . $to);
        };
        add_filter('wp_redirect', $weg, 1);

        try {
            (new StockPage())->handle();
        } catch (RuntimeException $redirect) {
            if (! str_starts_with($redirect->getMessage(), 'F59 redirect ')) {
                throw $redirect;
            }
        }

        remove_filter('wp_redirect', $weg, 1);
        $_POST = $_REQUEST = [];
        $said = get_transient(StockPage::NOTICE . get_current_user_id());

        return is_array($said) ? $said : ['type' => '', 'text' => ''];
    };
    $nur = $sammel([$f59n]);
    $pruefe($f59o > 0 && $nur['type'] === 'error' && str_contains((string) $nur['text'], '#' . $f59n) && (new StockService())->receivedAmong([$f59m, $f59n]) === [],
        'F59: only an order item without a material ticked — refused, naming it, nothing booked (' . $nur['text'] . ')');
    $beide   = $sammel([$f59m, $f59n]);
    $gebucht = (new StockService())->receivedAmong([$f59m, $f59n]);
    $pruefe($beide['type'] === 'warning' && str_contains((string) $beide['text'], 'Ohne Material ausgelassen: #' . $f59n) && isset($gebucht[$f59m]) && ! isset($gebucht[$f59n]),
        'F59: both ticked — the one with a material is put away, the other left out and named (' . $beide['text'] . ')');

    // Prüftor 22.12. (Lager #678, Stefan «popup mit fehlerprotokoll»): a ticked row whose price waits for «Preis stimmt» is left out like
    // F59 and named in the notice and the error log, the rest goes in; that row ticked alone is refused, nothing booked.
    $sp       = (new StockService())->structure();
    $datum    = static fn (string $day): array => $sp->hasField('order_date') ? [(string) $sp->field('order_date') => $day] : [];
    $preis    = static fn (string $euro): array => [(string) $r['k_preis'] => ['neu' => ['4234' => $euro]]];
    $pp       = wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'create_record', 'ref' => 'pa', 'node' => (string) $r['pur'], 'values' => [(string) $r['label'] => '__Preis alt', (string) $r['k_mod'] => (string) $bc, (string) $r['k_anz'] => '1'] + $preis('1')],
        ['op' => 'create_record', 'ref' => 'oa', 'node' => (string) $r['ord'], 'values' => [(string) $r['label'] => '__Preis alt', (string) $r['o_pos'] => ['values' => ['@pa']]] + $datum('2026-12-01')],
        ['op' => 'create_record', 'ref' => 'pw', 'node' => (string) $r['pur'], 'values' => [(string) $r['label'] => '__Preis gewarnt', (string) $r['k_mod'] => (string) $bc, (string) $r['k_anz'] => '1'] + $preis('100000')],
        ['op' => 'create_record', 'ref' => 'pf', 'node' => (string) $r['pur'], 'values' => [(string) $r['label'] => '__Preis frei', (string) $r['k_mod'] => (string) $bc, (string) $r['k_anz'] => '1']],
        ['op' => 'create_record', 'ref' => 'ow', 'node' => (string) $r['ord'], 'values' => [(string) $r['label'] => '__Preis neu', (string) $r['o_pos'] => ['values' => ['@pw', '@pf']]] + $datum('2026-12-20')],
    ]]);
    [$pw, $pf, $ow] = [(int) ($pp['refs']['pw'] ?? 0), (int) ($pp['refs']['pf'] ?? 0), (int) ($pp['refs']['ow'] ?? 0)];
    update_option(StockService::RECEIPT_INBOUND, $r['platz'], false);
    $preisSammel = static function (array $ticked, array $more = []) use ($pw, $pf, $ow, $bc): array {
        delete_transient(StockPage::NOTICE . get_current_user_id());
        delete_transient(StockPage::NOTICE . 'report_' . get_current_user_id());
        $_POST = $_REQUEST = ['action' => StockPage::ACTION, '_wpnonce' => wp_create_nonce(StockPage::ACTION), 'booking' => 'wareneingang', 'multi' => '1', 'stage' => 'arrived',
            'purchases' => array_map('strval', $ticked), 'order_of' => [$pw => (string) $ow, $pf => (string) $ow],
            'thing' => [$pw => (string) $bc, $pf => (string) $bc], 'model' => [$pw => (string) $bc, $pf => (string) $bc], 'quantity' => [$pw => '1', $pf => '1']] + $more;
        $weg = static function (string $to): never {
            throw new RuntimeException('price redirect ' . $to);
        };
        add_filter('wp_redirect', $weg, 1);

        try {
            (new StockPage())->handle();
        } catch (RuntimeException $redirect) {
            if (! str_starts_with($redirect->getMessage(), 'price redirect ')) {
                throw $redirect;
            }
        }

        remove_filter('wp_redirect', $weg, 1);
        $_POST = $_REQUEST = [];
        $said   = get_transient(StockPage::NOTICE . get_current_user_id());
        $report = get_transient(StockPage::NOTICE . 'report_' . get_current_user_id());

        return [is_array($said) ? $said : ['type' => '', 'text' => ''], is_array($report) ? $report : ['rows' => []]];
    };
    $gewarnt = array_keys((new \TaxmodStock\WordPress\InboundService())->priceWarnings([$pw, $pf]));
    $pruefe($gewarnt === [$pw], 'price check: only the order item far above the last price is warned of (' . implode(', ', $gewarnt) . ')');
    [$allein, $alleinLog] = $preisSammel([$pw]);
    $pruefe($ow > 0 && $allein['type'] === 'error' && str_contains((string) $allein['text'], '#' . $pw) && (new StockService())->receivedAmong([$pw, $pf]) === []
        && array_column((array) $alleinLog['rows'], 'label') !== [] && str_contains((string) ((array) $alleinLog['rows'])[0]['label'], '#' . $pw),
        'price check: the warned order item ticked alone — refused, nothing booked, named in the error log (' . $allein['text'] . ')');
    // Stefan 24.12. «abbruch möglichkeit alles nicht buchen»: with «Alles oder nichts» ticked, the warned row stops both.
    [$ganz, $ganzLog] = $preisSammel([$pw, $pf], ['all_or_nothing' => '1']);
    $pruefe($ganz['type'] === 'error' && (new StockService())->receivedAmong([$pw, $pf]) === [] && count((array) $ganzLog['rows']) === 1
        && str_contains((string) ((array) $ganzLog['rows'])[0]['label'], '#' . $pw) && str_contains((string) ($ganzLog['summary'] ?? ''), '0 von 2'),
        'all or nothing: the warned row stops the whole put-away — nothing booked, the log names it (' . $ganz['text'] . ' | ' . (string) ($ganzLog['summary'] ?? '') . ')');
    [$zwei, $zweiLog] = $preisSammel([$pw, $pf]);
    $drin = (new StockService())->receivedAmong([$pw, $pf]);
    $zeilen = (array) $zweiLog['rows'];
    $pruefe($zwei['type'] === 'warning' && str_contains((string) $zwei['text'], 'Wegen Preisprüfung ausgelassen: #' . $pw) && isset($drin[$pf]) && ! isset($drin[$pw])
        && count($zeilen) === 1 && str_contains((string) $zeilen[0]['label'], '#' . $pw) && str_contains((string) $zeilen[0]['url'], '#taxmod-stock-purchase-' . $pw)
        && str_contains((string) ($zweiLog['summary'] ?? ''), '1 von 2'),
        'price check: both ticked — the other is put away, the warned one left out, named in the notice and the error log (' . $zwei['text'] . ' | ' . (string) ($zweiLog['summary'] ?? '') . ')');
    delete_option(StockService::RECEIPT_INBOUND);
}

// D-1317: on an order's event, a material without a picture takes its purchase's picture, as a reference, once.
$picSetup = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'pk', 'node' => (string) $r['pur'], 'values' => [(string) $r['k_mod'] => (string) $bc, (string) $r['bilder'] => ['values' => ['media:424242']]]],
    ['op' => 'create_record', 'ref' => 'po', 'node' => (string) $r['ord'], 'values' => [(string) $r['o_stat'] => (string) $r['s_best'], (string) $r['o_pos'] => ['values' => ['@pk']]]],
]]);
$picOrder  = is_array($picSetup) ? (int) ($picSetup['refs']['po'] ?? 0) : 0;
$picBefore = (new StockService())->picturesOf([$bc])[$bc]['pictures'];
\Taxmod\Core\Event\SharedListeners::dispatcher()->dispatch(new \Taxmod\Core\Event\OrderReported($picOrder, 'shipped', '2026-11-13', 'mail', 'x2'));
// The order's lines as parts (composition) take no refs in one act; the aggregation run proves it.
if ($kind !== 'composition') {
    $pruefe($picOrder > 0 && ! in_array('media:424242', $picBefore, true) && in_array('media:424242', (new StockService())->picturesOf([$bc])[$bc]['pictures'], true), 'D-1317: on the order\'s event the material without a picture takes its purchase\'s, as media:<id>');
}

// D-1328 (D9): the filters for the manufacturing module answer; without the connector fields no proposals, a cut without lot is refused.
$cutAnswer  = apply_filters('taxmod_stock_cut_sources', null, ['things' => [$bc => 2], 'except' => 0]);
$cutRefused = apply_filters('taxmod_stock_book_cut', null, ['reference' => 1, 'into' => $r['lager'], 'cuts' => [['from' => 999999999, 'thing' => $bc, 'pieces' => 1]], 'date' => '2026-11-13']);
$pruefe($cutAnswer === [] && $cutRefused instanceof WP_Error, 'D9: cut_sources answers none without connector fields, book_cut refuses a cut without lot (D-1328)');

// D-1596: «Zerlegen» is offered only for a strip; without the connector fields nothing is splittable and a split is refused.
$split = new StockService();
$pruefe($split->splittable([$bc]) === [], 'D-1596: without connector fields no material offers «Zerlegen»');

try {
    $split->splitStrips($split->ledger()->lotsOf($bc)[0] ?? 0, $r['lager'], [12, 12], 1, 0, '2026-11-29', 'Zerlegen');
    $pruefe(false, 'D-1596: a split without connector fields is refused');
} catch (StockError $e) {
    $pruefe(in_array($e->reason, ['nothing_to_book', 'cut_too_short', 'cut_not_possible'], true), 'D-1596: a split without connector fields is refused (' . $e->reason . ')');
}

// D-1597: after «Zerlegen» the labels of the lots it brought in are offered — those are the lots a Vorgang adds, read from its lines.
$st       = $split->structure();
$receipts = array_values(array_filter(array_map('intval', $split->table('transaction')->ids()), static fn (int $deal): bool => (int) $split->table('transaction')->first($deal, $st->field('transaction_kind')) === $st->value('kind_receipt')));
$brought  = $receipts === [] ? [] : $split->lotsBroughtInBy($receipts[0]);
$pruefe($brought !== [] && array_filter($brought, static fn (int $lot): bool => $split->ledger()->thingOf($lot) === null) === [], 'D-1597: a receipt names the lots it brought in, each a lot of the ledger');

// Stefan 16.11. «findet die nicht»: the picker finds a material in stock though the term names details it lacks.
$lmWord   = (new StockService())->recordLabels([$r['lm']])[$r['lm']] ?? '';
$pickHits = $lmWord === '' ? [] : (new StockService())->stockHits($lmWord . ' zzdetail zzmehr', 12);
$pruefe($lmWord !== '' && in_array($r['lm'], array_column($pickHits, 'id'), true), 'D-1387: the picker drops trailing words until a material in stock is found, stocked hits first');

// Stefan 2026-12-05 «habe 59 leisten anstatt eine zerstückelt»: «Zerlegen» proposes one strip, at most what the lot holds here.
$zerlegenSeite = new StockPage();
(new ReflectionProperty(StockPage::class, 'splittable'))->setValue($zerlegenSeite, [999001 => ['poles' => 40, 'rows' => 1, 'loss' => 1]]);
$zerlegen = (new ReflectionMethod(StockPage::class, 'splitDialog'))->invoke($zerlegenSeite, 999001, 999002, 999003, 59.0);
$pruefe((bool) preg_match('~name="strips"[^>]*value="1"~', $zerlegen) && (bool) preg_match('~name="strips"[^>]*max="59"~', $zerlegen),
    'Stefan 05.12.: «Zerlegen» proposes 1 strip, at most the 59 the lot holds');

// D-1398: pieces in the picker only for a strip counted in pins; any other material opens no strips.
$pruefe((new StockService())->stripsToOpen($r['lm'], [$r['lager']], 10, 6) === [], 'D-1398: a material not counted in pins opens no strips in the picker');

// D-1396: a lot whose material names no revision shows no test steps, and the read does not fail.
$pruefe((new StockService())->testStepsOf([$lot, 999999999]) === [], 'D-1396: test steps only where the material names a revision with steps');

// Performance (Fertigung 16.11.): the read filters share one service per request; a write filter starts it afresh.
$readingOf = static fn () => (new ReflectionProperty(\TaxmodStock\WordPress\Plugin::class, 'reading'))->getValue();
apply_filters('taxmod_stock_project_boxes', null, []);
$firstRead = $readingOf();
apply_filters('taxmod_stock_loss_lots', null);
apply_filters('taxmod_stock_cut_sources', null, ['things' => [$bc => 2], 'except' => 0]);
$sharedRead = $firstRead !== null && $readingOf() === $firstRead;
apply_filters('taxmod_stock_book_cut', null, ['reference' => 1, 'into' => $r['lager'], 'cuts' => [['from' => 999999999, 'thing' => $bc, 'pieces' => 1]], 'date' => '2026-11-13']);
$pruefe($sharedRead && $readingOf() === null, 'read filters share one StockService per request; a write filter forgets it');

// D-1038 (E1): the inbox's event sets the order status forward, once; a closed order keeps its status.
$evOrder = (int) (wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_record', 'ref' => 'evo', 'node' => (string) $r['ord'], 'values' => [(string) $r['o_stat'] => (string) $r['s_best']]]]])['refs']['evo'] ?? 0);
\Taxmod\Core\Event\SharedListeners::dispatcher()->dispatch(new \Taxmod\Core\Event\OrderReported($evOrder, 'shipped', '2026-11-12', 'mail', 'x1'));
$afterShipped = (new StockService())->table('order')->first($evOrder, $r['o_stat']);
\Taxmod\Core\Event\SharedListeners::dispatcher()->dispatch(new \Taxmod\Core\Event\OrderReported($evOrder, 'shipped', '2026-11-12', 'mail', 'x1'));
\Taxmod\Core\Event\SharedListeners::dispatcher()->dispatch(new \Taxmod\Core\Event\OrderReported($evOrder, 'delivered', '2026-11-13', 'mail', 'x1'));
$afterDelivered = (new StockService())->table('order')->first($evOrder, $r['o_stat']);
\Taxmod\Core\Event\SharedListeners::dispatcher()->dispatch(new \Taxmod\Core\Event\OrderReported($evOrder, 'shipped', '2026-11-13', 'mail', 'x1'));
$pruefe($afterShipped === (string) $r['s_vers'] && $afterDelivered === (string) $r['s_zug'] && (new StockService())->table('order')->first($evOrder, $r['o_stat']) === (string) $r['s_zug'], 'E1: «versendet» then «zugestellt» set the order status, never back (D-1038)');
(new StockService())->removePosition($bedarf, $nachT1);
$s = new StockService();
$pruefe(count($s->table('order')->all($bedarf, $r['o_pos'])) === 1 && ! $s->table('purchase')->has($nachT1), 'a position removed leaves its demand and is gone');

// D-1130: «Nochmal bestellen» — the materials and quantities of the demand as a new one; the original stays.
$vorher = $offen(new StockService());
(new StockService())->reorderOrder($bedarf);
$s      = new StockService();
$neu    = array_values(array_diff($offen($s), $vorher))[0] ?? 0;
$pruefe($neu > 0 && $s->table('order')->first($neu, $r['label']) === '__Bedarf (nochmal)' && array_map(static fn (string $k): string => (string) $s->table('purchase')->first((int) $k, $r['k_mod']), $s->table('order')->all($neu, $r['o_pos'])) === [(string) $r['t2']] && count($s->table('order')->all($bedarf, $r['o_pos'])) === 1, '«Nochmal bestellen» makes a new demand with the same materials; the original keeps its position');

// D-1083 with D-1097: a second position joins the subject's open reservation.
(new StockService())->reserve($r['t2'], '', $bc, '1', null, '2026-11-02', 'Reservierung');
(new StockService())->reserve($r['t2'], '', $bc, '2', null, '2026-11-02', 'Reservierung');
$s     = new StockService();
$offenR = $s->reservations()->forSubject($r['t2']);
$pruefe($offenR !== null && count($s->table('transaction')->all($offenR, $r['v_pos'])) === 2 && ($s->reservations()->reservedByThing()[$bc] ?? 0.0) === 3.0, 'one reservation per subject, holding both positions');

// D-1692 (Einkauf ≤ 1 s, live 04.12. «Bedarf» 1.9 s / 140 MB, 05.12. still 1.2 s / 86 MB): a tab other than «Mindestbestand
// unterschritten» reads no node of the book or the Lager whole — the dates come from the orders' own fields, the list below
// minimum and its count stand on its own tab only.
$_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'nachbestellen'];
// Stefan 28.12.2026: the count stands in the list's own bar, no longer on a tab of the process bar.
$unterMin = preg_match('/(\d+) Eintr(?:ag|äge)\b/u', (new TaxmodStock\WordPress\Admin\PurchasePage())->render(), $mu) === 1 ? (int) $mu[1] : -1;
$_GET     = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf'];
$buchGanz = [];
$einkaufHorcher = static function (string $q) use (&$buchGanz): string {
    $book = array_map(static fn (string $k): int => (new StockService())->structure()->node($k), ['transaction', 'line', 'lot', 'lager']);

    if (preg_match('/SELECT id FROM \S*taxmod_node_records WHERE node_id = (\d+) AND relation_id = 0 ORDER BY id ASC/', $q, $m) === 1 && in_array((int) $m[1], $book, true)) {
        $buchGanz[] = (int) $m[1];
    }

    return $q;
};
add_filter('query', $einkaufHorcher);
$bedarfKalt = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
remove_filter('query', $einkaufHorcher);
$_GET = [];
// Stefan 28.12.2026 (PR-9, visible change): «Mindestbestand» left the bar for the menu; «Bedarf» still counts it nowhere.
$pruefe($buchGanz === [] && $unterMin >= 0 && ! str_contains($bedarfKalt, 'Mindestbestand unterschritten <span class="count">') && str_contains($bedarfKalt, '>Einkaufsliste'),
    'D-1692: «Bedarf» reads no node of the book or the Lager whole, «Mindestbestand» counts on its own tab only' . ($buchGanz === [] ? '' : ' (read whole: ' . implode(',', array_unique($buchGanz)) . ')'));

// D-1320, his word 2026-11-14 «von bedarf muss man doch auf bestellen und nicht auf nochmal bestellen»: a demand offers «Bestellen»,
// never «Nochmal bestellen»; the copy stays for what was ordered.
$_GET  = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf'];
$bedarfSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$_GET  = [];
// D-1500: «Bestellen» is the row's icon square; its word stands as the tooltip.
$pruefe(str_contains($bedarfSeite, 'title="Bestellen"') && ! str_contains($bedarfSeite, 'Nochmal bestellen') && ! str_contains((string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/PurchasePage.php'), "__('Übernehmen'"),
    'D-1320: a demand offers «Bestellen», no «Nochmal bestellen»; choosing a merchant reads «Bestellen bei …»');

// D-1183 for Einkauf, his word 2026-11-14 «ausserdem ist hier wieder die aufklapp logik»: no row opens; each links to a page
// of its own, which leads back into its tab.
$einkaufSeiten = [];
$einkaufOk     = true;

foreach (['bedarf', 'bestellen', 'bestellt', 'verworfen'] as $reiter) {
    $_GET  = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => $reiter];
    $liste = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $einkaufOk = $einkaufOk && ! str_contains($liste, 'data-source="stock-purchase"');
    // Nacht-Review 12.12.: the row's name is the one link (Link::to, D-1680) inside <strong>, no longer a hand-written <a> around it.
    preg_match_all('/<strong><a href="[^"]*(?:bedarf=|tab=' . $reiter . '&#038;order=)(\d+)">/', $liste, $treffer);
    $einkaufOk = $einkaufOk && count($treffer[1]) === substr_count($liste, 'name="selected[]"');

    foreach ($reiter === 'bedarf' ? [] : array_slice($treffer[1], 0, 1) as $id) {
        $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => $reiter, 'order' => $id];
        $einkaufSeiten[$reiter] = str_contains((new TaxmodStock\WordPress\Admin\PurchasePage())->render(), 'Zurück zu «');
    }
}

// D-1692 (Stefan 09.12. «2 zeilen brauche fast 3 sekunden beim bestellen», live 4.5–6 s / 138 MB): a draft's page reads
// neither the book nor the Lager whole — the sources of its positions and whether a purchase has a lot are asked for these alone.
$entwurfGanz   = [];
$entwurf       = 0;
$entwurfBedarf = 0;

// A draft of its own (Prüftor 09.12.): a demand for one thing, sourced at a supplier, taken back and dropped afterwards.
(new StockService())->reorder([$r['t1'] => '1'], null, '__D1692 Entwurf');
$entwurfSvc = new StockService();

foreach ($entwurfSvc->table('order')->ids() as $id) {
    // The newest demand is the one just made: record ids rise.
    if ($entwurfSvc->purchasing()->isDemand($id, $entwurfSvc->table('order'))) {
        $entwurfBedarf = max($entwurfBedarf, $id);
    }
}

$entwurfPos = $entwurfBedarf === 0 ? 0 : (int) ($entwurfSvc->table('order')->all($entwurfBedarf, $r['o_pos'])[0] ?? 0);

if ($entwurfPos > 0) {
    (new StockService())->sourcePosition($entwurfBedarf, $entwurfPos, null, '__D1692 Händler', '', null);
    $entwurfSvc = new StockService();
    $entwurf    = $entwurfSvc->purchasing()->draftOf('__D1692 Händler', $entwurfSvc->table('order')) ?? 0;
}

if ($entwurf > 0) {
    $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bestellen', 'order' => (string) $entwurf];
    $entwurfHorcher = static function (string $q) use (&$entwurfGanz): string {
        $book = array_map(static fn (string $k): int => (new StockService())->structure()->node($k), ['transaction', 'line', 'lot', 'lager']);

        if (preg_match('/SELECT id FROM \S*taxmod_node_records WHERE node_id = (\d+) AND relation_id = 0 ORDER BY id ASC/', $q, $w) === 1 && in_array((int) $w[1], $book, true)) {
            $entwurfGanz[] = (int) $w[1];
        }

        return $q;
    };
    add_filter('query', $entwurfHorcher);
    (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    remove_filter('query', $entwurfHorcher);
    $_GET = [];
}

if ($entwurf > 0) {
    (new StockService())->unsourcePosition($entwurf, $entwurfPos);
}

if ($entwurfBedarf > 0) {
    (new StockService())->discardOrder($entwurfBedarf);
}

$pruefe($entwurf > 0 && $entwurfGanz === [], 'D-1692: a draft\'s page reads neither the book nor the Lager whole'
    . ($entwurf === 0 ? ' (no draft in the data)' : ' (draft #' . $entwurf . ($entwurfGanz === [] ? '' : ', read whole: ' . implode(',', array_unique($entwurfGanz))) . ')'));

$_GET = [];
$pruefe($einkaufOk && ! in_array(false, $einkaufSeiten, true) && $einkaufSeiten !== [], 'D-1183: no row of «Einkauf» opens; each links to its own page, which leads back into its tab (' . implode(', ', array_keys($einkaufSeiten)) . ')');

// D-1320 ergänzt, his word 2026-11-14 «noch eine Position hinzufügen … einfach ein Material wählen»: a demand's page offers
// «Position hinzufügen» with the stock's material chooser, inside the form that sends it.
$einBedarf = 0;
$_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf'];

if (preg_match('/<strong><a href="[^"]*bedarf=(\d+)">/', (new TaxmodStock\WordPress\Admin\PurchasePage())->render(), $m) === 1) {
    $einBedarf = (int) $m[1];
}

$_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'bedarf' => (string) $einBedarf];
$bedarfsSeite = $einBedarf > 0 ? (new TaxmodStock\WordPress\Admin\PurchasePage())->render() : '';
$_GET = [];
// Earth r103: the page's form grew to 74 KB (mask «Neues Material») — a tempered regex over it ran out of JIT stack. The form that
// sends «add» is cut out by strpos, then its parts are found in order.
$addAt   = strpos($bedarfsSeite, 'name="op" value="add"');
$addFrom = $addAt === false ? false : strrpos(substr($bedarfsSeite, 0, $addAt), '<form');
$addTo   = $addAt === false ? false : strpos($bedarfsSeite, '</form>', $addAt);
$addForm = $addFrom === false || $addTo === false ? '' : substr($bedarfsSeite, $addFrom, $addTo - $addFrom);
$inOrder = static function (string $html, string ...$parts): bool {
    $at = 0;
    foreach ($parts as $part) {
        $at = strpos($html, $part, $at);
        if ($at === false) {
            return false;
        }
    }

    return true;
};
$pruefe($addForm !== '' && str_contains($addForm, 'Position hinzufügen') && $inOrder($addForm, 'name="thing"', 'name="quantity"'),
    'D-1320: a demand\'s page offers «Position hinzufügen»: material chooser and quantity inside the form that sends them');

// Stefan 04.12. (Bild, 0.64.319): the demand's page is reached in its tab, so the menu marks «Bedarf»; its positions stand in a table of fixed columns
// — since 09.12. («Filter fehlt») the standard list (Table::list, D-1500) with its column widths.
$_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf'];
$bedarfsListe = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$_GET = [];
$pruefe($einBedarf > 0 && preg_match('/<strong><a href="[^"]*tab=bedarf&#038;bedarf=' . $einBedarf . '">/', $bedarfsListe) === 1 && str_contains($bedarfsSeite, 'class="wp-list-table widefat fixed striped table-view-list taxmod-list"') && str_contains($bedarfsSeite, 'data-taxmod-width style="--taxmod-column-width:6em"'),
    'Stefan 04.12.: a demand opens in the tab «Bedarf», its positions in a table of fixed columns');
$pruefe(str_contains($bedarfsSeite, 'name="quantity[') && str_contains($bedarfsSeite, 'name="op" value="quantities"') && str_contains($bedarfsSeite, 'title="Mengen speichern"')
    && ! str_contains($bedarfsSeite, 'name="op" value="quantity"') && ! str_contains($bedarfsSeite, '>Bestellen bei …</button>')
    && (bool) preg_match('~<span class="taxmod-stock-row-actions taxmod-row-actions">(?:(?!</span></td>).)*title="Position entfernen"~s', $bedarfsSeite)
    && ! str_contains($bedarfsSeite, 'title="Bestellen bei …"'),
    'Stefan 04.12. 11:24 «speichern immer noch an der position ? doppelte löschbutton ?»: one «Speichern» in the bar (D-1308, D-1671); «Entfernen» stands with the row\'s acts (D-1668); D-1743: the shops are the columns, «Bestellungen erzeugen» replaces the row\'s «Bestellen bei …»');
if (preg_match('~name="quantity\[(\d+)\]"~', $bedarfsSeite, $mengeZeile) === 1) {
    (new StockService())->setPositionQuantities($einBedarf, [(int) $mengeZeile[1] => '3']);
    $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $einBedarf];
    $nachher = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET = [];
}

$pruefe(isset($nachher) && (bool) preg_match('~name="quantity\[' . ($mengeZeile[1] ?? 'x') . '\]"[^>]*value="3"~', $nachher), 'Stefan 04.12.: «Speichern» in the bar writes the quantities of the positions');
// Stefan 12.12.: the picture has a column of its own (empty without one, so the names align); no «Shop» over the shops' acts.
$pruefe(! str_contains($bedarfsSeite, 'taxmod-pictures-beside') && ! str_contains($bedarfsSeite, 'class="description">Shop</td>')
    && (! ListPage::showsImages() || str_contains($bedarfsSeite, '--taxmod-column-width:56px')), 'Stefan 12.12.: Bedarf — picture in its own column, no «Shop» label');

// His wish 2026-12-05 «so dass man sich entscheiden kann, wo man bestellt»: the offers side by side, cheapest total in euro
// first, with the quantity each supplier really sells (minimum, steps).
$vergleich = static fn (mixed $o, string $q, int $n): array => ['list' => [
    ['merchant' => '__Teuer', 'number' => 'T-1', 'price' => '0.50', 'currency' => 'EUR', 'min' => 1, 'stock' => 9],
    ['merchant' => '__Staffel', 'number' => 'S-1', 'price' => '0.05', 'currency' => 'EUR', 'min' => 10, 'mult' => 10, 'stock' => 99],
    ['merchant' => '__Ohne', 'number' => 'O-1', 'price' => '', 'currency' => '', 'stock' => 0],
    ['merchant' => '__Unbekannt', 'number' => 'U-1', 'price' => '0.60', 'currency' => 'EUR', 'stock' => null],
], 'errors' => []];
add_filter('taxmod_supplier_offers', $vergleich, 10, 3);
// Stefan 30.12.: the page opens without asking — «Suchen» asks.
$_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'angebote', 'order' => (string) $einBedarf, 'purchase' => $mengeZeile[1] ?? '0', 'suchen' => '1'];
$angeboteSeite = isset($mengeZeile[1]) ? (new TaxmodStock\WordPress\Admin\PurchasePage())->render() : '';
$_GET = [];
remove_filter('taxmod_supplier_offers', $vergleich, 10);
$pos = static fn (string $m): int => (int) strpos($angeboteSeite, $m);
$pruefe($angeboteSeite !== '' && $pos('__Staffel') < $pos('__Teuer') && $pos('__Teuer') < $pos('__Ohne') && str_contains($angeboteSeite, '>Bestellmenge</th>') && str_contains($angeboteSeite, '>Gesamt</th>'),
    'Stefan 05.12.: «Angebote» lists the suppliers cheapest total first (10 × 0.05 before 3 × 0.50), without price last, with «Bestellmenge» (Nacht-Review 12.12., was «Kaufmenge») and «Gesamt»');
$unbekAngebot = preg_match('~__Unbekannt</td>.*?</tr>~s', $angeboteSeite, $m) === 1 ? $m[0] : '';
$pruefe($unbekAngebot !== '' && $pos('__Teuer') < $pos('__Unbekannt') && $pos('__Unbekannt') < $pos('__Ohne') && (bool) preg_match('~<td[^>]*>—</td>~', $unbekAngebot) && ! preg_match('~<td[^>]*>0</td>~', $unbekAngebot),
    'e2e 18.12. (AliExpress): an offer without a stock figure counts as deliverable (#534) and shows «—», not «0»');
// Stefan 12.12. (card «Zuordnen, bleibt im Bedarf», #508, 0.64.397): the act of an offer is «Zuordnen», no longer «Bestellen bei …».
$pruefe(str_contains($angeboteSeite, 'button-primary taxmod-square" title="Zuordnen: in die Spalte __Staffel') && ! str_contains($angeboteSeite, '>Zuordnen: in die Spalte __Staffel'),
    'E44 (e2e 12.12.): the offer\'s act («Zuordnen», #508) is the row\'s blue square with its word as tooltip, no wide text button that cut the table off');
// Stefan 28.12. «mehrfach auswahl … nur eins pro lieferant»: each priced hit can be ticked, one button assigns the ticked; two of
// one supplier are refused before anything is written.
$pruefe(substr_count($angeboteSeite, 'data-taxmod-one-per="__staffel"') === 1 && str_contains($angeboteSeite, 'value="assignmany"') && str_contains($angeboteSeite, 'Angekreuzte zuordnen (einer je Lieferant)'),
    'Stefan 28.12.: the hits can be ticked, one button assigns the ticked, one per supplier');
try {
    (new StockService())->assignOffers($einBedarf, (int) ($mengeZeile[1] ?? 0), [['merchant' => '__Staffel', 'number' => 'S-1'], ['merchant' => '__Staffel', 'number' => 'S-2']]);
    $zweiJeShop = 'accepted';
} catch (TaxmodStock\Core\StockError $e) {
    $zweiJeShop = $e->reason;
}
$pruefe($zweiJeShop === 'one_per_supplier', 'Stefan 28.12.: two ticked hits of one supplier are refused (' . $zweiJeShop . ')');

// D-1377, Stefan 04.12. «check mal den rücksprung nach bedarf hinzufügen»: «Nachbestellen» carries where it was pressed; the dialog sends it along.
$zurueckZu = admin_url('admin.php?page=' . StockPage::PAGE . '&tab=material&thing=1');
$_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'neu', 'things' => (string) ($mengeZeile[1] ?? '1'), 'return' => rawurlencode($zurueckZu)];
$nachbestellen = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$_GET = [];
$pruefe(str_contains($nachbestellen, 'name="return" value="' . esc_attr(rawurlencode($zurueckZu)) . '"') && str_contains($nachbestellen, 'href="' . esc_url($zurueckZu) . '"'),
    'D-1377: the reorder dialog sends back where «Nachbestellen» was pressed, «Abbrechen» goes there');
$pruefe((bool) preg_match('~<a class="button taxmod-button" href="' . preg_quote(esc_url($zurueckZu), '~') . '" target="_self">Abbrechen</a>~', $nachbestellen),
    'D-1377 (Prüftor 04.12.): «Abbrechen» of the reorder dialog stays in this tab — no other tab, no ↗');

// D-1320 ergänzt, his words 2026-11-15 «den bedarf auf beendet setzen und nach nem monat geht er nach archiviert, in beiden
// könnte man ihn kopieren als neuen bedarf»: a demand passed on to suppliers stands under «Beendet» or «Archiviert», never
// under «Bedarf», with «Als neuen Bedarf kopieren»; reckoned, never stored.
$einkaufDienst = new StockService();
$klammern      = $einkaufDienst->purchasing()->brackets($einkaufDienst->table('purchase'));
$seiten        = [];

foreach (['bedarf', 'beendet', 'archiviert'] as $reiter) {
    $_GET            = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => $reiter];
    $seiten[$reiter] = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
}

$_GET          = [];
// Stefan 28.12.2026 (PR-9, visible change): «Beendet» and «Archiviert» left the bar; they are linked from «Abgeschlossen › Archiv»
// and keep their lists, under the one purchasing bar.
$uebergangOk   = str_contains($seiten['beendet'], '>Einkaufsliste') && str_contains($seiten['archiviert'], '>Einkaufsliste');
$uebergegangen = 0;

foreach ($einkaufDienst->table('order')->ids() as $id) {
    if (! $einkaufDienst->purchasing()->isDemand($id, $einkaufDienst->table('order'))) {
        continue;
    }

    $weg           = $einkaufDienst->purchasing()->hasPassedOn($id, $einkaufDienst->table('order'), $klammern);
    $uebergegangen += $weg ? 1 : 0;
    $zeile         = 'bedarf=' . $id . '">';
    $uebergangOk   = $uebergangOk && str_contains($seiten['bedarf'], $zeile) === ! $weg
        && (! $weg || ((str_contains($seiten['beendet'], $zeile) || str_contains($seiten['archiviert'], $zeile)) && str_contains($seiten['beendet'] . $seiten['archiviert'], 'Als neuen Bedarf kopieren')));
}

$pruefe($uebergangOk, 'D-1320: a demand passed on stands under «Beendet» or «Archiviert» with «Als neuen Bedarf kopieren», never under «Bedarf» (' . $uebergegangen . ' passed on)');

// D-1377, his word 2026-11-15 «nach ausbuchen des verbrauch sollte der zurück springen woher er kam»: every booking form carries
// where it was opened, an outside address never; Einbuchen without one keeps its old target. The field holds it encoded once,
// as the act decodes it once (Lager 0.64.254: decoded twice, a `taxmod_from` in it split into the address's own arguments).
$formStart = new ReflectionMethod(StockPage::class, 'formStart');
$zurueck   = admin_url('admin.php?page=' . StockPage::PAGE . '&tab=lagerorte&ort=1');
$formenOk  = true;

foreach (['verbrauch', 'umbuchen', 'postenumbuchen', 'sammelumbuchen', 'inventur', 'wareneingang', 'einlagern'] as $buchung) {
    $_GET     = ['return' => rawurlencode($zurueck)];
    $formenOk = $formenOk && str_contains($formStart->invoke(new StockPage(), $buchung), 'name="return" value="' . esc_attr(rawurlencode($zurueck)) . '"');
    $_GET     = ['return' => rawurlencode('https://example.org/')];
    $formenOk = $formenOk && ! str_contains($formStart->invoke(new StockPage(), $buchung), 'name="return"');
}

$_GET = [];
$pruefe($formenOk && ! str_contains($formStart->invoke(new StockPage(), 'wareneingang'), 'name="return"') && ! str_contains($formStart->invoke(new StockPage(), 'ort'), 'name="return"'),
    'D-1377: every booking form carries the page it was opened from, never an outside address; Einbuchen without one and non-bookings carry none');

// His wish 2026-11-11 «links aus logistik auf tax modeller … ablösung»: no page of the module links into the modeller's screens.
$hinaus = array_filter(array_map(static fn (string $f): string => str_contains((string) file_get_contents($f), 'taxmod_open_record') ? basename($f) : '', glob(__DIR__ . '/../../src/WordPress/Admin/*.php') ?: []));
$einKauf = (int) ((new StockService())->table('purchase')->ids()[0] ?? 0);
$_GET   = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'kauf' => (string) $einKauf];
$kauf   = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$_GET   = [];
$pruefe($hinaus === [] && str_contains($kauf, 'Bestellposition – ') && str_contains($kauf, 'taxmod-back'), 'no link leads into the modeller; a purchase opens in «Einkauf» with its editor and the way back' . ($hinaus === [] ? '' : ': ' . implode(', ', $hinaus)));
// Stefan 30.12.2026 («geht nicht wirklich dahin zurück, woher ich gekommen bin»): opened from an order's details, the way back
// leads there — also after a save, which keeps it in the address.
$vonDa  = TaxmodStock\WordPress\Admin\InboundPage::url(['tab' => 'arrived', 'order' => 4711]);
$_GET   = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'kauf' => (string) $einKauf];
$_SERVER['HTTP_REFERER'] = $vonDa;
$kaufZ  = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$_SERVER['HTTP_REFERER'] = TaxmodStock\WordPress\Admin\PurchasePage::url(['kauf' => (string) $einKauf]);
$kaufS  = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
unset($_SERVER['HTTP_REFERER']);
$_GET   = [];
$pruefe(str_contains($kaufZ, 'href="' . esc_url($vonDa) . '"') && preg_match('/kauf=' . $einKauf . '(&amp;|&#038;|&)return=[^"]*4711/', $kaufZ) === 1
    && ! str_contains($kaufS, 'href="' . esc_url($vonDa) . '"'),
    'Stefan 30.12.: an order item opened from the details under «Angekommen» leads back there, its save keeps the way back; from its own page none');


// D-1301: the manufacturing module reserves, reads and releases for its order in one call each.
$t1Ledger  = (new StockService())->ledger();
$t1Lot     = $t1Ledger->proposedLot($bc);
$t1Ort     = (int) array_key_first(array_filter($t1Ledger->placesOf($t1Lot), static fn (float $q, int $p): bool => $q >= 1.0 && $p > 0, ARRAY_FILTER_USE_BOTH));
// «Aus Bestand zuweisen» (his choice 2026-11-13): a row may name the bill-of-materials position it stands in for.
$posFeld   = $apply([$field('l_pos', (string) $r['vp'], '__Stücklistenposition', (string) ((new StockService())->nodesOf([$r['t1']])[$r['t1']] ?? 0), 'aggregation', '0..1')])['refs']['l_pos'] ?? 0;
$opt       = get_option('taxmod_stock_structure');
if (is_array($opt) && $posFeld > 0) {
    $opt['fields'] += ['line_position' => (int) $posFeld];
    update_option('taxmod_stock_structure', $opt);
}
$resAnswer = apply_filters('taxmod_stock_reserve', null, ['subject' => $auftrag, 'rows' => [['thing' => $bc, 'quantity' => 1, 'place' => $t1Ort], ['thing' => $r['t1'], 'quantity' => 1, 'position' => $r['t1']]], 'date' => '2026-11-13', 'title' => 'Reservierung Testkarte']);
$resOf     = apply_filters('taxmod_stock_reservations_of', null, ['subjects' => [$auftrag]]);
$posOf     = is_array($resOf) ? array_column($resOf[$auftrag] ?? [], 'position', 'thing') : [];
$pruefe(($posOf[$r['t1']] ?? null) === $r['t1'] && ($posOf[$bc] ?? null) === 0, 'a reservation row keeps the bill-of-materials position it stands in for; reservations_of gives it back, 0 without');
$resLines  = is_array($resOf) ? array_column($resOf[$auftrag] ?? [], 'line') : [];
$resPart   = apply_filters('taxmod_stock_release', null, ['subject' => $auftrag, 'lines' => array_slice($resLines, 0, 1)]);
$resAfter  = apply_filters('taxmod_stock_reservations_of', null, ['subjects' => [$auftrag]]);
$resAll    = apply_filters('taxmod_stock_release', null, ['subject' => $auftrag]);
$resEnd    = apply_filters('taxmod_stock_reservations_of', null, ['subjects' => [$auftrag]]);
$t1Pos     = array_values(array_filter(is_array($resOf) ? ($resOf[$auftrag] ?? []) : [], static fn (array $p): bool => $p['thing'] === $bc))[0] ?? [];
$pruefe(($t1Pos['lot'] ?? null) !== null && isset($t1Pos['places'][$t1Ort]), 'D-1301: a row naming a place reserves the lot lying there, which stays where it is');
$pruefe(($t1Pos['place'] ?? null) === $t1Ort && ($resOf[$auftrag] ?? [[]])[array_search($r['t1'], array_column($resOf[$auftrag] ?? [], 'thing'), true) ?: 0]['place'] === 0, 'F58: a reservation taken at a place names it; one taken without names none');
$pruefe(is_array($resAnswer) && count($resLines) === 2 && is_array($resPart) && count($resAfter[$auftrag] ?? []) === 1 && is_array($resAll) && ($resEnd[$auftrag] ?? null) === [], 'D-1301: reserve two positions in one call, release one, then the rest; reservations_of reads each step' . ($resAnswer instanceof WP_Error ? ': ' . $resAnswer->get_error_message() : ''));

// D-1387 (asked by the manufacturing 2026-11-15): a row reserved at a place keeps its position, and picking it into the
// order's box takes that very lot and redeems the reservation.
$rsS     = new StockService();
$rsOrt   = (int) array_key_first(array_filter($rsS->ledger()->placesOf($t1Lot), static fn (float $q, int $p): bool => $q >= 1.0 && $p > 0, ARRAY_FILTER_USE_BOTH));
$rsBox   = (int) (array_values(array_filter(array_keys($rsS->places()), static fn (int $p): bool => $p !== $rsOrt && $rsS->reservedPlaces()->reservingPlaceOf($p) === null))[0] ?? 0);
$rsRes   = apply_filters('taxmod_stock_reserve', null, ['subject' => $auftrag, 'rows' => [['thing' => $bc, 'quantity' => 1, 'place' => $rsOrt, 'position' => $r['t1']]], 'date' => '2026-11-15', 'title' => 'Reservierung Pickprobe']);
$rsVor   = apply_filters('taxmod_stock_reservations_of', null, ['subjects' => [$auftrag]]);
$rsLot   = (int) (($rsVor[$auftrag][0]['lot'] ?? 0));
$rsPick  = apply_filters('taxmod_stock_book_pick', null, ['reference' => $auftrag, 'place' => $rsBox, 'date' => '2026-11-15', 'lines' => [['thing' => $bc, 'from' => $rsOrt, 'qty' => 1]]]);
$rsNach  = apply_filters('taxmod_stock_reservations_of', null, ['subjects' => [$auftrag]]);
$pruefe(is_array($rsRes) && ($rsVor[$auftrag][0]['position'] ?? 0) === $r['t1'] && $rsLot > 0 && is_int($rsPick) && ($rsNach[$auftrag] ?? null) === []
    && (new StockService())->ledger()->restAt($rsLot, $rsBox) >= 1.0,
    'D-1387: a row reserved at a place keeps its position; picking it into the order\'s box moves that lot and redeems the reservation' . ($rsPick instanceof WP_Error ? ': ' . $rsPick->get_error_message() : ''));

// F58 (e2e 19.12.): 2 reserved at a place, 1 of them picked into the box — the reservation keeps 1 at that place, so the picked
// piece counts once, in the box.
$f58S    = new StockService();
$f58Lot  = 0;
$f58Ort  = 0;
foreach ($f58S->ledger()->lotsOf($bc) as $f58L) {
    foreach ($f58S->ledger()->placesOf($f58L) as $f58P => $f58Q) {
        if ($f58Q >= 2.0 && $f58P > 0 && $f58P !== $rsBox && $f58S->reservedPlaces()->reservingPlaceOf($f58P) === null && $f58Lot === 0) {
            [$f58Lot, $f58Ort] = [$f58L, $f58P];
        }
    }
}
$f58Res  = apply_filters('taxmod_stock_reserve', null, ['subject' => $auftrag, 'rows' => [['thing' => $bc, 'quantity' => 2, 'lot' => $f58Lot, 'place' => $f58Ort, 'position' => $r['t1']]], 'date' => '2026-12-19', 'title' => 'F58 Probe']);
$f58Pick = apply_filters('taxmod_stock_book_pick', null, ['reference' => $auftrag, 'place' => $rsBox, 'date' => '2026-12-19', 'lines' => [['thing' => $bc, 'from' => $f58Ort, 'qty' => 1]]]);
$f58Nach = array_values(apply_filters('taxmod_stock_reservations_of', null, ['subjects' => [$auftrag]])[$auftrag] ?? []);
$pruefe($f58Lot > 0 && is_array($f58Res) && is_int($f58Pick) && count($f58Nach) === 1 && abs((float) $f58Nach[0]['quantity'] - 1.0) < 1e-6 && $f58Nach[0]['place'] === $f58Ort && $f58Nach[0]['position'] === $r['t1'],
    'F58: 2 reserved at a place, 1 picked into the box — 1 stays reserved there, with its position' . ($f58Res instanceof WP_Error ? ': ' . $f58Res->get_error_message() : '') . ($f58Pick instanceof WP_Error ? ': ' . $f58Pick->get_error_message() : '') . ' ' . wp_json_encode($f58Nach));
// E45 (e2e): what an order reserved is free for that order — «Bestand hinzufügen» in the fitting finds it, any other asker does not.
$e45S    = new StockService();
$e45Fremd = array_sum($e45S->freeStockByPlace([$bc])[$bc] ?? []);
$e45Eigen = array_sum($e45S->freeStockByPlace([$bc], 0, 0, $auftrag)[$bc] ?? []);
$pruefe($f58Lot > 0 && abs($e45Eigen - $e45Fremd - 1.0) < 1e-6, "E45: the order's own reserved piece counts as free for it, not for others ({$e45Fremd} → {$e45Eigen})");
apply_filters('taxmod_stock_release', null, ['subject' => $auftrag]);

// D-1097, his word «eine Position gehört zu genau einem Kopf»: after every booking above, each line and each purchase has one head.
$s = new StockService();
foreach ([['line', 'transaction', $r['v_pos']], ['purchase', 'order', $r['o_pos']]] as [$teil, $kopf, $liste]) {
    $koepfe = [];

    foreach ($s->table($kopf)->ids() as $k) {
        foreach ($s->table($kopf)->all($k, $liste) as $p) {
            $koepfe[(int) $p][] = $k;
        }
    }

    $ohne = array_filter($s->table($teil)->ids(), static fn (int $p): bool => count($koepfe[$p] ?? []) !== 1);
    $pruefe($ohne === [] && array_diff(array_keys($koepfe), $s->table($teil)->ids()) === [], "every {$teil} stands in exactly one {$kopf}, and no {$kopf} lists a {$teil} that is gone");
}

// A structure pasted before 0.2.0 still reads: the old keys name the same ids.
$alt = $struktur;
$alt['nodes']['material'] = $alt['nodes']['lager'];
$alt['fields']['lot_material'] = $alt['fields']['lot_thing'];
$alt['fields']['material_ref_record'] = $alt['fields']['lager_thing'];
unset($alt['nodes']['lager'], $alt['fields']['lot_thing'], $alt['fields']['lager_thing']);
update_option(StockService::OPTION, $alt);
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material'];
$pruefe(! str_contains((new StockPage())->render(), 'notice-error') && (new StockService())->ledger()->stockOf($r['lm']) === 5.0, 'an old structure keeps working');
update_option(StockService::OPTION, $struktur);
// D-1181, his word «verschmilzt es solange die daten gleich sind»: two lots of the same data at one place stand as one line.
(new StockService())->bookInventory([new TaxmodStock\Core\InventoryRow($r['lm'], null, 'Zählung', '2', null, ''), new TaxmodStock\Core\InventoryRow($r['lm'], null, 'Zählung', '2', null, '')], '2026-11-05', 'Inventur');
$html = (string) (new StockPage())->listDetails(null, StockPage::DETAILS_MATERIAL, ['thing' => (string) $r['lm']]);
// D-1500: the date as the site writes it (ListPage::date).
$pruefe(preg_match_all('/<tr><td>' . preg_quote(esc_html(ListPage::date('2026-11-05')), '/') . '<\/td><td class="is-number">4<\/td><td class="is-number">—<\/td><td>Inventur/', $html) === 1 && str_contains($html, 'name="lots" value="'), 'D-1181: two lots of the same data at one place are one line with one «Umbuchen» for both');
preg_match('/name="lots" value="([0-9,]+)"><input type="hidden" name="from" value="(\d+)"/', $html, $paar);
(new StockService())->moveLots(array_map('intval', explode(',', $paar[1] ?? '')), (int) ($paar[2] ?? 0), $r['platz'], '3', '2026-11-05', 'Umbuchung');
$ledger = (new StockService())->ledger();
$pruefe(array_sum(array_map(static fn (string $l): float => $ledger->restAt((int) $l, $r['platz']), explode(',', $paar[1] ?? '0'))) === 3.0, 'D-1181: «Umbuchen» of that line moves from both lots, oldest first');

// D-1213: an Inventur taken back — one position, the lot stands at zero, the pair is hidden; a lot booked since is refused.
$zaehlung = (new StockService())->bookInventory([new TaxmodStock\Core\InventoryRow($r['lm'], null, 'Dublette', '7', null, ''), new TaxmodStock\Core\InventoryRow($r['lm'], null, 'Dublette', '1', null, '')], '2026-11-07', 'Inventur Dublette');
$s        = new StockService();
$inventur = max(array_filter($s->table('transaction')->ids(), static fn (int $d): bool => (string) $s->table('transaction')->first($d, $s->structure()->field('label')) === 'Inventur Dublette'));
[$zeile7, $zeile1] = array_map('intval', $s->table('transaction')->all($inventur, $s->structure()->field('transaction_lines')));
$vorher   = $s->ledger()->stockOf($r['lm']);
$s->cancelCount($inventur, $zeile7, '2026-11-07 10:00:00', 'Stefan');
$s        = new StockService();
$posten7  = (int) $s->table('line')->first($zeile7, $s->structure()->field('line_lot'));
$pruefe($s->ledger()->stockOf($r['lm']) === $vorher - 7.0 && $s->ledger()->restOf($posten7) === 0.0, 'D-1213: the Storno of one count position takes its 7 out, the lot stands at zero');
$pruefe(isset((new TaxmodStock\Core\Storno($s->structure()))->pairedLines($s->table('line'))[$zeile7]), 'D-1213: the count line and its Storno are a hidden pair');
$posten1  = (int) $s->table('line')->first($zeile1, $s->structure()->field('line_lot'));
$s->bookConsumption($r['lm'], $posten1, '1', Purpose::none(), '2026-11-07', 'Verbrauch Dublette');

try {
    (new StockService())->cancelCount($inventur, null, '2026-11-07 10:01:00', 'Stefan');
    $pruefe(false, 'D-1213: a lot consumed since the count keeps it');
} catch (StockError $e) {
    // W1-01: the refusal names the lot and the Folgebuchungen in the order to cancel them.
    $pruefe($e->reason === 'follow_up_bookings' && $e->followUps()['lot'] === $posten1 && count($e->followUps()['deals']) === 1, 'D-1213, W1-01: a lot consumed since the count keeps it, the lot and the consumption are named');
}

// D-1158: without sizes on the kinds of place nothing is said — the warning never stands in the way of a move.
$ohneMass = $ort('Passt-Regal', 0);
// D-1093, his word 2026-11-09 «wenn wir den löschen muss der gesamte bestand in den vater wechseln»: deleting a place moves what lies there up.
$alt     = $ort('__Alt', $r['lager']);
$altKind = $ort('__Alt-Kind', $alt);
$s       = new StockService();
$wo      = array_key_first(array_filter($s->ledger()->placesOf($posten), static fn (float $q): bool => $q > 0.0));
$s->moveLotsWhole([[$posten, (int) $wo]], $alt, '2026-11-09', 'vor dem Löschen');
$rest    = (new StockService())->ledger()->restAt($posten, $alt);
$_GET    = ['page' => StockPage::PAGE, 'tab' => 'lagerstruktur', 'ort' => (string) $alt];
$html    = (new StockPage())->render();
$pruefe(str_contains($html, 'value="ortloeschen-' . $alt . '"') && str_contains($html, '1 Posten wird nach') && str_contains($html, '1 Unterort hängt danach an'), 'D-1093: the bin of a place says first what goes where');
$zurueck = (new StockService())->deletePlace($alt, '2026-11-09', 'Lagerort gelöscht');
$s       = new StockService();
$pruefe($zurueck === $r['lager'] && ! $s->table('location')->has($alt) && $s->locationTree()->parentOf($altKind) === $r['lager'] && $rest > 0.0 && abs(($s->ledger()->placesOf($posten)[$alt] ?? 0.0)) < 1e-9,
    'D-1093: deleting a place books what lay there into its parent, hangs its places there and removes it in one act');
$pruefe(str_contains($s->locationTree()->pathOf($alt), 'gelöschter Ort #' . $alt), 'D-1093: a deleted place is named «gelöschter Ort #id» where old bookings still name it');
// His word 2026-11-09 «unterort mit löschen»: the places inside go too, what lay in any of them goes to the parent.
$baum  = $ort('__Baum', $r['lager']);
$ast   = $ort('__Ast', $baum);
$blatt = $ort('__Blatt', $ast);
(new StockService())->moveLotsWhole([[$posten, $r['lager']]], $blatt, '2026-11-09', 'in das Blatt');
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'lagerstruktur', 'ort' => (string) $baum];
$html  = (new StockPage())->render();
$pruefe(str_contains($html, 'name="below" value="1"') && str_contains($html, '2 Unterorte werden mitgelöscht'), 'D-1093: with places inside, the dialog offers both ways and says what each does');
$pruefe(preg_match('/taxmod-stock-copy-place-' . $baum . '.{0,600}?dashicons-' . preg_quote(ListPage::ICON_COPY, '/') . '/s', $html) === 1, 'D-1273: «Kopieren» of a place is the copy icon, the word its tooltip');
(new StockService())->deletePlace($baum, '2026-11-09', 'Lagerort gelöscht', true);
$s     = new StockService();
$pruefe(! $s->table('location')->has($baum) && ! $s->table('location')->has($ast) && ! $s->table('location')->has($blatt) && abs(($s->ledger()->placesOf($posten)[$r['lager']] ?? 0.0) - $rest) < 1e-9 && ! isset($s->ledger()->placesOf($posten)[$blatt]),
    'D-1093: «Unterorte mitlöschen» removes the whole branch, what lay deep inside lies in the parent');
$oben    = $ort('__Oben', 0);
(new StockService())->moveLotsWhole([[$posten, $r['lager']]], $oben, '2026-11-09', 'nach oben');
try {
    (new StockService())->deletePlace($oben, '2026-11-09', 'x');
    $pruefe(false, 'D-1093: a top place with stock is refused');
} catch (StockError $e) {
    $pruefe($e->reason === 'place_in_use' && (new StockService())->table('location')->has($oben), 'D-1093: a top place with stock is refused, nothing done');
}
(new StockService())->moveLotsWhole([[$posten, $oben]], (int) $wo, '2026-11-09', 'zurück');
$pruefe((new StockService())->misfits([$ort('Passt-Box', $ohneMass, true)], $ohneMass) === [] && (new StockService())->fitsNew(0, $ohneMass) === null, 'D-1158: places without a kind or sizes give no fit warning');

// His report 2026-11-09 «speichern knopf lager ansicht materil imme noch text nicht icon»: every save is the modeller's diskette.
$quelle = implode('', array_map('file_get_contents', glob(dirname(__DIR__, 2) . '/src/WordPress/Admin/*.php')));
$pruefe(preg_match("/get_submit_button\\([^)]*speichern/i", $quelle) === 0 && str_contains(StockPage::saveButton(), 'taxmod-save'), 'D-1275: every «Speichern» of the module is the save icon, the word its tooltip');

// His report 2026-11-09 «bestand ohne material ?»: a material without «Bezeichnung» is named by the start of its «Beschreibung».
$ohneName = (new StockService())->createThing('__ohne Namen', $r['teile']);
$st       = (new StockService())->structure();
$beschr   = $st->hasField('description') ? $st->field('description') : (int) (wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'add_field', 'ref' => 'b', 'node' => (string) $r['teile'], 'name' => '__Beschreibung', 'target' => 1175, 'kind' => 'composition', 'multiplicity' => '0..1']]])['refs']['b'] ?? 0);
wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $ohneName, 'values' => [(string) $st->field('label') => '', (string) $beschr => str_repeat('Laut AliExpress-Angebot: 100 Stück 0805 ', 3)]]]]);
$opt      = get_option('taxmod_stock_structure');
if (is_array($opt) && ! $st->hasField('description')) {
    $opt['fields']['description'] = $beschr;
    update_option('taxmod_stock_structure', $opt);
}
$genannt  = (new StockService())->recordLabels([$ohneName])[$ohneName] ?? '';
$pruefe(str_starts_with($genannt, 'Laut AliExpress-Angebot: 100 Stück') && str_ends_with($genannt, '…') && mb_strlen($genannt) <= 60, 'D-1279: a material without «Bezeichnung» is named by the start of its «Beschreibung»');

// His word 2026-11-09 «smd is eine eigenschaft»: the default label follows the Bauform, «SMD» for «0603», before the group's.
$bf    = $apply([
    ['op' => 'create_node', 'ref' => 'root', 'name' => '__Bauformen', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'smd', 'name' => '__SMD', 'parent' => '@root'],
    ['op' => 'create_node', 'ref' => 'f0603', 'name' => '__0603', 'parent' => '@smd'],
])['refs'] ?? [];
$bfFeld = (int) ($apply([['op' => 'add_field', 'ref' => 'f', 'node' => (string) $r['teile'], 'name' => '__Bauform', 'target' => (int) $bf['root'], 'kind' => 'aggregation', 'multiplicity' => '0..1']])['refs']['f'] ?? 0);
$apply([['op' => 'set_values', 'record' => (string) $r['t1'], 'values' => [(string) $bfFeld => (string) $bf['f0603']]]]);
$opt = get_option('taxmod_stock_structure');
if (is_array($opt)) {
    $opt['fields']['thing_form'] = $bfFeld;
    update_option('taxmod_stock_structure', $opt);
}
$pruefe((new StockService())->formRoot() === (int) $bf['root'], 'D-1284: the Bauform tree is found by «thing_form»');

// Live 2026-11-20, «Im Test» 6,1 s / 207 MB: the label of each lot's material asked the material's whole group for its Bauform —
// one read and one group in memory per group on the page. Now the Bauform of all rows comes in one read of just these records.
$gruppen = $apply([
    ['op' => 'create_node', 'ref' => 'a', 'name' => '__Gruppe A', 'parent' => (string) $r['teile']],
    ['op' => 'create_node', 'ref' => 'b', 'name' => '__Gruppe B', 'parent' => (string) $r['teile']],
    ['op' => 'create_node', 'ref' => 'c', 'name' => '__Gruppe C', 'parent' => (string) $r['teile']],
])['refs'] ?? [];
$inGruppe = [];
foreach (['a', 'b', 'c'] as $ast) {
    $inGruppe[$ast] = (new StockService())->createThing('__Teil in ' . $ast, (int) $gruppen[$ast]);
    $apply([['op' => 'set_values', 'record' => (string) $inGruppe[$ast], 'values' => [(string) $bfFeld => (string) $bf['f0603']]]]);
}
// The stock knows a material by its stock.
(new StockService())->bookInventory(array_map(static fn (int $thing): TaxmodStock\Core\InventoryRow => new TaxmodStock\Core\InventoryRow($thing, null, 'Bauform-Probe', '1', null, ''), array_values($inGruppe)), '2026-11-20', 'Bauform-Probe');
$lesungen = static function (array $things) use ($wpdb): array {
    $lager = new StockService();
    $lager->formTree();
    $lager->things();
    $vorher = $wpdb->num_queries;
    $lager->rememberForms($things);
    $eins   = $wpdb->num_queries - $vorher;
    $lager->rememberForms($things);

    return [$eins, $wpdb->num_queries - $vorher];
};
[$fuerEins, $gesamtEins] = $lesungen([$inGruppe['a']]);
[$fuerDrei, $gesamtDrei] = $lesungen(array_values($inGruppe));
$pruefe($fuerDrei === $fuerEins && $gesamtDrei === $fuerDrei && $gesamtEins === $fuerEins,
    "CD-7: the Bauform of materials from three groups costs the reads of one ({$fuerEins}/{$fuerDrei}), and asking again none more ({$gesamtDrei})");
// INF-137 (changes D-1284, PR-9): «Etiketten je Bauform» is gone with the old preselection; the print rules choose.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'etikettenvorlagen'];
$html = (new StockPage())->render();
$pruefe(! str_contains($html, 'Etikett nach Bauform') && ! str_contains($html, 'taxmod_stock_form_labels'), 'INF-137: there is no «Etiketten je Bauform» page any more');

// His report 2026-11-09 «findet kostanten aber nicht jst-xh stecker»: the search in the tree dialog finds materials too.
$pruefe(str_contains((string) file_get_contents(WP_PLUGIN_DIR . '/wp-taxonomy-modeler/assets/admin.js'), 'saetzeSuchen( dialog, this )')
    && str_contains((string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php'), "'Find material or group …'"), 'D-1285: the tree dialog\'s search field finds materials, not only groups');

// His wish 2026-11-09 «material nummern eingabe sollte auch möglich sein»: a number finds the material first, «0603» stays text.
$nr     = (new StockService())->searchThings('#' . $r['t1']);
$nrM    = (new StockService())->searchThings('M-' . $r['t1']);
$apply([['op' => 'set_values', 'record' => (string) $r['t1'], 'values' => [(string) (new StockService())->structure()->field('label') => '__Widerstand 0603']]]);
$text   = (new StockService())->searchThings('0603');
$pruefe(($nr[0]['id'] ?? 0) === $r['t1'] && str_ends_with((string) $nr[0]['node'], 'M-' . $r['t1']) && ($nrM[0]['id'] ?? 0) === $r['t1']
    && in_array($r['t1'], array_column($text, 'id'), true) && ! str_contains((string) ($text[0]['node'] ?? ''), 'M-'), 'D-1287: a number finds the material first, written as on the label; «0603» still finds by text');

// His report 2026-11-09 «preis pro stück wurde nicht umgerechnet auf 50 stück»: a pack corrected to pieces at the receipt keeps
// its total; «Preis je Stück» follows it, and so does the lot's value. «Einstandspreis» is computed live (D-1022), not written.
$st     = (new StockService())->structure();
$gesamt = $st->hasField('purchase_total_price') ? $st->field('purchase_total_price') : (int) ($apply([['op' => 'add_field', 'ref' => 'g', 'node' => (string) $r['pur'], 'name' => '__Preis gesamt', 'target' => 4232, 'kind' => 'composition', 'multiplicity' => '0..1']])['refs']['g'] ?? 0);
$opt    = get_option('taxmod_stock_structure');
if (is_array($opt) && ! $st->hasField('purchase_total_price')) {
    $opt['fields']['purchase_total_price'] = $gesamt;
    update_option('taxmod_stock_structure', $opt);
}
$kaufWerte = [(string) $r['label'] => 'Stiftleiste · Packung 50 St', (string) $r['k_offen'] => '0', (string) $r['k_mod'] => (string) $r['t1'], (string) $r['k_anz'] => $anzahlWert('1'),
    (string) $r['k_preis'] => ['neu' => ['4234' => '2.2']], (string) $r['k_ein'] => ['neu' => ['4234' => '2.2']], (string) $gesamt => ['neu' => ['4234' => '2.2']]];
$pack = $apply([['op' => 'create_record', 'ref' => 'k', 'node' => (string) $r['pur']], ['op' => 'set_values', 'record' => '@k', 'values' => $kaufWerte],
    ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['ord']], ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $r['label'] => 'Packung', (string) $r['o_pos'] => ['values' => ['@k']]]]])['refs']
    // «Positionen» as composition: the purchase is a part of its order.
    ?? $apply([['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['ord']], ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $r['label'] => 'Packung', (string) $r['o_pos'] => ['k1' => $kaufWerte]]]])['refs'] ?? [];
$pack['k'] ??= (int) ((new StockService())->table('order')->all((int) ($pack['b'] ?? 0), $r['o_pos'])[0] ?? 0);
(new StockService())->bookReceipt((int) $pack['b'], [(int) $pack['k'] => ReceiptChoice::keep()], '2026-11-09', 'WE Packung', [(int) $pack['k'] => '50']);
$s      = new StockService();
$betrag = static fn (?string $teil): ?string => $teil === null ? null : $s->table('money')->first((int) $teil, 4234);
$posten = array_values(array_filter($s->table('lot')->ids(), static fn (int $l): bool => (int) $s->table('lot')->first($l, $r['l_kauf']) === (int) $pack['k']))[0] ?? 0;
$pruefe($s->table('purchase')->first((int) $pack['k'], $r['k_anz']) === '50' && (float) $betrag($s->table('purchase')->first((int) $pack['k'], $r['k_preis'])) === 0.044
    && (float) $betrag($s->table('purchase')->first((int) $pack['k'], $gesamt)) === 2.2 && (float) $betrag($s->table('lot')->first($posten, $r['l_wert'])) === 0.044,
    'D-1290: 1 pack corrected to 50 pieces at the receipt: «Preis je Stück» 0.044, total 2.2, the lot worth 0.044 a piece');
// His word 2026-11-09 «auch fehlt die einheit (€)»: the receipt's prices as the modeller words them.
$worte  = $s->fieldWords([(int) $pack['k']], ['purchase_unit_price', 'purchase_total_price']);
$pruefe(preg_match('/0[.,]044/', $worte['purchase_unit_price'][(int) $pack['k']] ?? '') === 1 && ($worte['purchase_total_price'][(int) $pack['k']] ?? '') !== '', 'D-1291: the prices come as the modeller words them');
$quelle = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/InboundPage.php');
$pruefe(str_contains($quelle, "\$words['purchase_unit_price'][\$purchase] ?? \$shown(\$each)"), 'D-1291: the receipt\'s purchases show the modeller\'s word, its own number only without one');

// The Configuration tab: the modeller lists it, and pasting structure-live.json stores those ids.
add_filter('taxmod_config_tabs', [TaxmodStock\WordPress\Admin\SettingsTab::class, 'register']);
$reiter = Taxmod\WordPress\Admin\SettingsScreen::moduleTabs();
$pruefe(isset($reiter['stock']), 'the module shows up as a tab on Configuration');
$pruefe(array_key_exists('version', TaxmodStock\WordPress\Admin\SettingsTab::register([])['stock']), 'the tab entry carries the module version (D-968)');
($reiter['stock']['save'])(['taxmod_stock_structure' => (string) file_get_contents(__DIR__ . '/../../structure-live.json')]);
$pruefe((new StockService())->structure()->node('lager') === 149000110147 && (new StockService())->structure()->field('lot_thing') === 149000110118, 'pasting structure-live.json stores the live ids');
($reiter['stock']['save'])(['taxmod_stock_structure' => '{"nodes": {}}']);
$pruefe((new StockService())->structure()->node('lager') === 149000110147, 'an incomplete structure is refused and the old one stays');
// D-1259: the Grundeinstellungen keep the place for purchases without material; the place of a group is a group property.
(new TaxmodStock\WordPress\Admin\SettingsPage())->save(['taxmod_stock_places_sent' => '1', 'taxmod_stock_unreferenced' => '9']);
$pruefe(get_option(StockService::LOCATIONS) === ['unreferenced' => 9], 'Grundeinstellungen store the place for purchases without material, no branch rows (D-972, D-1259)');

// His report 2026-11-05: «zurückbuchen … nicht möglich» on a card only moved — an Umbuchung does not keep the receipt.
update_option(StockService::OPTION, $struktur);
$s      = new StockService();
$von    = $s->structure();
$zwei   = array_values(array_filter($s->table('lot')->ids(), static fn (int $l): bool => in_array((int) $s->table('lot')->first($l, $von->field('lot_purchase')), [$r['kaufC'], $r['kaufD']], true)));
$dLot   = array_values(array_filter($zwei, static fn (int $l): bool => (int) $s->table('lot')->first($l, $von->field('lot_purchase')) === $r['kaufD']))[0] ?? 0;
$dOrt   = (int) $s->table('lot')->first($dLot, $von->field('lot_location'));
$s->moveLots([$dLot], $dOrt, $dOrt === $r['platz'] ? $r['lager'] : $r['platz'], '1', '2026-11-05', 'Umbuchung vor Zurück');
$zeilen = static fn (StockService $x): array => array_values(array_filter($x->table('line')->ids(), static fn (int $l): bool => in_array((int) $x->table('line')->first($l, $r['p_lot']), $zwei, true)));
$vorher = $zeilen(new StockService());
$x      = new StockService();
$plan   = (new ReceiptReversal($x->structureWithKinds()))->reverseFree($r['best2'], $x->table('order'), $x->table('lot'), $x->table('line'), $x->table('transaction'));
$x->write($x->receiptStornos([$r['best2'] => $plan], '2026-11-05 12:00:00', 'check'));
$nach   = new StockService();
// W1-01: the Storno takes each lot out where it lies now; the Umbuchung and the lots stay, at zero.
// D-1701: earlier steps take their bookings back by Storno, so the lines before are counted, not fixed at 8.
$pruefe(count($vorher) >= 8 && count($zeilen($nach)) === count($vorher) + count($plan['rows']) && count($plan['rows']) >= 2 && array_filter($zwei, static fn (int $l): bool => ! $nach->table('lot')->has($l) || abs($nach->ledger()->restOf($l)) > 1e-9) === [],
    'a receipt whose lot was only moved goes back as a Storno where the lot lies now, its Umbuchung stays (W1-01)');
// D-1301 «Box leer räumen»: a box of its own gets one part picked in; emptying it moves the part back to where it was picked.
$rueckBox  = (new StockService())->copyPlace($schrank, '__Rückgabebox', false);
$rueckFrei = apply_filters(TaxmodStock\WordPress\Plugin::PLACES_OF, null, ['things' => [$bc, $r['t1'], $r['t2']], 'except' => $rueckBox]);
$rueckDing = is_array($rueckFrei) ? (int) array_key_first(array_filter($rueckFrei)) : 0;
$rueckVon  = $rueckDing > 0 ? (int) array_key_first($rueckFrei[$rueckDing]) : 0;
apply_filters(TaxmodStock\WordPress\Plugin::BOOK_PICK, null, ['reference' => $auftrag, 'place' => $rueckBox, 'lines' => [['thing' => $rueckDing, 'from' => $rueckVon, 'qty' => 1]], 'title' => 'Pickliste Rückgabe', 'date' => '2026-11-13']);
$voll      = (new StockService())->presentIn($rueckBox);
$leer      = apply_filters('taxmod_stock_book_return', null, ['box' => $rueckBox, 'reference' => $auftrag, 'date' => '2026-11-13']);
$s         = new StockService();
$pruefe($voll === [$rueckDing => 1.0] && is_int($leer) && $s->presentIn($rueckBox) === [] && (int) $s->table('transaction')->first($leer, $s->structure()->field('transaction_kind')) === $s->structure()->value('kind_transfer'), 'D-1301: Box leer räumen moves the picked part back to its place, one Umbuchung' . ($leer instanceof WP_Error ? ': ' . $leer->get_error_message() : ''));

// D-1260 for the sales module: a sale leaves as «Verkauf»; an old sale without stock is backfilled and leaves in one act.
$s       = new StockService();
$kinds   = static fn (StockService $s, int $deal): int => (int) $s->table('transaction')->first($deal, $s->structure()->field('transaction_kind'));
$reste   = apply_filters(TaxmodStock\WordPress\Plugin::LOTS_OF, null, ['materials' => [$r['t1']]]);
$losLot  = is_array($reste) ? (int) array_key_first($reste[$r['t1']] ?? []) : 0;
$pruefe(is_array($reste) && $losLot > 0 && abs($reste[$r['t1']][$losLot] - $s->ledger()->restOf($losLot)) < 1e-9, 'D-1260: lots_of answers material → lot → rest');
$vorher  = $s->ledger()->stockOf($r['t1']);
$verkauf = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_SALE, null, ['sale' => $auftrag, 'lines' => [$losLot => '1'], 'date' => '2026-11-05', 'title' => 'Verkauf Test']);
$s       = new StockService();
$pruefe(is_int($verkauf) && $s->ledger()->stockOf($r['t1']) === $vorher - 1.0 && $kinds($s, $verkauf) === $r['k_vk']
    && (int) $s->table('transaction')->first($verkauf, $s->structure()->field('transaction_reference')) === $auftrag, 'D-1260: a sale leaves as one Vorgang «Verkauf» naming the sale' . ($verkauf instanceof WP_Error ? ': ' . $verkauf->get_error_message() : ''));
// Earth-e2e 19.12. (#612, Lager 0.64.441): a sale's goods out goes back only with its sale, never as a Vorgang on its own.
$einzeln = is_int($verkauf) ? apply_filters(TaxmodStock\WordPress\Plugin::CANCEL_SALE, null, ['deal' => $verkauf, 'who' => 'check']) : null;
$pruefe($einzeln instanceof WP_Error && $einzeln->get_error_code() === 'taxmod_stock_not_cancellable' && (new StockService())->ledger()->stockOf($r['t1']) === $vorher - 1.0,
    '#612: the «Verkauf» Vorgang alone is not cancelled, the piece stays sold');
$storno  = is_int($verkauf) ? apply_filters(TaxmodStock\WordPress\Plugin::CANCEL_SALE, null, ['sale' => $auftrag, 'who' => 'check']) : null;
$pruefe($storno === 1 && (new StockService())->ledger()->stockOf($r['t1']) === $vorher, 'D-1260: the Storno of a sale, by its sale, puts the piece back' . ($storno instanceof WP_Error ? ': ' . $storno->get_error_message() : ''));
$eins    = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_SALE, null, ['sale' => $auftrag, 'lines' => [$losLot => '1'], 'date' => '2026-11-06']);
$zwei    = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_SALE, null, ['sale' => $auftrag, 'lines' => [$losLot => '1'], 'date' => '2026-11-07']);
$alle    = apply_filters(TaxmodStock\WordPress\Plugin::CANCEL_SALE, null, ['sale' => $auftrag, 'who' => 'check']);
$wieder  = apply_filters(TaxmodStock\WordPress\Plugin::CANCEL_SALE, null, ['sale' => $auftrag, 'who' => 'check']);
$pruefe(is_int($eins) && is_int($zwei) && $alle === 2 && $wieder === 0 && (new StockService())->ledger()->stockOf($r['t1']) === $vorher, 'D-1262: taking a sale back by the sale cancels its open «Verkauf» Vorgänge in one act, the one cancelled before left out; a second time finds none' . ($alle instanceof WP_Error ? ': ' . $alle->get_error_message() : ''));
$zuviel  = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_SALE, null, ['sale' => $auftrag, 'lines' => [$losLot => '9999'], 'date' => '2026-11-05']);
$pruefe($zuviel instanceof WP_Error && $zuviel->get_error_code() === 'taxmod_stock_sale_too_large' && (new StockService())->ledger()->stockOf($r['t1']) === $vorher, 'D-1260: a sale larger than the lot is refused, nothing booked');
$vorher  = (new StockService())->ledger()->stockOf($r['t1']);
$nach    = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BACKFILL, null, ['material' => $r['t1'], 'quantity' => '2', 'date' => '2024-03-01', 'reference' => $auftrag, 'value' => '4.5', 'place' => $schrank, 'title' => 'Altverkauf']);
$s       = new StockService();
$deals   = $s->table('transaction');
$both    = array_values(array_filter($deals->ids(), static fn (int $d): bool => (int) $deals->first($d, $s->structure()->field('transaction_reference')) === $auftrag && substr((string) $deals->first($d, $s->structure()->field('transaction_date')), 0, 10) === '2024-03-01'));
$pruefe(is_int($nach) && $s->ledger()->stockOf($r['t1']) === $vorher && $s->ledger()->restOf($nach) === 0.0 && $s->ledger()->thingOf($nach) === $r['t1']
    && array_map(static fn (int $d): int => $kinds($s, $d), $both) === [$r['k_we'], $r['k_vk']], 'D-1260: an old sale is backfilled on its day and leaves at once — «Nacherfassung» in, «Verkauf» out, the stock of today unchanged' . ($nach instanceof WP_Error ? ': ' . $nach->get_error_message() : ''));
$amOrt   = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BACKFILL, null, ['material' => $r['t1'], 'quantity' => '1', 'date' => '2024-03-02', 'reference' => $auftrag]);
$pruefe(is_int($amOrt) && (int) (new StockService())->table('lot')->first($amOrt, $von->field('lot_location')) === $r['platz'], 'D-1260: without a place given, the backfill lies at the group\'s «Standard-Lagerort» (D-1259)');
(new StockService())->setGroupProperty($r['teile'], StockService::PLACE_PROPERTY, null);
update_option(StockService::LOCATIONS, ['unreferenced' => null]);
$ohne    = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BACKFILL, null, ['material' => $r['t1'], 'quantity' => '1', 'date' => '2024-03-02', 'reference' => $auftrag]);
$pruefe($ohne instanceof WP_Error && $ohne->get_error_code() === 'taxmod_stock_no_backfill_place', 'D-1260: without any place to backfill at, it is refused and no place is made up');

// D-1209: the stock as an ability — at a place and inside it, and per material, the same numbers as the ledger.
$frage = wp_get_ability('taxmod-stock/stock');
$nun   = new StockService();
$oben  = (int) ($nun->locationTree()->ordered()[0][0] ?? 0);
$dort  = $frage?->execute(['place' => $oben, 'limit' => 1000]);
$soll  = 0;

foreach ($nun->ledger()->stockByPlace() as $at) {
    $soll += count(array_intersect_key($at, array_fill_keys($nun->locationTree()->withAllBelow($oben), true)));
}

$pruefe($frage !== null && ($frage->get_meta()['annotations']['readonly'] ?? false) === true, 'taxmod-stock/stock is registered and only reads');
$pruefe(is_array($dort) && $dort['total_lots'] === $soll, 'the ability answers with every lot at the place and inside it');
$pruefe(is_array($ein = $frage?->execute(['materials' => [$bc]])) && abs(($ein['materials'][0]['quantity'] ?? -1.0) - $nun->ledger()->stockOf($bc)) < 1e-9, 'per material: the quantity is the ledger\'s stock');
$pruefe(is_wp_error($frage?->execute(['limit' => 0]) ?? new WP_Error()), 'a wrong limit is refused');
$pruefe(is_array($seite = $frage?->execute(['limit' => 1])) && count($seite['materials']) <= 1 && $seite['total_materials'] >= count($seite['materials']), 'D-1324: the totals per material are paged by limit, total_materials counts them all');

$pruefe(is_array($ein) && str_contains((string) ($ein['materials'][0]['link'] ?? ''), 'thing=' . $bc), 'each material row of the stock ability carries its stock page');

// Agent abilities (2.0): the order item a delivery belongs to in one call, and the Logistik page of each record.
$suche = wp_get_ability('taxmod-stock/find-position');
$pruefe($suche !== null && ($suche->get_meta()['annotations']['readonly'] ?? false) === true, 'taxmod-stock/find-position is registered and only reads');
$fund  = $suche?->execute(['material' => $r['lm']]);
$zeile = is_array($fund) ? (array_column($fund['items'], null, 'purchase')[$r['kaufB']] ?? null) : null;
$pruefe(is_array($zeile) && $zeile['order'] === $r['best'] && $zeile['lots'] !== [] && str_contains((string) ($zeile['links']['purchase'] ?? ''), '#taxmod-stock-purchase-' . $r['kaufB']), 'find-position names the received order item with its order, its lots and its link');
$pruefe(is_wp_error($suche?->execute([]) ?? new WP_Error()), 'find-position without any criterion is refused');
$knoten = (int) ($nun->things()->nodeOf($r['lm']) ?? 0);
$links  = apply_filters('taxmod_agent_links', [], [$r['lm'] => $knoten, $r['kaufB'] => 0]);
$pruefe(str_contains((string) ($links[$r['lm']] ?? ''), 'view=bestand') && str_contains((string) ($links[$r['kaufB']] ?? ''), '#taxmod-stock-purchase-' . $r['kaufB']), 'an agent gets the stock page of a material and the goods-in row of an order item');

// D-1297, his choice: «Verbrauch» holds kinds below it; a consumption names a leaf, the Ersatzversand books «Verlust/Schwund».
$vorBau = (new StockService())->ledger()->stockOf($r['t1']);
$alt    = ConsumptionByKind::from((new StockService())->structureWithKinds(), (new StockService())->table('transaction'), (new StockService())->table('line'), (new StockService())->table('lot'), (new StockService())->table('money'))->cells();
$arten  = $apply([
    ['op' => 'create_node', 'ref' => 'bb', 'name' => '__Betriebsbedarf', 'parent' => (string) $r['k_vb'], 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'gr', 'name' => '__Abgang', 'parent' => (string) $r['k_vb'], 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'vs', 'name' => '__Verlust/Schwund', 'parent' => '@gr', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'da', 'name' => '__Defekt/Ausschuss', 'parent' => '@gr', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'pr', 'name' => '__Projekt', 'parent' => (string) $r['k_vb'], 'class' => 'Constant'],
])['refs'] ?? [];
$opt = get_option('taxmod_stock_structure');
if (is_array($opt)) {
    $opt['values']['kind_loss']  = (int) $arten['vs'];
    $opt['values']['kind_scrap'] = (int) $arten['da'];
    $opt['values']['kind_build'] = (int) $arten['pr'];
    update_option('taxmod_stock_structure', $opt);
}
$s = new StockService();
$pruefe(array_diff([(int) $arten['bb'], (int) $arten['vs']], $s->consumptionLeaves()) === [] && ! in_array((int) $arten['gr'], $s->consumptionLeaves(), true), 'D-1297: the leaves below «Verbrauch» are the kinds to choose');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'verbrauch', 'thing' => (string) $r['t1']];
$html = (new StockPage())->render();
$artFeld = (int) $s->structure()->field('transaction_kind');
// D-1298: the kind is the modeller's own control of «Art», narrowed to the branch under «Verbrauch».
$pruefe(str_contains($html, 'vorgang[' . $artFeld . ']') && str_contains($html, '__Betriebsbedarf') && ! str_contains($html, '>Wareneingang<') && ! str_contains($html, 'name="art"'),
    'D-1298: the consumption form asks the kind with the modeller\'s chooser, only the branch under «Verbrauch»');
foreach ([0 => 'without a kind', (int) $arten['gr'] => 'with an inner kind'] as $art => $wie) {
    try {
        (new StockService())->bookConsumption($r['t1'], null, '1', Purpose::none(), '2026-11-10', 'Verbrauch ohne Art', null, '', $art);
        $pruefe(false, 'D-1297: a consumption ' . $wie . ' is refused');
    } catch (StockError $e) {
        $pruefe($e->reason === 'no_consumption_kind' && (new StockService())->ledger()->stockOf($r['t1']) === $vorBau, 'D-1297: a consumption ' . $wie . ' is refused, nothing booked');
    }
}
$bb   = (new StockService())->bookConsumption($r['t1'], null, '1', Purpose::none(), '2026-11-10', 'Verbrauch Betrieb', null, '', (int) $arten['bb']);
$s    = new StockService();
$deal = (int) ($bb['refs']['v1'] ?? array_values(array_filter($bb['refs'] ?? [], static fn ($v, $k): bool => str_starts_with((string) $k, 'v'), ARRAY_FILTER_USE_BOTH))[0] ?? 0);
$pruefe($s->ledger()->stockOf($r['t1']) === $vorBau - 1.0 && (int) $s->table('transaction')->first($deal, $s->structure()->field('transaction_kind')) === (int) $arten['bb'], 'D-1297: a consumption books the kind chosen and takes the piece');
$events = (new PeriodActivity($s->structureWithKinds(), $s->table('transaction'), $s->table('line'), $s->table('lot'), '2026-11-10', '2026-11-11'))->events('2026-11-10', '2026-11-11');
$hier   = array_values(array_filter($events, static fn (array $e): bool => $e['deal'] === $deal))[0] ?? [];
$pruefe(($hier['kind'] ?? 0) === $s->structure()->value('kind_consumption') && ($hier['art'] ?? 0) === (int) $arten['bb'], 'D-1297: the period counts a kind below «Verbrauch» as «Verbrauch», keeping its kind');
$bericht = ConsumptionByKind::from($s->structureWithKinds(), $s->table('transaction'), $s->table('line'), $s->table('lot'), $s->table('money'))->cells();
$zelle   = $bericht[(int) $arten['bb']]['2026'] ?? null;
$pruefe($zelle !== null && ($zelle['value'] > 0.0 || $zelle['unvalued'] === 1) && ($bericht[$r['k_vb']] ?? null) == ($alt[$r['k_vb']] ?? null), 'D-1297: the report counts the new kind per year, a lot without value apart; the old «Verbrauch» stays as it was');
(new StockService())->cancelConsumption($deal, '2026-11-10 12:00', 'check');
$pruefe((new StockService())->ledger()->stockOf($r['t1']) === $vorBau, 'D-1297: a consumption of a kind below «Verbrauch» is cancelled like any other');
$losLot2 = (new StockService())->ledger()->proposedLot($r['t1']);
$verlust = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_LOSS, null, ['sale' => $auftrag, 'lot' => $losLot2, 'quantity' => '1', 'reason' => 'Ersatzversand', 'date' => '2026-11-10', 'title' => 'Verlust Ersatzversand']);
$s       = new StockService();
$pruefe(is_int($verlust) && (int) $s->table('transaction')->first($verlust, $s->structure()->field('transaction_kind')) === (int) $arten['vs'], 'D-1297: the Ersatzversand books «Verlust/Schwund», named by the structure' . ($verlust instanceof WP_Error ? ': ' . $verlust->get_error_message() : ''));
// D-1302: scrap from the box, as «Defekt/Ausschuss» naming the order, the reason as description.
$vorAus  = (new StockService())->presentIn($schrank)[$bc] ?? 0.0;
$aus     = apply_filters('taxmod_stock_book_scrap', null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$bc => 1], 'reason' => 'Ausschuss Fertigung: Test', 'date' => '2026-11-13', 'title' => 'Ausschuss Testkarte']);
$s       = new StockService();
$pruefe(is_int($aus) && ($s->presentIn($schrank)[$bc] ?? 0.0) === $vorAus - 1.0 && (int) $s->table('transaction')->first($aus, $s->structure()->field('transaction_kind')) === (int) $arten['da'] && (int) $s->table('transaction')->first($aus, $s->structure()->field('transaction_reference')) === $auftrag && (! $s->structure()->hasField('description') || $s->table('transaction')->first($aus, $s->structure()->field('description')) === 'Ausschuss Fertigung: Test'), 'D-1302: book_scrap takes from the box as «Defekt/Ausschuss», naming the order and the reason' . ($aus instanceof WP_Error ? ': ' . $aus->get_error_message() : ''));
// D-1615: the scrap lists its reason; a replacement picked into the box names the scrap as its Bezug and is listed with it; both
// go back by their filters in one act, and a Vorgang taken back says so. Prüftor 01.12.: the build's right may cancel too.
$ersatzVon = 0;
foreach ((new StockService())->ledger()->stockByPlace() as $los => $orte) {
    if ((new StockService())->ledger()->thingOf($los) === $bc) {
        foreach ($orte as $ort => $menge) {
            $ersatzVon = $ersatzVon === 0 && $ort !== $schrank && $menge >= 1.0 ? $ort : $ersatzVon;
        }
    }
}
$ersatz = is_int($aus) && $ersatzVon > 0 ? apply_filters('taxmod_stock_book_pick', null, ['reference' => $aus, 'place' => $schrank, 'date' => '2026-11-13', 'title' => 'Ersatz Testkarte', 'lines' => [['thing' => $bc, 'from' => $ersatzVon, 'qty' => 1]]]) : null;
$liste  = (new StockService())->bookingsOf($auftrag);
$zeile  = array_values(array_filter($liste, static fn (array $b): bool => $b['deal'] === $aus))[0] ?? [];
$pruefe(($zeile['kind'] ?? '') === 'scrap' && ($zeile['reason'] ?? '') === ((new StockService())->structure()->hasField('description') ? 'Ausschuss Fertigung: Test' : '') && ($zeile['cancelled'] ?? true) === false,
    'D-1615: bookings_of lists a scrap as «scrap» with its reason, not taken back');
$pruefe(($zeile['lots'] ?? []) !== [] && array_filter($zeile['lots'], static fn (int $los): bool => (new StockService())->ledger()->thingOf($los) !== $bc) === [],
    'D-1611: bookings_of names the lots a Vorgang moved');
$pruefe($ersatzVon === 0 || (is_int($ersatz) && array_column($zeile['replacements'] ?? [], 'deal') === [$ersatz] && (($zeile['replacements'][0]['lines'] ?? [])[$bc] ?? 0.0) === 1.0),
    'D-1615: a pick naming the scrap is listed as its replacement, with what it brought in' . ($ersatz instanceof WP_Error ? ': ' . $ersatz->get_error_message() : ''));
$vorStorno = (new StockService())->presentIn($schrank)[$bc] ?? 0.0;
$storno    = \Taxmod\WordPress\ModelDoor::inAct(static function () use ($aus, $ersatz): void {
    foreach ([[TaxmodStock\WordPress\Plugin::CANCEL_TRANSFER, $ersatz], [TaxmodStock\WordPress\Plugin::CANCEL_LOSS, $aus]] as [$filter, $deal]) {
        if (is_int($deal) && ! is_int(apply_filters($filter, null, ['deal' => $deal, 'who' => 'check']))) {
            throw new \RuntimeException('storno refused: ' . $filter);
        }
    }
});
$liste = (new StockService())->bookingsOf($auftrag);
$zeile = array_values(array_filter($liste, static fn (array $b): bool => $b['deal'] === $aus))[0] ?? [];
$pruefe(($storno['act'] ?? null) !== null && ($zeile['cancelled'] ?? false) === true && (! is_int($ersatz) || ($zeile['replacements'][0]['cancelled'] ?? false) === true)
    && ((new StockService())->presentIn($schrank)[$bc] ?? 0.0) === $vorStorno + (is_int($ersatz) ? 0.0 : 1.0),
    'D-1615: scrap and replacement taken back in one act; both say so, the box holds what it held before the scrap');
$ganz = new StockService();
$ganz->table('line');
$pruefe($liste === $ganz->bookingsOf($auftrag) && $liste !== [], 'D-1644 S3: bookingsOf() read along the references = the same from the whole book (scrap, replacement, Storno)');
$pruefe(is_int($ersatz) ? apply_filters(TaxmodStock\WordPress\Plugin::CANCEL_TRANSFER, null, ['deal' => $ersatz, 'who' => 'check']) instanceof WP_Error : true,
    'D-1615: a replacement taken back once is refused the second time');
// D-1330: a build is booked as «Projekt» below «Verbrauch».
$bau = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BUILD, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$bc => 1], 'title' => 'Fertigung Projekt', 'date' => '2026-11-13']);
$s   = new StockService();
$pruefe(is_int($bau) && (int) $s->table('transaction')->first($bau, $s->structure()->field('transaction_kind')) === (int) $arten['pr'], 'D-1330: a build books its consumption as «Projekt»' . ($bau instanceof WP_Error ? ': ' . $bau->get_error_message() : ''));
if (is_int($bau)) {
    apply_filters(TaxmodStock\WordPress\Plugin::BOOK_BUILD, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$bc => -1], 'title' => 'Fertigung Projekt zurück', 'date' => '2026-11-13']);
}
// D-1303: without the stage field the stages are refused, not guessed; the production's receipt place is a setting.
$stufen = apply_filters('taxmod_stock_lot_stages', null, ['lots' => [1]]);
update_option(StockService::PRODUCTION_INBOUND, $schrank, false);
$weProd = apply_filters('taxmod_stock_production_inbound', null);
delete_option(StockService::PRODUCTION_INBOUND);
$pruefe(($s->structure()->hasField('lot_stage') || ($stufen instanceof WP_Error && $stufen->get_error_code() === 'taxmod_stock_not_configured')) && $weProd === $schrank && apply_filters('taxmod_stock_production_inbound', null) === 0, 'D-1303: lot_stages needs the stage field; production_inbound answers the place set, 0 without');
// D-1303 with the stage field: a finished board comes in at its stage; the place answers its lots per stage; a stage is set.
$stufeNeu = $apply([
    ['op' => 'create_node', 'ref' => 'st', 'name' => '__Stufe', 'parent' => (string) $r['mat'], 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'st1', 'name' => '__Aus Fertigung', 'parent' => '@st', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'st2', 'name' => '__In Test', 'parent' => '@st', 'class' => 'Constant'],
    ['op' => 'add_field', 'ref' => 'stf', 'node' => (string) $r['lot'], 'target' => '@st', 'name' => '__Stufe', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
])['refs'] ?? [];
$opt = get_option('taxmod_stock_structure');
if (is_array($opt) && isset($stufeNeu['stf'])) {
    $opt['fields']['lot_stage']             = (int) $stufeNeu['stf'];
    $opt['values']['stage_from_production'] = (int) $stufeNeu['st1'];
    $opt['values']['stage_in_test']         = (int) $stufeNeu['st2'];
    update_option('taxmod_stock_structure', $opt);
}
$weBox   = (new StockService())->copyPlace($schrank, '__WE-PROD', false);
$fertig  = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, null, ['reference' => $auftrag, 'place' => $weBox, 'lines' => [$platine => 1], 'title' => 'Fertig WE-PROD', 'date' => '2026-11-13', 'stage' => 'stage_from_production']);
$linie   = apply_filters('taxmod_stock_lot_stages', null, ['place' => $weBox]);
$weLot   = is_array($linie) ? (int) array_key_first($linie['lots']) : 0;
$gesetzt = apply_filters('taxmod_stock_set_lot_stage', null, ['lots' => [$weLot], 'stage' => (int) ($stufeNeu['st2'] ?? 0)]);
$danach  = apply_filters('taxmod_stock_lot_stages', null, ['lots' => [$weLot]]);
$pruefe(is_int($fertig) && is_array($linie) && count($linie['lots']) === 1 && ($linie['lots'][$weLot] ?? []) === ['stage' => (int) ($stufeNeu['st1'] ?? -1), 'thing' => $platine, 'quantity' => 1.0] && is_array($gesetzt) && is_array($danach) && $danach['lots'] === [$weLot => (int) ($stufeNeu['st2'] ?? -1)] && array_keys($danach['stages']) === ['stage_from_production', 'stage_in_test'], 'D-1303: a board comes in «Aus Fertigung», the place lists it per stage, «In Test» is set' . ($fertig instanceof WP_Error ? ': ' . $fertig->get_error_message() : ''));

// D-1299, his question 2026-11-10 «baum in dem ich bestand wähle»: Ausbuchen picks the lot in one chooser (groups, then the
// lots of the group's materials); a preselected lot stands chosen, the material follows from it.
$s      = new StockService();
$einLot = $s->ledger()->proposedLot($r['t1']);
$_GET   = ['page' => StockPage::PAGE, 'tab' => 'verbrauch', 'lot' => (string) $einLot];
$html   = (new StockPage())->render();
$mengeF = (int) $s->structure()->field('line_quantity');
$pruefe(str_contains($html, 'taxmod-record-pick') && preg_match('/name="lot" value="' . $einLot . '" checked/', $html) === 1 && ! str_contains($html, 'name="thing"')
    && str_contains($html, StockPage::LOT_BRANCH) && str_contains($html, StockPage::LOT_SEARCH) && str_contains($html, 'menge[' . $mengeF . ']')
    // D-1656: a unit-value control carries its unit itself; the word beside it would name it twice.
    && (getenv('TAXMOD_STOCK_QUANTITY') === 'unit' ? ! str_contains($html, 'taxmod-stock-unit') : str_contains($html, 'taxmod-stock-unit')),
    'D-1299: Ausbuchen picks the lot in the tree chooser; «Menge» is the modeller\'s control with the material\'s unit beside it (D-1656: in it)');
$ast    = [];
foreach ($s->treeRows() as $reihe) {
    $ast = in_array($einLot, $ast, true) ? $ast : array_column($s->branchLots($reihe['id']), 'id');
}
$such   = array_column($s->searchLots('#' . $einLot), 'id');
$pruefe(in_array($einLot, $ast, true) && ($such[0] ?? 0) === $einLot && array_filter($ast, static fn (int $l): bool => $s->ledger()->restOf($l) <= 0.0) === [],
    'D-1299: a group\'s lots with a rest, and a lot\'s own number finds it first');
$pruefe(($s->unitWords([$r['t1']])[$r['t1']] ?? '') !== '', 'D-1298: every material has a unit word, «Stück» where none is set');
$vorLot = $s->ledger()->restOf($einLot);
$getippt = $s->consumptionTyped([$mengeF => '1'], [$artFeld => (string) $arten['bb']]);
$s->bookConsumption(0, $einLot, $getippt['quantity'], Purpose::none(), '2026-11-10', 'Verbrauch aus dem Baum', null, '', $getippt['kind']);
$pruefe(abs((new StockService())->ledger()->restOf($einLot) - ($vorLot - 1.0)) < 1e-9, 'D-1299: a picked lot books without a material named, the typed values read back by the modeller');

// His word «eingeschränkt auf den material zweig»: the chooser offers only the branch under «Material».
$opt = get_option('taxmod_stock_structure');
$vor = $opt;
if (is_array($opt)) {
    $opt['nodes']['material_root'] = $r['teile'];
    update_option('taxmod_stock_structure', $opt);
}
$s      = new StockService();
$ast    = array_keys($s->pickerTree());
$reihen = array_column($s->treeRows(), 'id');
$pruefe(in_array($r['teile'], $ast, true) && array_diff($reihen, $ast) === [] && count($s->pickerTree()) < count($s->tree()) && in_array($r['t1'], array_column($s->searchThings('#' . $r['t1']), 'id'), true),
    'the material chooser offers only the branch under «Material»; the views keep the whole tree');
update_option('taxmod_stock_structure', $vor);

// His wish 2026-11-11 «Absprung zum Kauf … in einem neuen Tab»: a lot's purchase in the Bestand list links to the purchase.
$mitKauf = 0;
// Empty lots stay out of the list unless asked for (his question 2026-11-30), so only a lot that lies somewhere counts.
$buch = (new StockService())->ledger();
foreach (array_filter($buch->lotsOf($r['t1']), static fn (int $l): bool => ! $buch->isEmpty($l)) as $l) {
    $mitKauf = $mitKauf ?: (int) ((new StockService())->table('lot')->first($l, (new StockService())->structure()->field('lot_purchase')) ?? 0);
}
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $r['t1'], 'view' => 'bestand'];
$html = (new StockPage())->render();
// D-1680/D-1682: the new tab is the tab of the purchase's menu area (Wareneingang or Einkauf), named so a second jump reuses it.
// Stefan 30.12. («oben intern und unten Lieferant»): «intern» is the order item's own page (it shows its goods-in row), in its area's tab.
$pruefe($mitKauf === 0 || preg_match('/kauf=' . $mitKauf . '[^"]*" target="(_blank|taxmod-[a-z-]+)"/', $html) === 1,
    'D-1310/Stefan 30.12.: the Bestand list links a lot\'s purchase to the order item\'s page, in a new tab');
// Stefan 01.12. «warum dann da kein Link zum Wareneingang ist»: a Vorgang links to its origin — the receipt to its order — with the way back.
$pruefe((bool) preg_match('~href="[^"]*page=' . preg_quote(TaxmodStock\WordPress\Admin\InboundPage::PAGE, '~') . '[^"]*order=\\d+[^"]*taxmod_from_label=[^"]*"[^>]*>Wareneingang\b~', $html),
    'Vorgänge: «Wareneingang» links to its order in the Wareneingang, with the way back to the Bestand');
// Stefan 02.12. «die we nummer mit anzeigen»: each Vorgang names its record number behind its kind.
$pruefe((bool) preg_match('~>Wareneingang\b.*?</a> #\\d+~', $html), 'Vorgänge: «Wareneingang» shows its Vorgang number');
// Stefan 01.12. «Kauf #39855 führt ins Leere»: a link to a row lands on it after the page settled, and the row is marked.
// G3 (Stefan 21.12.): the page's style and script are handed to WordPress (PageAssets), not written into the page.
$beigabe = '';
foreach (wp_styles()->queue as $griff) {
    $beigabe .= str_starts_with((string) $griff, 'taxmod-stock-') ? implode("\n", (array) wp_styles()->get_data($griff, 'after')) : '';
}
foreach (wp_scripts()->queue as $griff) {
    $beigabe .= str_starts_with((string) $griff, 'taxmod-stock-') ? implode("\n", (array) wp_scripts()->get_data($griff, 'after')) : '';
}
$pruefe(str_contains($beigabe, ':target>*{background:') && str_contains($beigabe, 'addEventListener("load"') && str_contains($beigabe, 'scrollIntoView({block:"center"})'),
    'a link to one row (#taxmod-stock-…) is scrolled to after load and marked');
// D-1310, Stefan 30.12. («oben intern und unten Lieferant»): Material › Einkauf links order item and order to our own pages, each above its supplier line.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $r['t1'], 'view' => 'einkauf'];
$html = (new StockPage())->render();
$pruefe(! str_contains($html, '<th>Bestellposition') || (str_contains($html, 'taxmod-stock-two-way') && str_contains($html, 'kauf=') && ! str_contains($html, '<th>Lieferant</th>')), 'D-1310/Stefan 30.12.: Material › Einkauf links order item and order internally, intern/Lieferant in two lines, no shop column');

// D-1309 (S14): the receipt's «Material» dialog is the modeller's one view dialog; the module draws no frame of its own.
$quelle = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php');
$pruefe(str_contains($quelle, "ListPage::viewDialog('taxmod-stock-material-'") && ! str_contains($quelle, '<iframe') && ! str_contains($quelle, 'iframe[data-src]'), 'D-1309: «Material» in the receipt opens in the modeller\'s view dialog');

// D-1308, his word 2026-11-11 «die Buttons oben wie so eine Toolbar arrangiert. Und nicht mehr unten»: the forms carry their acts
// in the toolbar above the fields, and no submit row below.
$oben = static fn (string $html, string $vor): bool => ($t = strpos($html, 'taxmod-toolbar')) !== false && ($f = strpos($html, $vor)) !== false && $t < $f && ! str_contains($html, '<p class="submit"');
$_GET = ['page' => TaxmodStock\WordPress\Admin\SettingsPage::PAGE];
$pruefe($oben((new TaxmodStock\WordPress\Admin\SettingsPage())->render(), 'taxmod-form-settings'), 'D-1308: Grundeinstellungen save in the toolbar above the form (D-1521: the form is ListPage::settings now, no form-table)');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'inventur'];
$inventurForm = (new StockPage())->render();
$pruefe($oben($inventurForm, 'rows[0][menge]'), 'D-1308: «Inventur buchen» in the toolbar above the rows');
// Stefan 2026-12-02 «felder nicht aus feldkatalog in inventur»: Menge, Wert je Stück, Gesamtwert and Hinweis are the modeller's controls.
$pruefe(str_contains($inventurForm, 'name="rows[0][menge][') && str_contains($inventurForm, 'name="rows[5][posten][') && str_contains($inventurForm, 'name="rows[3][gesamt][')
    && ! preg_match('/name="rows\[\d\]\[(quantity|value|total|note)\]"/', $inventurForm) && ! str_contains($inventurForm, 'countrowx'),
    'Stefan 02.12.: the count\'s Menge, Wert, Gesamtwert and Hinweis are the modeller\'s own controls, one index per row, no input of the module\'s own');
$zs       = (new StockService())->structure();
$getippt  = (new StockService())->countTyped([
    'menge'  => [(string) $zs->field('line_quantity') => '20'],
    'gesamt' => [(string) $zs->lotValueInput() => ['0' => [(string) $zs->field('money_amount') => '9,84']]],
]);
$pruefe($getippt['quantity'] === '20' && $getippt['value'] === null && $getippt['total'] !== null && str_replace(',', '.', $getippt['total']['amount']) === '9.84',
    'Stefan 02.12.: what was typed into the count\'s controls is read back by the modeller: quantity, and the total as money · ' . wp_json_encode($getippt));
$_GET = ['page' => StockPage::PAGE, 'tab' => 'verbrauch'];
$pruefe($oben((new StockPage())->render(), 'Bestandsposten'), 'D-1308: «Verbrauch buchen» in the toolbar above the fields');

// D-1315 (Gesamtkonzept D3): «Platzart ändern …» of a place with places inside — claimed in the editor (D-1334), refused
// without a way, then the new places stand, the stock moved by an Umbuchung, the old places gone.
$arten = $apply([
    ['op' => 'create_node', 'ref' => 'pt', 'name' => '__Platzarten', 'parent' => (string) $r['lo']],
    ['op' => 'create_node', 'ref' => 'ptt', 'name' => '__Platzart-Teile', 'parent' => (string) $r['lo']],
    $field('lo_art', (string) $r['lo'], '__Platzart', '@pt', 'aggregation', '0..1'),
    $field('pt_teile', '@pt', '__Teile', '@ptt', 'aggregation', '0..*'),
    $field('ptt_art', '@ptt', '__Art', '@pt', 'aggregation', '0..1'),
    $field('ptt_anz', '@ptt', '__Anzahl', $int, 'composition', '0..1'),
])['refs'] ?? [];
$lbl     = (string) (new StockService())->structure()->field('label');
$artRoh = isset($arten['ptt_anz']) ? wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'fach', 'node' => (string) $arten['pt'], 'values' => [$lbl => '__Fach']],
    ['op' => 'create_record', 'ref' => 'z1', 'node' => (string) $arten['ptt'], 'values' => [(string) $arten['ptt_art'] => '@fach', (string) $arten['ptt_anz'] => '2']],
    ['op' => 'create_record', 'ref' => 'zwei', 'node' => (string) $arten['pt'], 'values' => [$lbl => '__Zwei', (string) $arten['pt_teile'] => ['values' => ['@z1']]]],
    ['op' => 'create_record', 'ref' => 'd1', 'node' => (string) $arten['ptt'], 'values' => [(string) $arten['ptt_art'] => '@fach', (string) $arten['ptt_anz'] => '3']],
    ['op' => 'create_record', 'ref' => 'drei', 'node' => (string) $arten['pt'], 'values' => [$lbl => '__Drei', (string) $arten['pt_teile'] => ['values' => ['@d1']]]],
]]) : [];
$artSaetze = is_array($artRoh) ? (array) ($artRoh['refs'] ?? []) : [];
$opt = get_option('taxmod_stock_structure');
if (is_array($opt) && isset($artSaetze['drei'])) {
    $opt['nodes']  += ['location_type' => (int) $arten['pt'], 'location_type_part' => (int) $arten['ptt']];
    $opt['fields'] += ['location_place_type' => (int) $arten['lo_art'], 'type_parts' => (int) $arten['pt_teile'], 'part_type' => (int) $arten['ptt_art'], 'part_count' => (int) $arten['ptt_anz']];
    update_option('taxmod_stock_structure', $opt);
}
$zwei   = (int) ($artSaetze['zwei'] ?? 0);
$drei   = (int) ($artSaetze['drei'] ?? 0);
$regal  = (int) ((new StockService())->createPlace('__Regal', $schrank, false, 0, false, $zwei)['refs']['ort'] ?? 0);
$faecher = (new StockService())->locationTree()->childrenOf($regal);
// F22 (BAU-1), Stefan 17.12.2026 «wie viele Plätze nutzen das»: the count of a type leads to the list of its places.
$_GET = ['page' => StockPage::PAGE, 'tab' => 'platzarten'];
$artenListe = (new StockPage())->render();
$_GET = ['page' => StockPage::PAGE, 'tab' => 'platzarten', 'typ' => (string) ($artSaetze['fach'] ?? 0)];
$artSeite = (new StockPage())->parts()['main'];
$pruefe($regal > 0 && str_contains($artenListe, 'typ=' . (int) ($artSaetze['fach'] ?? 0) . '#taxmod-stock-type-places') && str_contains($artSeite, 'id="taxmod-stock-type-places"') && preg_match('~tab=lagerstruktur(&amp;|&#038;)ort=' . (int) ($faecher[0] ?? 0) . '"~', $artSeite) === 1,
    'F22: a place type\'s count is a link to its places, listed on the type\'s page with a link each');
(new StockService())->moveLot($weLot, $weBox, $faecher[1] ?? 0, '1', '2026-11-13', 'D3 vorher');
$claim  = apply_filters('taxmod_claimed_fields', [], $regal, (int) $r['lo']);
try {
    (new StockService())->changePlaceKind($regal, $drei, '', '2026-11-13', 'D3 ohne Weg');
    $ohneWeg = false;
} catch (TaxmodStock\Core\StockError $e) {
    $ohneWeg = $e->reason === 'no_way_chosen';
}
$s      = new StockService();
$ohneWeg = $ohneWeg && $s->kindOf($regal) === $zwei && $s->locationTree()->childrenOf($regal) === $faecher;
$s->changePlaceKind($regal, $drei, TaxmodStock\Core\PlaceKindChange::WAY_FIT, '2026-11-13', 'D3 Art wechseln');
$s      = new StockService();
$neu    = $s->locationTree()->childrenOf($regal);
$pruefe(count($faecher) === 2 && isset($claim[(int) $arten['lo_art']]) && str_contains((string) $claim[(int) $arten['lo_art']]['url'], 'artwechsel=1') && $ohneWeg
    && $s->kindOf($regal) === $drei && count($neu) === 3 && array_intersect($neu, $faecher) === [] && ! $s->table('location')->has($faecher[0])
    && $s->ledger()->restAt($weLot, $neu[1]) === 1.0 && $s->ledger()->restAt($weLot, $faecher[1]) === 0.0,
    'D-1315: «Platzart ändern …» is claimed, refused without a way, then the new places stand, the stock moved 1:1 by an Umbuchung, the old places gone');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'lagerstruktur', 'ort' => (string) $regal, 'artwechsel' => '1'];
$html = (new StockPage())->render();
$pruefe(str_contains($html, 'value="artwechsel-' . $regal . '"') && preg_match('/id="taxmod-stock-kind-' . $regal . '"[^>]*checked/', $html) === 1 && ! preg_match('/name="way"[^>]*checked/', $html),
    'D-1315: the place opens with «Platzart ändern …» open, no way preselected');

// C1 (D-1320): «Bezugsquellen» live in the material's «Einkauf», in the modeller's controls (D-1250); saving writes only them.
$quellen = $apply([
    ['op' => 'create_node', 'ref' => 'fi', 'name' => '__Firmen', 'parent' => (string) $r['mat']],
    ['op' => 'create_node', 'ref' => 'qu', 'name' => '__Bezugsquellen', 'parent' => (string) $r['mat']],
    $field('qu_firma', '@qu', '__Firma', '@fi', 'aggregation', '0..1'),
    $field('qu_nr', '@qu', '__Nummer', 1175, 'composition', '0..1'),
    $field('qu_inhalt', '@qu', '__Packungsinhalt', 1173, 'composition', '0..1'),
    $field('m_quellen', (string) $r['mat'], '__Bezugsquellen', '@qu', 'aggregation', '0..*'),
])['refs'] ?? [];
$firma = isset($quellen['fi']) ? (int) ($apply([['op' => 'create_record', 'ref' => 'f', 'node' => (string) $quellen['fi'], 'values' => [(string) $r['label'] => '__Reichelt']]])['refs']['f'] ?? 0) : 0;
$opt = get_option('taxmod_stock_structure');
if (is_array($opt) && $firma > 0) {
    $opt['nodes']  += ['source' => (int) $quellen['qu'], 'firm' => (int) $quellen['fi']];
    $opt['fields'] += ['source_firm' => (int) $quellen['qu_firma'], 'source_number' => (int) $quellen['qu_nr'], 'lager_sources' => (int) $quellen['m_quellen'], 'source_content' => (int) $quellen['qu_inhalt']];
    update_option('taxmod_stock_structure', $opt);
}
// Kept for the API column below: the name $quellen is used again further down.
$c1Quellen = $quellen;
$minVorher = (new StockService())->things()->lagerOf($r['t1']) === null ? null : (new StockService())->table('lager')->first((int) (new StockService())->things()->lagerOf($r['t1']), (int) $r['m_min']);
try {
    (new StockService())->saveSources($r['t1'], [0 => [(string) $quellen['qu_firma'] => (string) $firma, (string) $quellen['qu_nr'] => 'ABC-1']]);
    $gespeichert = '';
} catch (Throwable $e) {
    $gespeichert = $e->getMessage();
}
$s      = new StockService();
$zeilen = $s->sourcesOf($s->things()->lagerOf($r['t1']));
$_GET   = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $r['t1'], 'view' => 'einkauf'];
$html   = (new StockPage())->render();
$_GET   = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $r['t1'], 'view' => 'lager'];
$lagerHtml = (new StockPage())->render();
$pruefe($gespeichert === '' && count($zeilen) === 1 && $zeilen[0]->number === 'ABC-1' && $zeilen[0]->firm === $firma
    && $s->table('lager')->first((int) $s->things()->lagerOf($r['t1']), (int) $r['m_min']) === $minVorher
    && str_contains($html, 'value="quellen"') && str_contains($html, 'name="quelle[0][part]"') && str_contains($html, 'quelle[1]') && ! str_contains($lagerHtml, '<h3>Bezugsquellen'),
    'C1: «Bezugsquellen» stand in «Einkauf» in the modeller\'s controls, saving writes only them' . ($gespeichert === '' ? '' : ': ' . $gespeichert));
$einheit = (new StockService())->unitWords([$r['t1']])[$r['t1']];
$pruefe(str_contains($html, '>Packungsinhalt</th>') && str_contains($html, 'taxmod-stock-unit">' . esc_html($einheit) . '</span>')
    && str_contains($html, 'placeholder="' . ($einheit === 'Stück' ? '1' : '—') . '"') && str_contains($html, 'Letzter Preis je ' . esc_html($einheit)),
    'D-1019: «Packungsinhalt» shows the material\'s base unit beside the number, empty means 1 only for «Stück»');

// C2: on request each source shows the supplier's current offer with its number (taxmod_supplier_offers).
$angebot = static fn (mixed $o, string $q): array => ['list' => $q === 'ABC-1' ? [['merchant' => '__Reichelt', 'number' => 'ABC-1', 'price' => '0.42', 'currency' => 'EUR', 'stock' => 7]] : [], 'errors' => []];
add_filter('taxmod_supplier_offers', $angebot, 10, 2);
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $r['t1'], 'view' => 'einkauf', 'angebote' => '1'];
$html = (new StockPage())->render();
// Stefan 13.12. («da passiert nix … kann man nicht suchen»): both ways «Angebote holen» explains itself; without a source number it
// searches by maker number / name and lists the hits below; «+ Zeile» has a tooltip.
$_GET     = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $r['t2'], 'view' => 'einkauf'];
$ohneNr   = (new StockPage())->render();
$_GET['angebote'] = '1';
// Stefan 13.12. «keine Preise»: a shop answering with price breaks only (Mouser) shows the single piece's price.
$staffel  = static fn (mixed $o, string $q): array => ['list' => [['merchant' => '__Mouser', 'number' => '650-X', 'breaks' => [[1, '0.37'], [10, '0.21']], 'currency' => 'EUR', 'stock' => 9], ['merchant' => '__Mouser', 'number' => '650-LEER', 'breaks' => [[1, '0.10']], 'currency' => 'EUR', 'stock' => 0],
    // AliExpress search: stock unknown (null) — stays in the list, shown «—» (Earth e2e 18.12.).
    ['merchant' => '__AliExpress', 'number' => '1005-UNBEK', 'breaks' => [[1, '0.20']], 'currency' => 'EUR', 'stock' => null]], 'errors' => []];
add_filter('taxmod_supplier_offers', $staffel, 20, 2);
$gesucht  = (new StockPage())->render();
remove_filter('taxmod_supplier_offers', $staffel, 20);
$knopf    = static fn (string $h): string => preg_match('/<(?:a|button)\b[^>]*>[^<]*Angebote holen[^<]*<\/(?:a|button)>/', $h, $m) === 1 ? $m[0] : '';
$zeileBtn = preg_match('/<a\b[^>]*>[^<]*\+ Zeile[^<]*<\/a>/', $html, $m) === 1 ? $m[0] : '';
remove_filter('taxmod_supplier_offers', $angebot, 10);
$pruefe(str_contains($html, '__Reichelt 0.42 EUR') && str_contains($html, 'Angebote holen'), 'C2: «Angebote holen» shows each source\'s current offer');
$pruefe((new StockService())->sourcesOf((new StockService())->things()->lagerOf($r['t2'])) === []
    && ! str_contains($knopf($ohneNr), 'disabled') && str_contains($knopf($ohneNr), 'title="Noch keine Bezugsquelle mit Nummer')
    && str_contains($knopf($html), 'title="Fragt die angebundenen Händler') && str_contains($gesucht, 'Gefundene Angebote') && str_contains($gesucht, 'Gesucht mit:') && str_contains($gesucht, '0.37 EUR') && ! str_contains($gesucht, '650-LEER') && str_contains($gesucht, '1 Treffer ohne Lagerbestand ausgeblendet')
    && str_contains($zeileBtn, 'title="Eine weitere leere Zeile'),
    'Stefan 13.12.: «Angebote holen» explains itself; without a source number it searches by maker number/name and lists the hits; «+ Zeile» has a tooltip');
$unbekZeile = preg_match('~1005-UNBEK.*?</tr>~s', $gesucht, $m) === 1 ? $m[0] : '';
$pruefe($unbekZeile !== '' && (bool) preg_match('~>—</td>\s*</tr>~', $unbekZeile) && ! str_contains($gesucht, '650-LEER'),
    'e2e 18.12. (AliExpress): a hit without a stock figure stays in «Gefundene Angebote» and shows «—»; stock 0 stays hidden');
$pruefe(StockService::searchableName('Rückstellsicherung (PTC) · 500 mA · 1812') === 'PTC 500mA 1812' && StockService::searchableName('10 kΩ · ±1 % · 0207') === '10k 1% 0207'
    && StockService::searchableName('Sicherung · 1,1 A') === 'Sicherung 1.1A',
    'Stefan 13.12. (Mouser «Invalid Character»): the search name has no brackets, no words outside ASCII, a decimal point');

// D-1337/D-1338: «Kurzzeichen erzeugen» from the kinds' Kürzel, typed ones stay; the place's colour, else its kind's.
$kz = $apply([
    $field('pt_kurz', (string) $arten['pt'], '__Kürzel', 1175, 'composition', '0..1'),
    $field('lo_kurz', (string) $r['lo'], '__Kurzzeichen', 1175, 'composition', '0..1'),
    ['op' => 'create_node', 'ref' => 'fa', 'name' => '__Farben', 'parent' => (string) $r['lo']],
    $field('lo_farbe', (string) $r['lo'], '__Farbe', '@fa', 'aggregation', '0..*'),
    $field('pt_farbe', (string) $arten['pt'], '__Farbe', '@fa', 'aggregation', '0..*'),
])['refs'] ?? [];
$farben = isset($kz['fa']) ? $apply([
    ['op' => 'create_record', 'ref' => 'blau', 'node' => (string) $kz['fa'], 'values' => [$lbl => '__Blau']],
    ['op' => 'create_record', 'ref' => 'rot', 'node' => (string) $kz['fa'], 'values' => [$lbl => '__Rot']],
])['refs'] ?? [] : [];
$opt = get_option('taxmod_stock_structure');
if (is_array($opt) && isset($farben['rot'])) {
    $opt['fields'] += ['type_short' => (int) $kz['pt_kurz'], 'location_short' => (int) $kz['lo_kurz'], 'location_colour' => (int) $kz['lo_farbe'], 'type_colour' => (int) $kz['pt_farbe']];
    update_option('taxmod_stock_structure', $opt);
}
$neu = (new StockService())->locationTree()->childrenOf($regal);
$apply([
    ['op' => 'set_values', 'record' => (string) $drei, 'values' => [(string) $kz['pt_kurz'] => 'R', (string) $kz['pt_farbe'] => ['values' => [(string) $farben['blau']]]]],
    ['op' => 'set_values', 'record' => (string) $artSaetze['fach'], 'values' => [(string) $kz['pt_kurz'] => 'F']],
    ['op' => 'set_values', 'record' => (string) ($neu[2] ?? 0), 'values' => [(string) $kz['lo_kurz'] => 'X9', (string) $kz['lo_farbe'] => ['values' => [(string) $farben['rot']]]]],
]);
$vorschlag = (new StockService())->shortProposals($regal);
(new StockService())->fillShortMarks($regal);
$s = new StockService();
$t = $s->locationTree();
$pruefe($vorschlag === [$regal => 'R1', $neu[0] => 'R1-F1', $neu[1] => 'R1-F2'] && $t->shortOf($neu[1]) === 'R1-F2' && $t->shortOf($neu[2]) === 'X9'
    && $s->coloursOf($regal) === ['colours' => ['__Blau'], 'inherited' => true] && $s->coloursOf($neu[2]) === ['colours' => ['__Rot'], 'inherited' => false],
    'D-1337/D-1338: short marks proposed from the Kürzel along the path, a typed one stays; a place\'s own colour, else its kind\'s');

// C5 (D-1320): a demand on its own page; ticked positions move together into a new demand, keeping their ids. The checkbox is found by name and value in any attribute order (D-1504, PR-9).
$s       = new StockService();
$offene  = array_values(array_filter($s->table('order')->ids(), static fn (int $o): bool => $s->purchasing()->isDemand($o, $s->table('order')) && count($s->table('order')->all($o, $r['o_pos'])) > 0));
$quelleB = $offene[0] ?? 0;
$posB    = array_map('intval', $s->table('order')->all($quelleB, $r['o_pos']));
$_GET    = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'bedarf' => (string) $quelleB];
$seite   = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
$antwort = $posB === [] ? [] : (new StockService())->moveDemandLines($quelleB, [$posB[0]], null, '__C5 Rest');
$s       = new StockService();
$neuB    = (int) ($antwort['refs']['b1'] ?? 0);
$pruefe($quelleB > 0 && str_contains($seite, 'Bedarf – ') && preg_match('/<input(?=[^>]*\\bname="positions\\[\\]")(?=[^>]*\\bvalue="' . preg_quote((string) ($posB[0] ?? ''), '/') . '")[^>]*>/', $seite) === 1 && str_contains($seite, 'Verschieben nach')
    && $neuB > 0 && $s->table('order')->all($neuB, $r['o_pos']) === [(string) $posB[0]] && ! in_array((string) $posB[0], $s->table('order')->all($quelleB, $r['o_pos']), true),
    'C5: a demand has its own page; ticked positions move into a new demand, keeping their ids');

// D-1342 (QK status): untested from production, one lot per piece, each blocked — shown with a red ⊘ — until its result.
$qk = $apply([
    ['op' => 'create_node', 'ref' => 'zu', 'name' => '__Zustand', 'parent' => (string) $r['mat'], 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'zu_un', 'name' => '__ungetestet', 'parent' => '@zu', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'zu_ok', 'name' => '__funktioniert', 'parent' => '@zu', 'class' => 'Constant'],
    $field('l_zust', (string) $r['lot'], '__Zustand', '@zu', 'aggregation', '0..1'),
])['refs'] ?? [];
$opt = get_option('taxmod_stock_structure');
if (is_array($opt) && isset($qk['l_zust'])) {
    $opt['fields'] += ['lot_condition' => (int) $qk['l_zust']];
    $opt['values'] += ['condition_untested' => (int) $qk['zu_un'], 'test_ok' => (int) $qk['zu_ok']];
    update_option('taxmod_stock_structure', $opt);
}
$qkVorgang = apply_filters(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$platine => 2], 'title' => 'QK zwei', 'date' => '2026-11-13']);
$s       = new StockService();
$qkLots  = array_values(array_filter($s->ledger()->lotsOf($platine), static fn (int $l): bool => (string) $s->table('lot')->first($l, (int) $qk['l_zust']) === (string) $qk['zu_un'] && $s->ledger()->restAt($l, $schrank) > 0.0));
try {
    (new StockService())->moveLot($qkLots[0] ?? 0, $schrank, $weBox, '1', '2026-11-13', 'QK');
    $gesperrt = false;
} catch (TaxmodStock\Core\StockError $e) {
    $gesperrt = $e->reason === 'lot_blocked';
}
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $platine, 'view' => 'bestand'];
$html = (new StockPage())->render();
$apply([['op' => 'set_values', 'record' => (string) ($qkLots[0] ?? 0), 'values' => [(string) $qk['l_zust'] => (string) $qk['zu_ok']]]]);
try {
    (new StockService())->moveLot($qkLots[0] ?? 0, $schrank, $weBox, '1', '2026-11-13', 'QK frei');
    $frei = true;
} catch (TaxmodStock\Core\StockError $e) {
    $frei = false;
}
$pruefe(is_int($qkVorgang) && count($qkLots) === 2 && $gesperrt && str_contains($html, 'taxmod-stock-blocked') && $frei && (new StockService())->blockedLots($qkLots) === [$qkLots[1]],
    'D-1342: two untested boards are two blocked lots with a red ⊘; a test result frees one, it moves');

// Stefan 23.12. (order 141164, lot 138191 «ungetestet» shown as «frei»): a blocked lot is never free at its place — the
// picker and the staging read it as blocked with its reason; freed by its result it counts as free again.
$gesperrtDa = static fn (): array => array_column((new StockService())->blockedStockByPlace([$platine])[$platine][$schrank] ?? [], 'reason', 'lot');
$freiDa     = static fn (): float => (new StockService())->freeStockByPlace([$platine])[$platine][$schrank] ?? 0.0;
$vorher     = [$freiDa(), $gesperrtDa(), apply_filters(TaxmodStock\WordPress\Plugin::BLOCKED_PLACES_OF, null, ['things' => [$platine]])];
$apply([['op' => 'set_values', 'record' => (string) ($qkLots[1] ?? 0), 'values' => [(string) $qk['l_zust'] => (string) $qk['zu_ok']]]]);
$nachher    = [$freiDa(), $gesperrtDa()];
$apply([['op' => 'set_values', 'record' => (string) ($qkLots[1] ?? 0), 'values' => [(string) $qk['l_zust'] => (string) $qk['zu_un']]]]);
$pruefe(($vorher[1][$qkLots[1] ?? 0] ?? '') === 'untested' && is_array($vorher[2]) && isset($vorher[2][$platine][$schrank])
    && ! isset($nachher[1][$qkLots[1] ?? 0]) && abs($nachher[0] - $vorher[0] - 1.0) < 0.000001 && $freiDa() === $vorher[0],
    'Stefan 23.12.: an untested lot is not free at its place but listed blocked with its reason; its result frees it');

// Prüftor 23.12.: reserving at a place takes only the free lot next to the blocked one; asking more than the free part names
// the blocked lot (lot_blocked) and books nothing.
$zurueckHin = (new StockService())->moveLot($qkLots[0] ?? 0, $weBox, $schrank, '1', '2026-11-13', 'QK zurück');
$freiHier   = $freiDa();
$res        = (new StockService())->reserveRows($auftrag, '2026-12-31', [new TaxmodStock\Core\ReservationRow($platine, '1')], '2026-11-13', 'QK reservieren', [0 => $schrank]);
$resLots    = array_values(array_filter(array_column((new StockService())->reservationsOf([$auftrag])[$auftrag] ?? [], 'lot')));
$resAct     = (int) ($res['act'] ?? 0);
$vorRes     = count((new StockService())->reservationsOf([$auftrag])[$auftrag] ?? []);
try {
    (new StockService())->reserveRows($auftrag, '2026-12-31', [new TaxmodStock\Core\ReservationRow($platine, (string) ($freiHier + 1))], '2026-11-13', 'QK zu viel', [0 => $schrank]);
    $zuViel = 'gebucht';
} catch (TaxmodStock\Core\StockError $e) {
    $zuViel = $e->reason;
}
$nachRes = count((new StockService())->reservationsOf([$auftrag])[$auftrag] ?? []);
if ($resAct > 0) {
    $apply([['op' => 'undo_act', 'act' => $resAct]]);
}
$pruefe($freiHier >= 1.0 && $resAct > 0 && $resLots !== [] && ! in_array($qkLots[1] ?? 0, array_map('intval', $resLots), true)
    && $zuViel === 'lot_blocked' && $nachRes === $vorRes,
    'Prüftor 23.12.: reserving at a place takes the free lot, never the blocked one beside it; more than is free names the blocked lot and books nothing');

// D-1419: the production's step «Test» — the result of ticked lots through one filter, one act, undone by its number;
// «Verschrotten …» books the lots out as «Defekt/Ausschuss» with their report «defekt»; the «In Test» list shows the same lots.
$qk2 = $apply([
    ['op' => 'create_node', 'ref' => 'zu_te', 'name' => '__teilweise OK', 'parent' => (string) $qk['zu'], 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'zu_wa', 'name' => '__Wartung nötig', 'parent' => (string) $qk['zu'], 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'zu_de', 'name' => '__defekt', 'parent' => (string) $qk['zu'], 'class' => 'Constant'],
    $field('l_am', (string) $r['lot'], '__Getestet am', 1183, 'composition', '0..1'),
    $field('l_bef', (string) $r['lot'], '__Testbefund', 1175, 'composition', '0..1'),
])['refs'] ?? [];
$opt = get_option('taxmod_stock_structure');
if (is_array($opt) && isset($qk2['l_am'])) {
    $opt['fields'] += ['lot_tested_on' => (int) $qk2['l_am'], 'lot_test_note' => (int) $qk2['l_bef']];
    $opt['values'] += ['test_partial' => (int) $qk2['zu_te'], 'test_maintenance' => (int) $qk2['zu_wa'], 'test_defect' => (int) $qk2['zu_de']];
    update_option('taxmod_stock_structure', $opt);
}
apply_filters(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, null, ['reference' => $auftrag, 'place' => $schrank, 'lines' => [$platine => 3], 'title' => 'D-1419 drei', 'date' => '2026-11-17']);
$s       = new StockService();
$neu3    = array_values(array_filter($s->ledger()->lotsOf($platine), static fn (int $l): bool => (string) $s->table('lot')->first($l, (int) $qk['l_zust']) === (string) $qk['zu_un'] && $s->ledger()->restAt($l, $schrank) > 0.0 && $l !== ($qkLots[1] ?? 0)));
$imTest  = (new TaxmodStock\WordPress\InboundService($s))->lotsToTest();
$act     = apply_filters(TaxmodStock\WordPress\Plugin::TEST_RESULT, null, ['lots' => array_slice($neu3, 0, 2), 'result' => 'passed', 'note' => '', 'date' => '2026-11-17']);
$s       = new StockService();
$nachOk  = $s->blockedLots($neu3);
$zurueck = is_int($act) && $act > 0 ? $apply([['op' => 'undo_act', 'act' => $act]]) : null;
$wieder  = (new StockService())->blockedLots($neu3);
$falsch  = apply_filters(TaxmodStock\WordPress\Plugin::TEST_RESULT, null, ['lots' => [$neu3[0] ?? 0], 'result' => 'vielleicht', 'date' => '2026-11-17']);
$pruefe(count($neu3) === 3 && array_diff($neu3, $imTest) === [] && is_int($act) && $act > 0 && $nachOk === [$neu3[2]]
    && is_array($zurueck) && count($wieder) === 3 && $falsch instanceof WP_Error,
    'D-1419: «Test bestanden» for two ticked boards frees them in one act, its undo blocks them again; the «In Test» list holds the same lots');
$fail    = apply_filters(TaxmodStock\WordPress\Plugin::TEST_RESULT, null, ['lots' => [$neu3[0] ?? 0], 'result' => 'failed', 'note' => 'Kurzschluss', 'date' => '2026-11-17']);
$s       = new StockService();
$befund  = (string) $s->table('lot')->first($neu3[0] ?? 0, (int) $qk2['l_bef']);
$zustand = (string) $s->table('lot')->first($neu3[0] ?? 0, (int) $qk['l_zust']);
$schrott = apply_filters(TaxmodStock\WordPress\Plugin::SCRAP_LOTS, null, ['lots' => [$neu3[1] ?? 0], 'reference' => $auftrag, 'reason' => 'Ausschuss Fertigung: verbrannt', 'title' => 'Ausschuss', 'date' => '2026-11-17']);
$s       = new StockService();
$pruefe(is_int($fail) && $befund === 'Kurzschluss' && $zustand === (string) $qk2['zu_de'] && is_int($schrott)
    && $s->ledger()->restOf($neu3[1] ?? 0) === 0.0 && (string) $s->table('lot')->first($neu3[1] ?? 0, (int) $qk['l_zust']) === (string) $qk2['zu_de']
    && (string) $s->table('transaction')->first($schrott, $s->structure()->field('transaction_kind')) === (string) $s->structureWithKinds()->value('kind_scrap'),
    'D-1419: «Test nicht bestanden» sets «defekt» with the note; «Verschrotten» books the untested board out as «Defekt/Ausschuss», its report «defekt», one act');
$tl = apply_filters(TaxmodStock\WordPress\Plugin::TEST_LOTS, null, ['reference' => $auftrag]);
$pruefe(is_array($tl) && ($tl[$neu3[0] ?? 0]['state'] ?? '') === 'failed' && ($tl[$neu3[0] ?? 0]['note'] ?? '') === 'Kurzschluss' && ($tl[$neu3[0] ?? 0]['tested_on'] ?? '') === '2026-11-17'
    && ($tl[$neu3[1] ?? 0]['state'] ?? '') === 'scrapped' && ($tl[$neu3[1] ?? 0]['quantity'] ?? -1) === 0.0
    && ($tl[$neu3[2] ?? 0]['state'] ?? '') === 'untested' && ($tl[$neu3[2] ?? 0]['place'] ?? 0) === $schrank && ($tl[$neu3[2] ?? 0]['thing'] ?? 0) === $platine,
    'D-1419: taxmod_stock_test_lots names each board of the order with material, place, rest and its state from the test report');

$pruefe(apply_filters('taxmod_stock_test_place', null) === (int) ((new StockService())->testSettings([])->place ?? 0) || apply_filters('taxmod_stock_test_place', null) === 0, 'D-1342: taxmod_stock_test_place answers the place «Test», 0 without');

// D-1357: the Lager's searches take the one rule from the modeller; the core gets it handed in, never a copy of its own.
$quelle = static fn (string $datei): string => (string) file_get_contents(dirname(__DIR__, 2) . '/src/' . $datei);
// Changed with D-1467 (his word 2026-11-18 22:49 «in dialogen bitte immer inline»): the modeller stands every chooser in a
// dialog as a tree; the Lager asks for none itself, so a form outside a dialog keeps the field with its tree button.
$pruefe(! preg_match('/inline:\s*true/', $quelle('WordPress/Admin/StockPage.php') . $quelle('WordPress/Admin/InboundPage.php')), 'D-1467: the Lager asks for no inline chooser; in a dialog the modeller stands it, outside the button stays');

// His report 2026-11-21 16:55 «speichert man material eigenschaften springt er aus dem editionsmodus raus»: saving the
// material's editor comes back to the editor.
$pruefe(str_contains($quelle('WordPress/Admin/StockPage.php'), "apply_filters('taxmod_record_editor', '', \$thing, \$this->thingUrl(\$thing, 'bearbeiten'),"), 'saving a material\'s properties stays in edit mode');

// Changed with D-1440: the old order list of «Einbuchen» and its search are gone; the material list keeps its own.
$pruefe(substr_count($quelle('WordPress/Admin/StockPage.php'), 'Wildcard::matches(...)') >= 1 && str_contains($quelle('WordPress/Admin/ContactsPage.php'), 'Wildcard::matches(...)')
    && ! str_contains($quelle('Core/StockList.php'), 'mb_stripos') && ! str_contains($quelle('Core/Contacts.php'), 'str_contains'), 'D-1357: stock and contact search use «*» through Wildcard, the core holds no rule of its own');

// D-1368 (ergänzt D-1337), his report 2026-11-14 «das r1 wird nicht erzeugt … und er setzt es auf b6»: the next number follows
// the highest one typed, the prefix is the mark above, a place without a kind gets none.
$baum = new \TaxmodStock\Core\LocationTree([1 => 'R1 Regal 1', 2 => 'R1-F1 Fach 1', 3 => 'R1-F1-B6 Din', 4 => 'Pinheader', 5 => 'Ablage'], [2 => 1, 3 => 2, 4 => 2, 5 => 2],
    titles: [1 => 'Regal 1', 2 => 'Fach 1', 3 => 'Din'], shorts: [1 => 'R1', 2 => 'R1-F1', 3 => 'R1-F1-B6']);
$arten = [1 => 10, 2 => 20, 3 => 40, 4 => 40];
$pruefe(\TaxmodStock\Core\ShortMarks::proposed(4, $baum, $arten, [10 => 'R', 20 => 'F', 40 => 'B']) === 'R1-F1-B7'
    && \TaxmodStock\Core\ShortMarks::proposed(5, $baum, $arten, [10 => 'R', 20 => 'F', 40 => 'B']) === '', 'D-1368: siblings typed up to B6 make the next proposal B7; a place without a kind gets none');

// D-1095, his word «order fehlt wird nach name sortier»: a place with its own rank stands first among its siblings, the rest by
// short mark and name; dragged above or below a sibling, the level is renumbered in one write and the tree drops before/after.
$baum = new \TaxmodStock\Core\LocationTree([1 => 'A1 Alex', 2 => 'A1-S1 Schublade', 3 => 'A1-S2 Schublade', 4 => 'A1-S3 Schublade'], [2 => 1, 3 => 1, 4 => 1], orders: [4 => 1]);
$pruefe($baum->childrenOf(1) === [4, 2, 3] && $baum->orderOf(2) === null && array_column($baum->ordered(), 0) === [1, 4, 2, 3],
    'D-1095: a place with its own rank stands first among its siblings, the others follow by short mark and name');
$pruefe(str_contains($quelle('WordPress/StockService.php'), 'public function rankPlace(') && str_contains($quelle('WordPress/Admin/StockPage.php'), "'rank_drop'")
    && str_contains($quelle('WordPress/Admin/StockPage.php'), "'reihenfolge'  => \$this->stock->rankPlace("), 'D-1095: «davor»/«danach» in the place tree reorders the level through rankPlace');

// D-1127: the reservations list offers its row action «Stornieren» for every ticked reservation in the shared bulk bar.
$pruefe(str_contains($quelle('WordPress/Admin/StockPage.php'), "'reservierungensammelstorno' => \$this->cancelReservations(")
    && str_contains($quelle('WordPress/Admin/StockPage.php'), "'taxmod-stock-reservations-storno' => [__('Cancel booking …'"), 'D-1127: «Stornieren …» over the ticked reservations, in the shared bulk bar');

// D-1381, his words 2026-11-15 «ein bestand der unterbestände hat», card «Beides»: a sub-lot names its set lot; the set's
// Bestand lists what each set lot holds against the set's wanted content, the sub-lot links back to its set.
$setNeu = $apply([
    ['op' => 'create_node', 'ref' => 'sinh', 'name' => '__Set-Inhalt', 'parent' => (string) $r['mat']],
    ['op' => 'add_field', 'ref' => 'sinh_mat', 'node' => '@sinh', 'target' => 402, 'name' => '__Material', 'kind' => 'aggregation', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'sinh_menge', 'node' => '@sinh', 'target' => 1173, 'name' => '__Menge', 'kind' => 'composition', 'multiplicity' => '1..1'],
    ['op' => 'add_field', 'ref' => 'sinh_feld', 'node' => (string) $r['mat'], 'target' => '@sinh', 'name' => '__Set-Inhalt', 'kind' => 'composition', 'multiplicity' => '0..*'],
    ['op' => 'add_field', 'ref' => 'ausset', 'node' => (string) $r['lot'], 'target' => (string) $r['lot'], 'name' => '__aus Set', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
])['refs'] ?? [];
$opt = get_option('taxmod_stock_structure');
$vor = $opt;
if (is_array($opt) && isset($setNeu['ausset'])) {
    $opt['nodes']['set_content']            = (int) $setNeu['sinh'];
    $opt['fields']['lager_set_content']     = (int) $setNeu['sinh_feld'];
    $opt['fields']['set_content_thing']     = (int) $setNeu['sinh_mat'];
    $opt['fields']['set_content_quantity']  = (int) $setNeu['sinh_menge'];
    $opt['fields']['lot_from_set']          = (int) $setNeu['ausset'];
    update_option('taxmod_stock_structure', $opt);
}
$s       = new StockService();
$kopfLos = (int) ($s->ledger()->lotsOf($r['t1'])[0] ?? 0);
$unter   = 0;
foreach ($s->table('lot')->ids() as $l) {
    $unter = $unter ?: ((int) $s->table('lot')->first($l, $s->structure()->field('lot_thing')) !== $r['t1'] && $s->ledger()->restOf($l) > 0.0 ? $l : 0);
}
$unterDing = (int) $s->table('lot')->first($unter, $s->structure()->field('lot_thing'));
$apply([['op' => 'set_values', 'record' => (string) $unter, 'values' => [(string) ($setNeu['ausset'] ?? 0) => (string) $kopfLos]]]);
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $unterDing, 'view' => 'bestand'];
$html = (new StockPage())->render();
// D-1703: the lot's number is drawn by the one object number (ObjectNumber::link), letter and tooltip from the registered kind.
$pruefe(preg_match('/aus Set <a [^>]*href="[^"]*#taxmod-stock-lot-' . $kopfLos . '"[^>]*>P-' . $kopfLos . '<\/a>/', $html) === 1, 'D-1381: a sub-lot links to the set lot it came from');
$_GET = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $r['t1'], 'view' => 'bestand'];
$html = (new StockPage())->render();
$pruefe($kopfLos > 0 && $unter > 0 && str_contains($html, 'Inhalt von Set-Posten P-' . $kopfLos) && preg_match('/#taxmod-stock-lot-' . $unter . '"[^>]*>P-' . $unter . '<\/a>/', $html) === 1 && str_contains($html, 'nicht im Set'),
    'D-1381: the set\'s Bestand shows what its set lot holds, the sub-lot linked, a kind not wanted marked «nicht im Set»');
$setTab = (string) strstr((string) strstr($html, 'Inhalt von Set-Posten P-' . $kopfLos), '</table>', true);
$zeile  = (string) strstr((string) strstr($setTab, '<tbody>'), '</tr>', true);
$wort   = $s->things()->word($unterDing);
$pruefe($wort !== '' && str_contains($zeile, '>' . esc_html($wort) . '</a>') && substr_count($zeile, '<td') === 6,
    'D-1381: a set row names each material by its own label, not only the one the view is scoped to, and fills the row to the «Actions» column');
$apply([['op' => 'set_values', 'record' => (string) $unter, 'values' => [(string) ($setNeu['ausset'] ?? 0) => '']]]);
update_option('taxmod_stock_structure', $vor);

// D-1382: a correction over MCP runs through the inventory's own booking — a line on an existing lot, a new lot at its
// place with its purchase; refused whole without a note or with an unknown place, the error naming the row.
$s        = new StockService();
$korrLos  = (int) ($s->ledger()->lotsOf($r['t1'])[0] ?? 0);
$korrOrt  = (int) array_key_first(array_filter($s->ledger()->placesOf($korrLos), static fn (float $q): bool => $q > 0.0) ?: [$s->ledger()->homeOf($korrLos) => 0]);
$vorher   = $s->ledger()->restOf($korrLos);
$vorAnz   = count($s->ledger()->lotsOf($r['t1']));
$ability  = wp_get_ability(TaxmodStock\WordPress\CorrectionAbility::NAME);
$ohne     = $ability?->execute(['note' => ' ', 'rows' => [['lot' => $korrLos, 'place' => $korrOrt, 'quantity' => '1']]]);
$falsch   = $ability?->execute(['note' => 'Prüfung', 'rows' => [['lot' => $korrLos, 'place' => $korrOrt, 'quantity' => '1'], ['thing' => $r['t1'], 'place' => 999999999, 'quantity' => '1']]]);
$s        = new StockService();
$unberuehrt = abs($s->ledger()->restOf($korrLos) - $vorher) < 1e-9 && count($s->ledger()->lotsOf($r['t1'])) === $vorAnz;
$gebucht  = $ability?->execute(['note' => 'D-1381: Set-Kopf wiederhergestellt', 'date' => '2026-11-15', 'rows' => [['lot' => $korrLos, 'place' => $korrOrt, 'quantity' => '1'], ['thing' => $r['t1'], 'place' => $korrOrt, 'quantity' => '1', 'value' => '0']]]);
$s        = new StockService();
$pruefe($ability !== null && $ohne instanceof WP_Error && $falsch instanceof WP_Error && str_contains($falsch->get_error_message(), 'row 2') && $unberuehrt
    && is_array($gebucht) && abs($s->ledger()->restOf($korrLos) - ($vorher + 1)) < 1e-9 && count($s->ledger()->lotsOf($r['t1'])) === $vorAnz + 1,
    'D-1382: taxmod-stock/book-correction books +1 on a lot and a new lot through the inventory booking; without a note or with an unknown place nothing is booked, the error names the row' . ($gebucht instanceof WP_Error ? ': ' . $gebucht->get_error_message() : ''));

// Prüftor 2026-11-20 (Stefan's THT box): an Umbuchung over MCP is the Lager's own Vorgang «Umbuchung» (D-1233) — all rows checked
// first, all or nothing, the error naming the row; empty quantity moves all that lies there.
$s       = new StockService();
$nach    = (int) array_key_first(array_diff_key($s->places(), [$korrOrt => true]));
$daVor   = $s->ledger()->restAt($korrLos, $korrOrt);
$umbuch  = wp_get_ability(TaxmodStock\WordPress\TransferAbility::NAME);
$zuviel  = $umbuch?->execute(['note' => 'Prüfung', 'rows' => [['lot' => $korrLos, 'from' => $korrOrt, 'to' => $nach, 'quantity' => '1'], ['lot' => $korrLos, 'from' => $korrOrt, 'to' => $nach, 'quantity' => (string) ($daVor + 5)]]]);
$s       = new StockService();
$still   = abs($s->ledger()->restAt($korrLos, $korrOrt) - $daVor) < 1e-9;
$eins    = $umbuch?->execute(['note' => 'Prüfung', 'date' => '2026-11-20', 'rows' => [['lot' => $korrLos, 'from' => $korrOrt, 'to' => $nach, 'quantity' => '1']]]);
$s       = new StockService();
$einsOk  = abs($s->ledger()->restAt($korrLos, $korrOrt) - ($daVor - 1)) < 1e-9;
$rest    = $umbuch?->execute(['note' => 'Prüfung zurück', 'date' => '2026-11-20', 'rows' => [['lot' => $korrLos, 'from' => $nach, 'to' => $korrOrt]]]);
$s       = new StockService();
$pruefe($umbuch !== null && $zuviel instanceof WP_Error && str_contains($zuviel->get_error_message(), 'row 2') && $still && is_array($eins) && $einsOk
    && is_array($rest) && abs($s->ledger()->restAt($korrLos, $korrOrt) - $daVor) < 1e-9 && $s->ledger()->restAt($korrLos, $nach) < 1e-9 && $umbuch->execute(['note' => ' ', 'rows' => [['lot' => $korrLos, 'from' => $korrOrt, 'to' => $nach]]]) instanceof WP_Error,
    'taxmod-stock/book-transfer moves 1 there and, without a quantity, all of it back, as Vorgang «Umbuchung»; too much in row 2 books nothing and names the row; no note, no booking' . ($eins instanceof WP_Error ? ': ' . $eins->get_error_message() : ''));

// D-1385, his wish 2026-11-15 «im menü bestand unten suchmaske für material»: the search under «Bestand» finds «µ» and «u»
// alike, the number from the label opens the material, each hit with its stock — and it stands in the navigation.
$s       = new StockService();
$lblFeld = (string) $s->structure()->field('label');
$altName = (string) ($s->recordLabels([$r['t1']])[$r['t1']] ?? '');
$apply([['op' => 'set_values', 'record' => (string) $r['t1'], 'values' => [$lblFeld => '__47 µF Suchelko']]]);
$s       = new StockService();
$ids     = static fn (array $hits): array => array_column($hits, 'id');
$mitMy   = $ids($s->searchThings('47 µF Suchelko'));
$mitU    = $ids($s->searchThings('47uf suchelko'));
$perNr   = $s->withStock($s->searchThings('M-' . $r['t1']));
$_GET    = ['page' => StockPage::PAGE, 'tab' => 'material'];
$navi    = TaxmodStock\WordPress\Admin\LogisticsShell::wrap(StockPage::PAGE, '<div></div>');
$_GET    = ['page' => TaxmodStock\WordPress\Admin\Pages::COCKPIT, TaxmodStock\WordPress\Admin\CockpitPage::AREA => 'stock'];
$seite   = (new TaxmodStock\WordPress\Admin\CockpitPage())->render();
$pruefe(in_array($r['t1'], $mitMy, true) && in_array($r['t1'], $mitU, true) && ($perNr[0]['id'] ?? 0) === $r['t1']
    && ($perNr[0]['quantity'] ?? '') === rtrim(rtrim(number_format($s->ledger()->stockOf($r['t1']), 3, ',', ''), '0'), ',')
    && str_contains($seite, 'id="taxmod-material-search"') && str_contains($seite, 'stock=1') && ! str_contains($navi, 'taxmod-material-search"'),
    'D-1385: the material search on the page «Bestand» opens (not in the navigation) finds «µ» and «u» alike, the label number finds the material first, each hit with its stock');
$apply([['op' => 'set_values', 'record' => (string) $r['t1'], 'values' => [$lblFeld => $altName]]]);

// D-1387 (asked by the manufacturing 2026-11-15): the material search as a picker for another module's dialog — prefilled,
// the preferred materials first, several on one page, the choice as fields; the preferred hits name each material.
// D-1602 (Stefan 30.11. 19:34): the picker picks a stock — material and place; the amount is the module's, so no quantity field.
$pk1  = (string) apply_filters('taxmod_stock_material_picker', '', ['key' => 'pos1', 'name' => 'wahl[1]', 'term' => 'BC327', 'preferred' => [$r['t1']]]);
$pk2  = (string) apply_filters('taxmod_stock_material_picker', '', ['key' => 'pos2', 'name' => 'wahl[2]']);
$pkHt = (new StockService())->thingHits([$r['t1'], 999999999]);
// D-1619 (Stefan 01.12. «überall nur einen Dialog»): the picker is a button of the modeller's one tree dialog — its own field, hit
// list and tree are gone, the checks below follow the new target state (PR-9). The search address carries stock, the preferred, where.
$pickerSource = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/MaterialPicker.php');
$pruefe(str_contains($pk1, 'data-browse-term="BC327"') && str_contains($pk1, 'name="wahl[1][thing]"') && str_contains($pk1, 'name="wahl[1][place]"') && ! str_contains($pk1, 'name="wahl[1][quantity]"')
    && str_contains($pk1, 'preferred=' . $r['t1']) && str_contains($pk1, 'action=' . StockPage::THING_SEARCH) && str_contains($pk1, 'stock=1') && str_contains($pk1, 'where=1')
    && str_contains($pk2, 'id="taxmod-material-pick-pos2"') && count($pkHt) === 1 && $pkHt[0]['id'] === $r['t1'],
    'D-1387/D-1602/D-1619: the picker opens the tree dialog with the plain name as search text, the preferred materials first, material and place as fields (no quantity), several on one page');
// Stefan 20.11. 20:39 («Aus Bestand wählen» soll den Material-Baum zeigen), D-1619: each picker opens the one tree dialog with the
// stock's branch, the words once per page; a stock chosen there fills its fields and is said on as before.
$pruefe(str_contains($pk1, 'class="taxmod-record-pick taxmod-record-browse-only"') && str_contains($pk2, 'class="taxmod-record-pick taxmod-record-browse-only"')
    && str_contains($pk1, 'data-browse-choose="stock"') && str_contains($pk1, 'data-record-branch=') && str_contains($pk1, 'action=' . StockPage::THING_BRANCH)
    && str_contains($pickerSource, 'static $drawn = false;') && str_contains($pickerSource, 'document.addEventListener("taxmod-record-stock"') && str_contains($pickerSource, 'public const OPENS_TREE = true;'),
    'Aus Bestand wählen: every picker opens the one tree dialog with the stock\'s tree, its words drawn once, its choice heard');
// D-1590 (3), his answer 29.11. «1-4 ok»: the chooser opens with chips from the position — the parts of its material's computed name,
// each removable (now in the tree dialog, D-1619); a plain name stays the search text.
$pk3 = (string) apply_filters('taxmod_stock_material_picker', '', ['key' => 'pos3', 'name' => 'wahl[3]', 'term' => '1 kΩ · ±1 % · 0603']);
$pruefe(str_contains($pk3, 'data-chips="' . esc_attr((string) wp_json_encode(['1 kΩ', '±1 %', '0603'], JSON_UNESCAPED_UNICODE)) . '"') && ! str_contains($pk3, 'data-browse-term=')
    && ! str_contains($pk1, 'data-chips=') && str_contains($pk1, 'data-browse-term="BC327"'),
    'D-1590: a computed name opens the picker with one chip per part and an empty field; a plain name stays the search text');
// Live-Check 41/43 under D-1619: chips above the round field and one search field — the modeller's dialog draws them; the picker
// draws neither its own field nor its own chips nor a second tree.
$pruefe(! str_contains($pk3, 'taxmod-material-search-input') && ! str_contains($pk3, 'taxmod-material-search-chips') && ! str_contains($pk3, 'taxmod-material-search-tree'),
    'Live-Check 41/43: the picker draws no search field, chips or tree of its own — the one tree dialog has them');
$pruefe($lmWord !== '' && in_array($r['lm'], array_column((new StockService())->chipHits([$lmWord], ''), 'id'), true) && (new StockService())->chipHits([$lmWord, 'zzkeinteil'], '') === [],
    'D-1590: under chips a hit keeps every chip as a whole part of its name; nothing fitting gives no hit, no chip is dropped');

// D-1139 (CD-7), asked by the manufacturing 2026-11-15: presentInEach reads once for many boxes and says for each what presentIn says.
$s      = new StockService();
$kisten = array_values(array_slice(array_keys($s->places()), 0, 3));
$jede   = $s->presentInEach($kisten);
$pruefe($kisten !== [] && array_filter($kisten, static fn (int $k): bool => ($jede[$k] ?? null) != (new StockService())->presentIn($k)) === [] && $s->presentInEach([]) === [],
    'D-1139: presentInEach gives each box what presentIn gives for it, one read for all');

// D-1408 (modeller live.js): a form sent with .submit() passes the background send by; set-up scripts run again after a swap.
$quellen = implode('', array_map('file_get_contents', glob(dirname(__DIR__, 2) . '/src/WordPress/Admin/*.php')));
$pruefe(! preg_match('/[.]submit\(\)/', $quellen) && substr_count($quellen, 'taxmod:replaced') >= 2 && ! str_contains($quellen, 'dataset.ready'),
    'D-1408: no form is sent past the background send, and the Lager scripts set up again (once per element) after a swap');

// D-1503: testing has its own places, read from the place functions (D-1528) — the goods receipt's test place, the nearest
// «Klärung» for «defekt», «Einlagern» after OK to where the material is stored; the «Test» tab narrows to one test place.
// D-1544 (PR-9, visible change): the function is the place's own field, as flags, no longer its type's.
$ptNode = (new StockService())->structure()->node('location');
$pfRoh = wp_get_ability("taxmod/apply")->execute(["changes" => [
    ['op' => 'create_node', 'ref' => 'pf', 'name' => '__Platzfunktionen', 'parent' => (string) $r['lo'], 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'pf_we', 'name' => '__Wareneingang', 'parent' => '@pf', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'pf_te', 'name' => '__Test', 'parent' => '@pf', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'pf_kl', 'name' => '__Klärung', 'parent' => '@pf', 'class' => 'Constant'],
    $field('pt_fn', (string) $ptNode, '__Platzfunktion', '@pf', 'aggregation', '0..*'),
]]);
$pf = is_array($pfRoh) ? (array) ($pfRoh['refs'] ?? []) : [];
$opt = get_option('taxmod_stock_structure');
if (is_array($opt) && isset($pf['pt_fn'])) {
    $opt['fields'] += ['place_function' => (int) $pf['pt_fn']];
    $opt['values'] += ['function_inbound' => (int) $pf['pf_we'], 'function_test' => (int) $pf['pf_te'], 'function_clarify' => (int) $pf['pf_kl']];
    update_option('taxmod_stock_structure', $opt);
}
$platz  = static function (string $name, int $parent, string $function) use ($apply, $pf): int {
    $ort = (int) ((new StockService())->createPlace($name, $parent, false, 0, false, 0)['refs']['ort'] ?? 0);

    if ($ort > 0 && isset($pf['pt_fn'], $pf[$function])) {
        $apply([['op' => 'set_values', 'record' => (string) $ort, 'values' => [(string) $pf['pt_fn'] => (string) $pf[$function]]]]);
    }

    return $ort;
};
$weB    = $platz('__WE-Bereich', 0, 'pf_we');
$weT    = $platz('__WE-Test', $weB, 'pf_te');
$weK    = $platz('__WE-Klärung', $weB, 'pf_kl');
$prT    = $platz('__Prod-Test', 0, 'pf_te');
$s      = new StockService();
$pruefe($weT > 0 && $s->receiptTestPlace($s->testSettings([])) === $weT && in_array($weT, $s->testPlaces(), true) && in_array($prT, $s->testPlaces(), true),
    'D-1503: the goods receipt proposes its own test place «Wareneingang › Test»; both test places are choices of the «Test» tab');
apply_filters(TaxmodStock\WordPress\Plugin::BOOK_OUTPUT, null, ['reference' => $auftrag, 'place' => $weT, 'lines' => [$platine => 2], 'title' => 'D-1503 zwei', 'date' => '2026-11-20']);
$s      = new StockService();
$amTest = array_values(array_filter($s->ledger()->lotsOf($platine), static fn (int $l): bool => $s->ledger()->restAt($l, $weT) > 0.0));
$_GET   = ['page' => InboundPage::PAGE, 'tab' => 'test', 'ort' => (string) $weT];
$tab    = (new InboundPage())->render();
$einsD  = (new TaxmodStock\WordPress\InboundService())->recordTest($amTest[0] ?? 0, TaxmodStock\Core\TestResult::Defect, 'kaputt', '2026-11-20');
$zweiOk = (new TaxmodStock\WordPress\InboundService())->recordTests([$amTest[1] ?? 0], TaxmodStock\Core\TestResult::Ok, '2026-11-20');
$s      = new StockService();
$ziel   = (int) ($s->usualPlaces([$platine])[$platine] ?? 0);
$lager  = $s->lotsToStore();
$_GET   = ['page' => InboundPage::PAGE, 'tab' => 'test'];
$tab2   = (new InboundPage())->render();
$pruefe(count($amTest) === 2 && str_contains($tab, 'name="ort"') && str_contains($tab, 'value="' . $weT . '" selected')
    && is_array($einsD) && $s->ledger()->restAt($amTest[0] ?? 0, $weK) > 0.0 && $s->ledger()->restAt($amTest[0] ?? 0, $weT) === 0.0
    && is_array($zweiOk) && in_array($amTest[1] ?? 0, $lager, true) && ! in_array($amTest[0] ?? 0, $lager, true) && str_contains($tab2, 'Getestet – einlagern'),
    'D-1503: «Defekt» moves the lot from the test place to the nearest «Klärung» in the same act; «OK» leaves it for «Einlagern»');
$rein   = $ziel > 0 ? (new StockService())->storeTested([$amTest[1] ?? 0], '2026-11-20', 'Einlagern nach Test') : [];
$s      = new StockService();
$pruefe($ziel > 0 && is_array($rein) && $s->ledger()->restAt($amTest[1] ?? 0, $ziel) > 0.0 && $s->ledger()->restAt($amTest[1] ?? 0, $weT) === 0.0 && $s->lotsToStore() === [],
    'D-1503: «Einlagern» books the tested lot by an Umbuchung to where its material is stored');
// RW1 (D-1611, Stefan 22.12.): «Einlagern nach Test» goes back as a Storno, per row and ticked — the lot back at its test place,
// under «Getestet – einlagern» again; the overview «Eingelagert» shows what may go back.
$stored = $s->lotsPutAway(366);
$back   = isset($stored[$amTest[1] ?? 0]) ? (new StockService())->unstoreTested([$amTest[1] ?? 0], '2026-11-21 10:00:00', 'Prüfer') : [];
$s      = new StockService();
$again  = null;

try {
    $s->unstoreTested([$amTest[1] ?? 0], '2026-11-21 10:01:00', 'Prüfer');
} catch (TaxmodStock\Core\StockError $e) {
    $again = $e;
}

$pruefe(isset($stored[$amTest[1] ?? 0]) && ! isset($stored[$amTest[0] ?? 0]) && is_array($back) && $s->ledger()->restAt($amTest[1] ?? 0, $weT) > 0.0 && $s->ledger()->restAt($amTest[1] ?? 0, $ziel) === 0.0
    && in_array($amTest[1] ?? 0, $s->lotsToStore(), true) && ! isset($s->lotsPutAway(366)[$amTest[1] ?? 0]) && $again !== null,
    'RW1: «Einlagern stornieren» books the lot back to its test place by a Storno; it stands under «Getestet – einlagern» again, once only');
$heute  = current_time('Y-m-d');
(new StockService())->storeTested([$amTest[1] ?? 0], $heute, 'Einlagern nach Test');
$_GET   = ['page' => InboundPage::PAGE, 'tab' => 'test'];
$tab3   = (new InboundPage())->render();
$pruefe(str_contains($tab3, 'Eingelagert') && str_contains($tab3, 'value="unstore"') && str_contains($tab3, 'taxmod-stock-inbound-stored'),
    'RW1: the test tab lists what was put away lately with «Einlagern stornieren» at the row and as bulk action');
(new StockService())->unstoreTested([$amTest[1] ?? 0], $heute . ' 10:00:00', 'Prüfer');

// D-1541: test rules — what needs a test is said by rules (a node; it holds for everything below), the modeller's one rule book
// decides; none holds → «kein Test». Without the node or without a rule D-1259's group property decides (the transition the
// Prüftor agreed 2026-11-21). D-1558 (replaces «Gruppen übernehmen», PR-9, visible change): the rules live on the modeller's one
// rules page, a tab per child of the rules root; the carry-over of the marked groups is a one-time data job, not a button.
$s       = new StockService();
$gruppe  = (int) ($s->nodesOf([$platine])[$platine] ?? 0);
$andere  = (int) $r['t1'];
$vorher  = $s->testRequired([$platine]);
$s->setGroupProperty($gruppe, StockService::TEST_PROPERTY, true);
$ohneKnoten = (new StockService())->testRequired([$platine]);
$trRoh = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_node', 'ref' => 'rr', 'name' => '__Regeln', 'parent' => (string) $r['lo']],
    ['op' => 'create_node', 'ref' => 'tr', 'name' => '__Testregeln', 'parent' => '@rr'],
    ['op' => 'create_node', 'ref' => 'unter', 'name' => '__Unter der Platine', 'parent' => (string) $gruppe],
    $field('tr_pos', '@tr', '__Position', $int, 'composition', '0..1'),
    $field('tr_knoten', '@tr', '__Knoten', (string) $r['mat'], 'aggregation', '0..1'),
    ['op' => 'create_node', 'ref' => 'trf', 'name' => '__Testregel-Filter', 'parent' => (string) $r['lo']],
    $field('tr_filter', '@tr', '__Filter', '@trf', 'composition', '0..*'),
    $field('trf_feld', '@trf', '__Feld', $int, 'composition', '0..1'),
    $field('trf_wert', '@trf', '__Wert', 1175, 'composition', '0..1'),
    // As live (act 600561): the operator is a reference to a constant of a choice, «gleich» = values.operator_equals.
    ['op' => 'create_node', 'ref' => 'trop', 'name' => '__Testoperatoren', 'parent' => (string) $r['lo'], 'class' => 'Choice'],
    ['op' => 'create_node', 'ref' => 'trop_eq', 'name' => '__gleich', 'parent' => '@trop', 'class' => 'Constant'],
    ['op' => 'create_node', 'ref' => 'trop_ne', 'name' => '__ungleich', 'parent' => '@trop', 'class' => 'Constant'],
    $field('trf_op', '@trf', '__Operator', '@trop', 'aggregation', '0..1'),
]]);
$tr  = is_array($trRoh) ? (array) ($trRoh['refs'] ?? []) : [];
$opt = get_option('taxmod_stock_structure');
if (is_array($opt) && isset($tr['tr_knoten'])) {
    $opt['nodes']  += ['test_rule' => (int) $tr['tr'], 'test_rule_filter' => (int) $tr['trf'], 'rules_root' => (int) $tr['rr']];
    $opt['fields'] += ['test_rule_position' => (int) $tr['tr_pos'], 'test_rule_node' => (int) $tr['tr_knoten'], 'test_rule_filters' => (int) $tr['tr_filter'],
        'test_filter_field' => (int) $tr['trf_feld'], 'test_filter_value' => (int) $tr['trf_wert'], 'test_filter_operator' => (int) $tr['trf_op']];
    $opt['values'] += ['operator_equals' => (int) $tr['trop_eq']];
    update_option('taxmod_stock_structure', $opt);
}
$s       = new StockService();
$ohneRegel = $s->testRequired([$platine]);
$_GET    = ['page' => TaxmodStock\WordPress\Admin\Pages::RULES, 'tab' => (string) ($tr['tr'] ?? '')];
$leer    = Taxmod\WordPress\Admin\RulesPage::fromSetup()?->render() ?? '';
$pruefe(isset($tr['tr_knoten']) && ($vorher[$platine] ?? null) === false && ($ohneKnoten[$platine] ?? false) && ($ohneRegel[$platine] ?? false),
    'D-1541: without the node «Testregeln» and without a rule the group property «Nach Wareneingang testen» still decides');
$uebern  = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_record', 'ref' => 'regel', 'node' => (string) ($tr['tr'] ?? ''),
    'values' => [(string) ($tr['tr_knoten'] ?? '') => (string) $gruppe, (string) ($tr['tr_pos'] ?? '') => '1']]]]);
$s       = new StockService();
$buch    = $s->testRules()->book;
$regel   = (int) (array_values(array_filter($buch, static fn (array $b): bool => ($b['conditions'][TaxmodStock\Core\TestRules::NODE] ?? 0) === $gruppe))[0]['id'] ?? 0);
(new StockService())->setGroupProperty($gruppe, StockService::TEST_PROPERTY, null);
$s       = new StockService();
$nachher = $s->testRequired([$platine, $andere]);
$liste   = Taxmod\WordPress\Admin\RulesPage::fromSetup()?->render() ?? '';
$pruefe(str_contains($leer, 'nav-tab-active') && str_contains($leer, '__Testregeln') && ! str_contains($leer, 'Gruppen übernehmen') && ! is_wp_error($uebern) && count($buch) === 1 && $regel > 0
    && ($nachher[$platine] ?? false) && ($nachher[$andere] ?? null) === ($gruppe === (int) ($s->nodesOf([$andere])[$andere] ?? 0)) && str_contains($liste, 'taxmod-rule-remove-' . $regel),
    'D-1558: the one rules page shows the type «Testregeln» as a tab, its rule with a bin; once a rule exists only the rules decide');
// The board's own name field, as the rule book reads the material's values; the filter on every rule, so no other rule holds
// for the board without it; a composition's parts are written with their values.
$eigene  = (new Taxmod\WordPress\ModelDoor())->valuesOf([$platine])[$platine] ?? [];
$lblFeld = (string) array_key_first($eigene);
$name    = (string) (($eigene[(int) $lblFeld] ?? [''])[0] ?? '');
$filter  = static fn (string $wert, string $op): mixed => wp_get_ability('taxmod/apply')->execute(['changes' => array_map(static fn (array $b, int $i): array => ['op' => 'set_values', 'record' => (string) $b['id'], 'values' => [
    (string) $tr['tr_filter'] => ['f' . $i => [(string) $tr['trf_feld'] => $lblFeld, (string) $tr['trf_wert'] => $wert, (string) $tr['trf_op'] => $op]],
]], $buch, array_keys($buch))]);
$fx      = $filter($name, (string) ($tr['trop_eq'] ?? ''));
$mit     = (new StockService())->testRequired([$platine]);
$gelesen = array_merge(...array_map(static fn (array $b): array => $b['filters'], (new StockService())->testRules()->book));
// F5 (1.0): the cached «zu testen» count follows a material's own field a rule asks for at once — no booking needed.
$f5Lot   = 0;
if ($ziel > 0 && $name !== '' && ! is_wp_error($fx)) {
    $f5Vor   = (new StockService())->table('lot')->ids();
    (new StockService())->bookCorrection([['thing' => $platine, 'place' => $ziel, 'quantity' => '1']], 'F5 Wächter', '2026-11-20');
    $f5Lot   = (int) (array_values(array_diff((new StockService())->table('lot')->ids(), $f5Vor))[0] ?? 0);
    // The lot carries the material's name in the same field; another name there leaves the decision to the material's own value.
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $f5Lot, 'values' => [$lblFeld => '__F5 Posten']]]]);
    $f5Mit   = (new TaxmodStock\WordPress\InboundService())->toTestCount();
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $platine, 'values' => [$lblFeld => $name . ' F5']]]]);
    $f5Ohne  = (new TaxmodStock\WordPress\InboundService())->toTestCount();
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $platine, 'values' => [$lblFeld => $name]]]]);
    $f5Wieder = (new TaxmodStock\WordPress\InboundService())->toTestCount();
    $pruefe($f5Lot > 0 && $f5Ohne === $f5Mit - 1 && $f5Wieder === $f5Mit,
        "F5: the «to test» count follows a material field a rule asks for at once, without a booking ({$f5Mit} → {$f5Ohne} → {$f5Wieder})");
} else {
    echo "  skip F5: no place or name for the board\n";
}
$fy      = $filter('__passt nicht', (string) ($tr['trop_eq'] ?? ''));
$ohne    = (new StockService())->testRequired([$platine]);
$pruefe($name !== '' && ! is_wp_error($fx) && ! is_wp_error($fy) && ($mit[$platine] ?? false) === true && ($ohne[$platine] ?? true) === false
    && $gelesen !== [] && array_unique(array_column($gelesen, 'operator')) === [TaxmodStock\Core\TestRules::EQUALS],
    'D-1541: a filter «Feld · gleich · Wert» (operator a reference to the constant operator_equals) narrows the rule: its own value → «Test nötig»; a second filter with a value it lacks → «kein Test» (every filter must hold)');
// Another constant of the operator choice is not built: it never holds, so the rule with it does not either.
wp_get_ability('taxmod/apply')->execute(['changes' => array_map(static fn (array $b): array => ['op' => 'set_values', 'record' => (string) $b['id'], 'values' => [(string) $tr['tr_filter'] => []]], $buch)]);
$fz      = $filter($name, (string) ($tr['trop_ne'] ?? ''));
$anders  = (new StockService())->testRequired([$platine]);
$pruefe(! is_wp_error($fz) && ($anders[$platine] ?? true) === false, 'D-1541: an operator other than «gleich» never holds');
wp_get_ability('taxmod/apply')->execute(['changes' => array_map(static fn (array $b): array => ['op' => 'set_values', 'record' => (string) $b['id'], 'values' => [(string) $tr['tr_knoten'] => (string) $tr['unter']]], $buch)]);
$weg     = (new StockService())->testRequired([$platine]);
$pruefe(($weg[$platine] ?? true) === false, 'D-1541: rules exist but none holds for the board → «kein Test», the group property no longer counts');

// His question 2026-11-30 «'Ne Position mit Menge null»: a material's Bestand leaves empty lots out; «Auch leere Posten zeigen» brings them back.
$ledger   = (new StockService())->ledger();
$leerDing = 0;
$leerLot  = 0;
foreach ($ledger->things() as $ding) {
    foreach ($ledger->lotsOf($ding) as $l) {
        if ($leerLot === 0 && $ledger->isEmpty($l)) {
            [$leerDing, $leerLot] = [$ding, $l];
        }
    }
}
if ($leerLot === 0) {
    echo "  skip kein leerer Posten in den Daten, Filter «Auch leere Posten zeigen» nicht geprüft\n";
} else {
    $_GET  = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => (string) $leerDing, 'view' => 'bestand'];
    $ohne  = (new StockPage())->render();
    $_GET += ['leere' => '1'];
    $mit   = (new StockPage())->render();
    $pruefe(! str_contains($ohne, 'id="taxmod-stock-lot-' . $leerLot . '"') && str_contains($ohne, 'name="leere"') && str_contains($mit, 'id="taxmod-stock-lot-' . $leerLot . '"'),
        'a material\'s Bestand hides an empty lot by default; «Auch leere Posten zeigen» shows it');
}

// E31 (e2e 12.12.): «Warenkorb einlesen» finds a material by the maker number the file carries — one material only, trimmed.
$e31Feld = (int) (wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'add_field', 'ref' => 't', 'node' => (string) $r['teile'], 'name' => '__Herstellernummer E31', 'target' => 1175, 'kind' => 'composition', 'multiplicity' => '0..*']]])['refs']['t'] ?? 0);
$e31     = [];
foreach (['eins' => 'E31-ABC 123', 'zwei' => 'E31-DUP-7', 'drei' => 'E31-DUP-7'] as $wort => $nummer) {
    $e31[$wort] = (new StockService())->createThing('__E31 ' . $wort, $r['teile']);
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $e31[$wort], 'values' => [(string) $e31Feld => $nummer]]]]);
}
$e31Dienst = new StockService();
// The part number fields are memoised by data element since #618 (elementFieldsOf); the run's own field stands in for them.
(new ReflectionProperty(StockService::class, 'elementFields'))->setValue($e31Dienst, ['part_number' => [$e31Feld]]);
$e31Suche  = static fn (string $nummer): ?int => (new ReflectionMethod(StockService::class, 'thingByMakerNumber'))->invoke($e31Dienst, $nummer);
$pruefe($e31Feld > 0 && $e31Suche('E31-ABC 123') === $e31['eins'], 'E31: a maker number one material carries finds that material');
$pruefe($e31Suche('E31-DUP-7') === null, 'E31: a maker number two materials carry finds none — no silent choice');
$pruefe($e31Suche('  e31-abc 123 ') === $e31['eins'], 'E31: spaces and case do not matter');

// Stefan 30.12. «duplizieren und anpassen»: a copy made for an order item starts without the maker number of its original.
$dupDienst = new StockService();
(new ReflectionProperty(StockService::class, 'elementFields'))->setValue($dupDienst, ['part_number' => [$e31Feld]]);
$dupVorher = $model(new StockService(), 'kaufD');
$dup       = $dupDienst->copyForPurchases($e31['eins'], [(int) $r['kaufD'] => (int) $r['best2']], '__Kopie ohne Herstellernummer');
$dupKopie  = (int) ($dup['copies'][(int) $r['kaufD']] ?? 0);
$dupNach   = new StockService();
$pruefe($dupKopie > 0 && $dupNach->tableOf($r['teile'])->all($dupKopie, $e31Feld) === [] && $dupNach->tableOf($r['teile'])->first($e31['eins'], $e31Feld) === 'E31-ABC 123',
    'Stefan 30.12.: the copy for an order item carries no maker number, the original keeps its own');
$dupZurueck = wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => (int) ($dup['answer']['act'] ?? 0)]]]);
$pruefe(! is_wp_error($dupZurueck) && $model(new StockService(), 'kaufD') === $dupVorher, 'Stefan 30.12.: one undo_act takes that copy away and gives the order item its material back');

// E38 (e2e 12.12.): the Storno of an «Ablängen» gives the strip back and takes the pieces out — only while they still lie there.
$e38Antwort = (new StockService())->bookInventory([new InventoryRow(null, new NewThing($r['teile'], '__E38 Leiste'), '__E38 Leiste', '2', '0,10', 'Fach E38')], '2026-12-12', 'Inventur E38');
$e38Ding    = (int) ($e38Antwort['refs']['d1'] ?? 0);
$e38Leiste  = (int) ((new StockService())->ledger()->lotsOf($e38Ding)[0] ?? 0);
$e38Ort     = (int) array_key_first((new StockService())->ledger()->placesOf($e38Leiste));
$e38Schnitt = static function () use ($e38Leiste, $e38Ort, $e38Ding): int {
    $dienst = new StockService();
    $buch   = (new ReflectionMethod(StockService::class, 'bookings'))->invoke($dienst, '2026-12-12');
    $plan   = $buch->cut([['lot' => $e38Leiste, 'place' => $e38Ort, 'take' => 1, 'name' => '__E38 Stück', 'thing' => (string) $e38Ding, 'into' => $e38Ort, 'pieces' => 3, 'rests' => []]], 0, '__E38 Ablängen');
    $antwort = (new ReflectionMethod(StockService::class, 'modelWrite'))->invoke($dienst, $plan);

    return (int) (new ReflectionMethod(StockService::class, 'dealOf'))->invoke($dienst, $antwort);
};
$e38Vorgang = $e38Schnitt();
$e38Stueck  = (int) max((new StockService())->ledger()->lotsOf($e38Ding));
(new StockService())->cancelConsumption($e38Vorgang, '2026-12-12 03:00', 'check');
$e38Buch    = (new StockService())->ledger();
$pruefe($e38Vorgang > 0 && abs($e38Buch->restAt($e38Leiste, $e38Ort) - 2.0) < 1e-9 && abs($e38Buch->restAt($e38Stueck, $e38Ort)) < 1e-9, 'E38: the Storno of a cut gives the strip back and takes its pieces out');
$e38Zweiter = $e38Schnitt();
$e38Stueck  = (int) max((new StockService())->ledger()->lotsOf($e38Ding));
(new StockService())->moveLotsWhole([[$e38Stueck, $e38Ort]], (int) ((new StockService())->createPlace('__E38 weg', $r['lager'], false, 0)['refs']['ort'] ?? 0), '2026-12-12', 'E38 weg');
try {
    (new StockService())->cancelConsumption($e38Zweiter, '2026-12-12 03:05', 'check');
    $pruefe(false, 'E38: a cut whose pieces moved on is not taken back');
} catch (StockError $e) {
    $pruefe($e->reason === 'cut_piece_moved' && abs((new StockService())->ledger()->restAt($e38Leiste, $e38Ort) - 1.0) < 1e-9, 'E38: a cut whose pieces moved on is not taken back, nothing booked');
}

// Stefan 12.12. 09:06 (Prüftor PR-9, D-1743): «＋ Shop» with a shop that has an API fills its column at once from
// `taxmod_supplier_offers` — only the exact number counts, deliverable before cheaper, ✕ takes the prices out again, nothing ordered or booked.
// Fixture of its own (Prüftor 12.12.): «Angefragt bei» on the orders, a firm «__API-Shop», a material whose «Bezugsquelle»
// at that firm carries «API-NR-1», and a demand for it.
$apiFeld = isset($c1Quellen['fi']) ? (int) ($apply([$field('o_asked', (string) $r['ord'], '__Angefragt bei', (int) $c1Quellen['fi'], 'aggregation', '0..*')])['refs']['o_asked'] ?? 0) : 0;
$opt     = get_option('taxmod_stock_structure');
if (is_array($opt) && $apiFeld > 0) {
    $opt['fields'] += ['order_asked' => $apiFeld];
    update_option('taxmod_stock_structure', $opt);
}
$apiFirma = $apiFeld > 0 ? (int) ($apply([['op' => 'create_record', 'ref' => 'f', 'node' => (string) $c1Quellen['fi'], 'values' => [(string) $r['label'] => '__API-Shop']]])['refs']['f'] ?? 0) : 0;
$apiDing  = $apiFirma > 0 ? (new StockService())->createThing('__API Teil', $r['teile']) : 0;
$apiNr    = 'API-NR-1';
$apiBedarf = 0;
$apiZeile  = 0;
if ($apiDing > 0) {
    (new StockService())->saveSources($apiDing, [0 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => $apiNr]]);
    (new StockService())->reorder([$apiDing => '2'], null, '__API Bedarf');
    $apiDienst = new StockService();

    foreach ($apiDienst->table('order')->ids() as $apiOrder) {
        if ($apiDienst->purchasing()->isDemand((int) $apiOrder, $apiDienst->table('order'))) {
            foreach ($apiDienst->table('order')->all((int) $apiOrder, $r['o_pos']) as $apiPos) {
                if ($apiDienst->table('purchase')->first((int) $apiPos, $r['k_mod']) === (string) $apiDing) {
                    [$apiBedarf, $apiZeile] = [(int) $apiOrder, (int) $apiPos];
                }
            }
        }
    }
}
$apiNamen = array_replace([], ...array_values((new StockService())->firms() ?: [[]]));

if ($apiBedarf === 0 || $apiZeile === 0 || ! isset($apiNamen[$apiFirma])) {
    // The fixture is built here; failing to build it is red, never a skip (PR-9).
    $pruefe(false, 'Stefan 12.12.: fixture for «＋ Shop» with an API (field ' . $apiFeld . ', firm ' . $apiFirma . ', material ' . $apiDing . ', demand ' . $apiBedarf . ')');
} else {
    $apiShop   = (string) $apiNamen[$apiFirma];
    // Prüftor 28.12.: ticked hits of two suppliers are assigned in one act, so the way back is one step.
    $zweitFirma = (int) ($apply([['op' => 'create_record', 'ref' => 'f', 'node' => (string) $c1Quellen['fi'], 'values' => [(string) $r['label'] => '__API-Zweit']]])['refs']['f'] ?? 0);
    $aktTabelle = \Taxmod\WordPress\Persistence\Schema::table('changelog');
    $aktVorher  = (int) $GLOBALS['wpdb']->get_var("SELECT MAX(change_group_id) FROM {$aktTabelle}");
    $zweiShops  = (new StockService())->assignOffers($apiBedarf, $apiZeile, [['merchant' => $apiShop, 'number' => '__EIN-AKT-1'], ['merchant' => '__API-Zweit', 'number' => '__EIN-AKT-2']]);
    $aktNeu     = array_map('intval', $GLOBALS['wpdb']->get_col($GLOBALS['wpdb']->prepare("SELECT DISTINCT change_group_id FROM {$aktTabelle} WHERE change_group_id > %d", $aktVorher)));
    $aktZurueck = count($aktNeu) === 1 ? wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'undo_act', 'act' => $aktNeu[0]]]]) : null;
    $ohneZwei   = array_filter((new StockService())->sourcesOfThings([$apiDing])[$apiDing] ?? [], static fn ($row): bool => str_starts_with((string) $row->number, '__EIN-AKT'));
    $pruefe($zweitFirma > 0 && ($zweiShops['assigned'] ?? 0) === 2 && count($aktNeu) === 1 && ! is_wp_error($aktZurueck) && $ohneZwei === [],
        'Prüftor 28.12.: two ticked hits of two suppliers are one act, one undo_act takes both back (' . json_encode($aktNeu) . ')');
    $apply([['op' => 'remove_record', 'record' => (string) $zweitFirma]]);
    $apiFake   = static function (mixed $o, string $q) use ($apiShop, $apiNr): array {
        $o = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];

        // Every search answers a look-alike (the shop speaks, so it has an API); the exact number only for the one asked about.
        $o['list'] = [...(array) ($o['list'] ?? []), ['merchant' => $apiShop, 'number' => '__API-ANDERS', 'maker_number' => $q . '-X', 'stock' => 100000, 'currency' => 'EUR', 'breaks' => [[1, '0.001']]]];

        if ($q === $apiNr) {
            $o['list'] = [...$o['list'],
                ['merchant' => $apiShop, 'number' => '__API-BILLIG', 'maker_number' => $apiNr, 'stock' => 0, 'currency' => 'EUR', 'breaks' => [[1, '0.01']]],
                ['merchant' => $apiShop, 'number' => '__API-LIEFERBAR', 'maker_number' => $apiNr, 'stock' => 100000, 'currency' => 'EUR', 'breaks' => [[1, '0.20']]],
            ];
        }

        return $o;
    };
    $apiStand = static function (): array {
        $d = new StockService();

        return array_map(static fn (string $t): array => $d->table($t)->ids(), array_filter(['order', 'purchase', 'transaction', 'line', 'lot', 'source'], static fn (string $t): bool => $d->structure()->hasNode($t)));
    };
    $apiZeilen = (new StockService())->table('order')->all($apiBedarf, (new StockService())->structure()->field('order_lines'));
    $apiVorher = $apiStand();
    add_filter('taxmod_supplier_offers', $apiFake, 10, 2);
    (new ReflectionMethod(TaxmodStock\WordPress\Admin\PurchasePage::class, 'askAdd'))->invoke(new TaxmodStock\WordPress\Admin\PurchasePage(), $apiBedarf, $apiFirma);
    remove_filter('taxmod_supplier_offers', $apiFake, 10);
    $apiSpalte = static function () use ($apiBedarf, $apiZeile, $apiShop): array {
        foreach ((new StockService())->demandCartOffers($apiBedarf) as $line) {
            if ($line['purchase'] === $apiZeile) {
                return array_values(array_map(static fn (array $o): string => (string) $o['number'], array_filter($line['offers'], static fn (array $o): bool => ($o['merchant'] ?? '') === $apiShop)));
            }
        }

        return [];
    };
    $apiNummern = $apiSpalte();
    $pruefe(in_array($apiFirma, (new StockService())->askedFirms($apiBedarf), true) && $apiNummern !== [],
        'Stefan 12.12.: «＋ Shop» with an API fills the shop\'s column at once (' . $apiShop . ' · ' . $apiNr . ')');
    $pruefe($apiNummern === ['__API-LIEFERBAR'], 'Stefan 12.12.: only the exact number counts, the part in stock before a cheaper one out of stock (' . implode(',', $apiNummern) . ')');

    // Stefan 28.12. (Karte «Alles in einer Stufe»): the demand shows what everything costs at one shop alone, with shipping and
    // the EU duty per kind of goods; a material with a number gets no proposal.
    $ganzVorher = get_option(StockService::SHOP_SHIPPING, null);
    update_option(StockService::SHOP_SHIPPING, [$apiFirma => ['cost' => 4.95, 'free_from' => null, 'customs' => 3.0]], false);
    $_GET      = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $apiBedarf];
    $ganzSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $ganzVorher === null ? delete_option(StockService::SHOP_SHIPPING) : update_option(StockService::SHOP_SHIPPING, $ganzVorher, false);
    $pruefe(str_contains($ganzSeite, 'taxmod-stock-shop-whole') && str_contains($ganzSeite, 'taxmod-stock-shop-best') && str_contains($ganzSeite, '+ Zoll 3,00')
        && str_contains($ganzSeite, '+ Versand 4,95'), 'Stefan 28.12.: «Alles bei einem Shop» with shipping and duty, the only shop with everything marked');
    $pruefe(! array_key_exists($apiDing, (new StockService())->numberSuggestions($apiBedarf, false)['numbers']), 'Stefan 28.12.: a material with a number gets no number proposal');
    // Live 28.12.: the duty alone, no shipping typed — kept, and counted on the shop's sum.
    update_option(StockService::SHOP_SHIPPING, [$apiFirma => ['cost' => null, 'free_from' => null, 'customs' => 3.0]], false);
    $nurZoll  = (new StockService())->shopShipping();
    $zollSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $ganzVorher === null ? delete_option(StockService::SHOP_SHIPPING) : update_option(StockService::SHOP_SHIPPING, $ganzVorher, false);
    $pruefe(($nurZoll[$apiFirma]['customs'] ?? null) === 3.0 && array_key_exists('cost', $nurZoll[$apiFirma] ?? []) && $nurZoll[$apiFirma]['cost'] === null && str_contains($zollSeite, '+ Zoll 3,00') && ! str_contains($zollSeite, '+ Versand'),
        'Live 28.12.: the duty without shipping is kept and counted, no shipping invented');

    (new StockService())->setAsked($apiBedarf, [$apiFirma], false);
    $pruefe($apiSpalte() === [] && ! in_array($apiFirma, (new StockService())->askedFirms($apiBedarf), true), 'D-1611: ✕ of the column takes the shop and its API prices out again');
    $pruefe($apiStand() === $apiVorher && (new StockService())->table('order')->all($apiBedarf, (new StockService())->structure()->field('order_lines')) === $apiZeilen,
        'D-1314: asking a shop\'s API orders and books nothing');

    // Prüftor 28.12. (#835, PR-9): the way of a proposed number on a real site — the AI's answer laid into its cache, the shop's
    // answer through the offers filter. Written only where the material has no number, taken back in one step, the second way
    // back refused; the book and its consistency untouched.
    $nrDing   = (new StockService())->createThing('__Nr Teil 10k 0805', $r['teile']);
    $nrMit    = (new StockService())->createThing('__Nr Teil mit Nummer', $r['teile']);
    wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'set_values', 'record' => (string) $nrMit, 'values' => [(string) $e31Feld => 'SCHON-DA-1']]]]);
    (new StockService())->reorder([$nrDing => '1', $nrMit => '1'], null, '__Nr Bedarf');
    $nrBedarf = 0;
    $nrSuche  = new StockService();

    foreach ($nrSuche->table('order')->ids() as $nrOrder) {
        if ($nrSuche->purchasing()->isDemand((int) $nrOrder, $nrSuche->table('order'))) {
            foreach ($nrSuche->table('order')->all((int) $nrOrder, $r['o_pos']) as $nrPos) {
                $nrBedarf = $nrSuche->table('purchase')->first((int) $nrPos, $r['k_mod']) === (string) $nrDing ? (int) $nrOrder : $nrBedarf;
            }
        }
    }
    $nrDienst = static function () use ($e31Feld): StockService {
        $d = new StockService();
        (new ReflectionProperty(StockService::class, 'elementFields'))->setValue($d, ['part_number' => [$e31Feld]]);

        return $d;
    };
    $nrWert   = static function (int $ding) use ($e31Feld): string {
        return (string) ((new ReflectionMethod(StockService::class, 'modelRecords'))->invoke(new StockService(), [$ding])?->first($ding, $e31Feld) ?? '');
    };
    $nrQuelle = static function (int $ding) use ($apiFirma): bool {
        return array_filter((new StockService())->sourcesOfThings([$ding])[$ding] ?? [], static fn (TaxmodStock\Core\SourceRow $q): bool => $q->firm === $apiFirma && $q->number === 'C17414') !== [];
    };
    $nrOffen  = (new ReflectionMethod(StockService::class, 'demandLinesWithoutNumbers'))->invoke($nrDienst(), $nrBedarf);
    $nrSchluessel = new ReflectionMethod(TaxmodStock\WordPress\Ai\Assistant::class, 'cacheKey');

    foreach ($nrOffen as $nrD => $nrText) {
        set_transient($nrSchluessel->invoke(null, TaxmodStock\Core\PartNumberSuggestion::TASK, TaxmodStock\WordPress\Ai\Assistant::settings()['model'], TaxmodStock\Core\PartNumberSuggestion::SYSTEM,
            TaxmodStock\Core\PartNumberSuggestion::question((new StockService())->things()->word((int) $nrD), (string) $nrText), TaxmodStock\Core\PartNumberSuggestion::SCHEMA),
            ['maker' => 'Yageo', 'mpn' => 'RC0805FR-0710KL', 'lcsc' => 'C17414', 'confidence' => 'high', 'note' => 'check'], HOUR_IN_SECONDS);
    }

    $nrLaden  = static function (mixed $o, string $q) use ($apiShop): array {
        $o = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];

        if ($q === 'C17414') {
            $o['list'] = [...(array) ($o['list'] ?? []), ['merchant' => $apiShop, 'number' => 'C17414', 'stock' => 5000, 'currency' => 'EUR', 'breaks' => [[1, '0.002']]]];
        }

        return $o;
    };
    $nrBuch   = static function (): array {
        $d = new StockService();

        return [array_map(static fn (string $t): array => $d->table($t)->ids(), array_filter(['transaction', 'line', 'lot'], static fn (string $t): bool => $d->structure()->hasNode($t))), $d->consistency('2026-01-01')];
    };
    $nrVorher = $nrBuch();
    $pruefe(isset($nrOffen[$nrDing]) && ! isset($nrOffen[$nrMit]) && (($nrDienst()->numberSuggestions($nrBedarf, false)['numbers'][$nrDing] ?? null)['mpn'] ?? '') === 'RC0805FR-0710KL',
        'Prüftor 28.12.: only the material without a number has a proposal, read from the cache without asking');
    add_filter('taxmod_supplier_offers', $nrLaden, 10, 2);
    $nrNimm   = $nrDienst()->takeNumbers($nrBedarf, [$nrDing, $nrMit]);
    remove_filter('taxmod_supplier_offers', $nrLaden, 10);
    $pruefe($nrNimm['taken'] === 1 && $nrWert($nrDing) === 'RC0805FR-0710KL' && $nrQuelle($nrDing) && $nrWert($nrMit) === 'SCHON-DA-1' && ! $nrQuelle($nrMit),
        'Prüftor 28.12.: taking over writes the maker number and the confirmed C-number as a source, only where the material had no number');
    $nrZurueck = $nrDienst()->takenNumbers($nrBedarf);
    $pruefe(! TaxmodStock\WordPress\Plugin::takenFromLog() ? $nrZurueck === [] && get_option('taxmod_stock_taken_numbers') === false : ($nrZurueck[$nrDing]['mpn'] ?? '') === 'RC0805FR-0710KL' && ($nrZurueck[$nrDing]['how'] ?? '') === 'appended' && ($nrZurueck[$nrDing]['source'][1] ?? '') === 'C17414' && (int) ($nrZurueck[$nrDing]['act'] ?? 0) > 0
        && ! isset($nrZurueck[$nrMit]) && get_option('taxmod_stock_taken_numbers') === false,
        'Prüftor 29.12.: the way back is read from the changelog of the act that took the numbers over (appended to the list field, Earth 29.12.) — no option, no transient; an older modeller shows none (' . json_encode($nrZurueck) . ')');
    // An older modeller has no way back from the changelog (TAKEN_MODELLER): nothing to take back there.
    if (TaxmodStock\WordPress\Plugin::takenFromLog()) {
        $nrDienst()->untakeNumbers($nrBedarf, [$nrDing]);
        $pruefe($nrWert($nrDing) === '' && ! $nrQuelle($nrDing) && $nrWert($nrMit) === 'SCHON-DA-1', 'Prüftor 28.12.: the way back removes the maker number and the source again');

        try {
            $nrDienst()->untakeNumbers($nrBedarf, [$nrDing]);
            $pruefe(false, 'Prüftor 28.12.: a second way back is refused');
        } catch (StockError $e) {
            $pruefe($e->reason === 'nothing_to_book', 'Prüftor 28.12.: a second way back is refused (' . $e->reason . ')');
        }
    }

    $pruefe($nrBuch() == $nrVorher, 'Prüftor 28.12.: taking over and back books nothing, the consistency is unchanged');

    // Stefan 12.12. «Order API Key»: a draft («Einkaufsliste») of that shop into a new cart over `taxmod_supplier_cart` —
    // its rows with the shop's number, nothing written, and the cart to open afterwards.
    (new StockService())->sourcePosition($apiBedarf, $apiZeile, $apiFirma, $apiShop, $apiNr, null);
    $korbDienst = new StockService();
    $korbEntwurf = (int) ($korbDienst->purchasing()->draftOf($apiShop, $korbDienst->table('order')) ?? 0);
    $korbZeilen  = [];
    $korbFake    = static function (mixed $answer, string $merchant, array $rows) use ($apiShop, $apiNr, &$korbZeilen): mixed {
        if ($merchant !== $apiShop) {
            return $answer;
        }

        $korbZeilen = $rows;

        return ['cart_key' => '__KEY-1', 'url' => 'https://example.test/cart?k=__KEY-1', 'currency' => 'EUR', 'total' => 0.4,
            'items' => [['number' => $apiNr, 'quantity' => 2, 'price' => 0.2, 'error' => '']], 'errors' => []];
    };
    $korbVorher = $apiStand();
    add_filter('taxmod_supplier_cart', $korbFake, 10, 3);
    (new ReflectionMethod(TaxmodStock\WordPress\Admin\PurchasePage::class, 'apiCart'))->invoke(new TaxmodStock\WordPress\Admin\PurchasePage(), $korbEntwurf);
    $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bestellen', 'order' => (string) $korbEntwurf];
    $korbSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET = [];
    remove_filter('taxmod_supplier_cart', $korbFake, 10);
    $pruefe($korbEntwurf > 0 && count($korbZeilen) === 1 && ($korbZeilen[0]['number'] ?? '') === $apiNr && (float) ($korbZeilen[0]['quantity'] ?? 0) === 2.0,
        'Stefan 12.12.: «In den Warenkorb bei …» hands the draft\'s rows with the shop\'s number and quantity to the shop module');
    $pruefe(str_contains($korbSeite, 'In den Warenkorb bei ' . $apiShop . ' legen') && str_contains($korbSeite, 'Warenkorb bei ' . $apiShop . ' öffnen') && str_contains($korbSeite, 'https://example.test/cart?k=__KEY-1'),
        'Stefan 12.12.: the draft\'s bar offers the shop\'s cart, and opens the one made');
    $pruefe($apiStand() === $korbVorher, 'D-1314: a cart at the shop orders and books nothing here');
    delete_transient('taxmod_stock_api_cart_' . $korbEntwurf);

    // Stage 1.3 (Stefan 18.12. «automatisch bestellen aus Einkaufsliste»): a shop module that places orders
    // (`taxmod_supplier_order`) gets a button whose question carries its dry run; the click places it and the draft is
    // «bestellt» with the shop's number. The fake sends nothing anywhere.
    $bestellFake = static function (mixed $answer, string $merchant, array $rows, bool $dry, string $reference) use ($apiShop): mixed {
        if ($merchant !== $apiShop) {
            return $answer;
        }

        return $dry ? ['dry' => true, 'items' => [['product_id' => '1', 'product_count' => 2]], 'address' => '__Adresse', 'pay' => false, 'errors' => []]
            : ['dry' => false, 'numbers' => ['__API-ORDER-' . $reference], 'errors' => []];
    };
    add_filter('taxmod_supplier_order', $bestellFake, 10, 5);
    $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bestellen', 'order' => (string) $korbEntwurf];
    $bestellSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET = [];
    (new ReflectionMethod(TaxmodStock\WordPress\Admin\PurchasePage::class, 'apiOrder'))->invoke(new TaxmodStock\WordPress\Admin\PurchasePage(), $korbEntwurf);
    remove_filter('taxmod_supplier_order', $bestellFake, 10);
    $bestellHinweis = wp_strip_all_tags(TaxmodStock\WordPress\Admin\Notice::take());
    $bestellDienst = new StockService();
    $bestellS      = $bestellDienst->structure();
    $bestellNr     = $bestellS->hasField('order_number') ? (string) $bestellDienst->table('order')->first($korbEntwurf, $bestellS->field('order_number')) : '__API-ORDER-Taxmod-' . $korbEntwurf;
    $bestellAuf    = (string) $bestellDienst->table('order')->first($korbEntwurf, $bestellS->field('order_status')) === (string) $bestellS->value('status_ordered');
    $pruefe(str_contains($bestellSeite, '__Adresse') && str_contains($bestellSeite, 'API'), 'Stage 1.3: «Order via API» asks first with the dry run (address, positions)');
    $pruefe($bestellAuf && $bestellNr === '__API-ORDER-Taxmod-' . $korbEntwurf, 'Stage 1.3: the click places it and the draft carries the shop\'s order number (' . $bestellNr . ' · ' . $bestellHinweis . ')');
    $bestellDienst->orderBackToDraft($korbEntwurf, '');
    (new StockService())->unsourcePosition($korbEntwurf, $apiZeile);

    // e2e 12.12. (0.64.382): without a key the shop refuses at once — nothing was asked, the notice says so (not «1 Abfragen»).
    $ohneSchluessel = static function (mixed $o) use ($apiShop): array {
        $o           = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];
        $o['errors'] = [...(array) ($o['errors'] ?? []), $apiShop => 'Kein API-Schlüssel hinterlegt.'];

        return $o;
    };
    add_filter('taxmod_supplier_offers', $ohneSchluessel, 10, 2);
    $ohne = (new StockService())->askShopApi($apiBedarf, $apiFirma);
    TaxmodStock\WordPress\Admin\Notice::take();
    (new ReflectionMethod(TaxmodStock\WordPress\Admin\PurchasePage::class, 'askAdd'))->invoke(new TaxmodStock\WordPress\Admin\PurchasePage(), $apiBedarf, $apiFirma);
    remove_filter('taxmod_supplier_offers', $ohneSchluessel, 10);
    $hinweis = TaxmodStock\WordPress\Admin\Notice::take();
    (new StockService())->setAsked($apiBedarf, [$apiFirma], false);
    $pruefe($ohne['asked'] === 0 && $ohne['found'] === 0 && $ohne['notes'] !== [] && str_contains($hinweis, 'nichts abgefragt') && ! str_contains($hinweis, 'Abfragen')
        && ! preg_match('/\b1 Positionen\b/', $hinweis), 'D-1749: without a key nothing counts as asked; the notice says so, in singular where one (' . wp_strip_all_tags($hinweis) . ')');

    // Stefan 30.12. («warum sucht er das nicht im Hintergrund … günstigster 100-Stück-Preis bei Widerständen»; «nur TME
    // ausgewiesen, dann nur TME suchen»): a resistor without a number the shop carries is asked once by its value, only at that
    // shop (fourth argument); its cheapest part of the same value stands in the column as a proposal, never as a source and
    // never preselected. A pasted shop number is assigned without the search, with the shop's minimum.
    $wertDing   = (new StockService())->createThing('4,7 kΩ · 0207 · __Wert', $r['teile']);
    $wertShops  = [];
    $wertFake   = static function (mixed $o, string $q, int $menge = 1, array $shops = []) use ($apiShop, &$wertShops): array {
        $o           = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];
        $wertShops[] = $shops;

        if ($q === '4K7') {
            $o['list'] = [...(array) ($o['list'] ?? []),
                ['merchant' => $apiShop, 'number' => '__WERT-THT', 'description' => 'Resistor: carbon film; 4.7kΩ; THT; 0.25W; ±5%; axial', 'stock' => 9000, 'currency' => 'EUR', 'min' => 100, 'mult' => 100, 'breaks' => [[100, '0.009']]],
                ['merchant' => $apiShop, 'number' => '__WERT-SMD', 'description' => 'Resistor: thick film; SMD; 0805; 4.7kΩ; ±1%', 'stock' => 9000, 'currency' => 'EUR', 'breaks' => [[1, '0.001']]],
                ['merchant' => $apiShop, 'number' => '__WERT-47K', 'description' => 'Resistor: carbon film; 47kΩ; THT; axial', 'stock' => 9000, 'currency' => 'EUR', 'breaks' => [[1, '0.001']]],
            ];
        }

        if ($q === '__WERT-22R') {
            $o['list'] = [...(array) ($o['list'] ?? []), ['merchant' => $apiShop, 'number' => '__WERT-22R', 'description' => 'Resistor: metal film; 22Ω; THT; axial', 'stock' => 500, 'currency' => 'EUR', 'breaks' => [[1, '0.02']]]];
        }

        if ($q === '__WERT-DIREKT') {
            $o['list'] = [...(array) ($o['list'] ?? []), ['merchant' => $apiShop, 'number' => '__WERT-DIREKT', 'stock' => 500, 'currency' => 'EUR', 'min' => 100, 'mult' => 100, 'breaks' => [[100, '0.02']]]];
        }

        return $o;
    };
    $wertBedarf = 0;
    $wertZeile  = 0;

    if ($wertDing > 0) {
        (new StockService())->reorder([$wertDing => '50'], null, '__Wert Bedarf');
        $wertDienst = new StockService();

        foreach ($wertDienst->table('order')->ids() as $wertOrder) {
            if ($wertDienst->purchasing()->isDemand((int) $wertOrder, $wertDienst->table('order'))) {
                foreach ($wertDienst->table('order')->all((int) $wertOrder, $r['o_pos']) as $wertPos) {
                    if ($wertDienst->table('purchase')->first((int) $wertPos, $r['k_mod']) === (string) $wertDing) {
                        [$wertBedarf, $wertZeile] = [(int) $wertOrder, (int) $wertPos];
                    }
                }
            }
        }
    }

    if ($wertBedarf === 0 || $wertZeile === 0) {
        $pruefe(false, 'Stefan 30.12.: fixture for the value search (material ' . $wertDing . ', demand ' . $wertBedarf . ')');
    } else {
        (new StockService())->setAsked($wertBedarf, [$apiFirma]);
        $wertQuellen = count((new StockService())->sourcesOfThings([$wertDing])[$wertDing] ?? []);
        add_filter('taxmod_supplier_offers', $wertFake, 10, 4);
        $wertLauf = (new StockService())->askShopApi($wertBedarf, $apiFirma);
        remove_filter('taxmod_supplier_offers', $wertFake, 10);
        $wertSpalte = [];

        foreach ((new StockService())->demandCartOffers($wertBedarf) as $line) {
            if ($line['purchase'] === $wertZeile) {
                $wertSpalte = array_values(array_filter($line['offers'], static fn (array $o): bool => ($o['merchant'] ?? '') === $apiShop));
            }
        }

        $pruefe(($wertLauf['found'] ?? 0) === 1 && array_column($wertSpalte, 'number') === ['__WERT-THT'] && ! empty($wertSpalte[0]['value']),
            'Stefan 30.12.: a resistor without a number is found by its value — same value and Bauform only, marked as a proposal (' . json_encode(array_column($wertSpalte, 'number')) . ')');
        $pruefe($wertShops !== [] && array_filter($wertShops, static fn (array $shops): bool => $shops !== [$apiShop]) === [],
            'Stefan 30.12.: the background tells the modules which shop it asks (' . json_encode($wertShops) . ')');
        $pruefe(count((new StockService())->sourcesOfThings([$wertDing])[$wertDing] ?? []) === $wertQuellen, 'Koordinator 30.12.: a proposal of the same value is never written as a source');
        $wertMatrix = \TaxmodStock\Core\OfferMatrix::build((new StockService())->demandCartOffers($wertBedarf));
        $pruefe(! isset($wertMatrix['pick'][$wertZeile]) && ($wertMatrix['rows'][$wertZeile][$apiShop]['buy'] ?? 0) == 100,
            'Koordinator 30.12.: the proposal is never preselected and prices what the shop sells (100 for 50 wanted)');

        add_filter('taxmod_supplier_offers', $wertFake, 10, 4);
        (new StockService())->assignNumber($wertBedarf, $wertZeile, $apiFirma, '__WERT-DIREKT');
        remove_filter('taxmod_supplier_offers', $wertFake, 10);
        $wertDirekt = array_values(array_filter((new StockService())->sourcesOfThings([$wertDing])[$wertDing] ?? [], static fn ($row): bool => (string) $row->number === '__WERT-DIREKT'));
        $wertMatrix = \TaxmodStock\Core\OfferMatrix::build((new StockService())->demandCartOffers($wertBedarf));
        $wertZelle  = $wertMatrix['rows'][$wertZeile][$apiShop] ?? [];
        $pruefe($wertDirekt !== [] && ($wertZelle['number'] ?? '') === '__WERT-DIREKT' && empty($wertZelle['value']) && ($wertZelle['buy'] ?? 0) == 100,
            'Stefan 30.12.: a pasted shop number is assigned without the search, priced with the shop\'s minimum (' . json_encode($wertZelle) . ')');

        // Koordinator 30.12. (#47055 «33 Ω» carried a 22 Ω number) + Stefan 30.12. («kenntlich machen»): a shop number of another
        // value is not written unconfirmed; confirmed, it is assigned and replaces the shop's earlier choice in the column.
        $wertQuelle = static fn (string $nr): bool => array_filter((new StockService())->sourcesOfThings([$wertDing])[$wertDing] ?? [], static fn ($row): bool => (string) $row->number === $nr) !== [];
        $wertAnders = '';
        add_filter('taxmod_supplier_offers', $wertFake, 10, 4);
        try {
            (new StockService())->assignNumber($wertBedarf, $wertZeile, $apiFirma, '__WERT-22R');
        } catch (\TaxmodStock\Core\StockError $e) {
            $wertAnders = $e->reason;
        }
        $pruefe($wertAnders === 'other_value' && ! $wertQuelle('__WERT-22R'), 'Koordinator 30.12.: a shop number of another value is not written unconfirmed (' . $wertAnders . ')');
        (new StockService())->assignNumber($wertBedarf, $wertZeile, $apiFirma, '__WERT-22R', true);
        remove_filter('taxmod_supplier_offers', $wertFake, 10);
        $wertZelle = \TaxmodStock\Core\OfferMatrix::build((new StockService())->demandCartOffers($wertBedarf))['rows'][$wertZeile][$apiShop] ?? [];
        $pruefe($wertQuelle('__WERT-22R') && ($wertZelle['number'] ?? '') === '__WERT-22R',
            'Stefan 30.12.: confirmed, it is assigned and the new choice replaces the earlier one in the column (' . json_encode($wertZelle) . ')');

        // Stefan 30.12. (deleted the whole position to get rid of an assignment): one assignment is taken back, the position stays.
        (new StockService())->unassignOffer($wertBedarf, $wertZeile, $apiFirma, '__WERT-22R');
        $wertZelle = \TaxmodStock\Core\OfferMatrix::build((new StockService())->demandCartOffers($wertBedarf))['rows'][$wertZeile][$apiShop] ?? [];
        $pruefe(! $wertQuelle('__WERT-22R') && ($wertZelle['number'] ?? '') !== '__WERT-22R'
            && in_array((string) $wertZeile, (new StockService())->table('order')->all($wertBedarf, (new StockService())->structure()->field('order_lines')), true),
            'Stefan 30.12.: ✕ takes one assignment back — source and price leave, the position stays in the demand');

        // Review 10.12. (M2) keeps a shop's prices while another demand compares it: the fixture's demand lets go of the shop.
        (new StockService())->setAsked($wertBedarf, [$apiFirma], false);
    }

    // Stefan 16.12. «längere BOM … ruft er dann mehrfach?» → «Ja bau mal» (Prüftor PR-9): before asking a shop per position,
    // askShopApi names the first number of every open position ONCE (`taxmod_supplier_offers_prefetch`), so a module that asks
    // many in one call (Nexar) can; the searches per position follow as before, and a position the shop already priced is
    // neither named nor searched. Fixture of its own: three materials with «Bezugsquelle» at the API shop, one demand.
    $bomNr    = ['__BOM-A', '__BOM-B', '__BOM-C'];
    $bomDinge = [];
    foreach ($bomNr as $nr) {
        $ding = (new StockService())->createThing('__BOM Teil ' . $nr, $r['teile']);
        (new StockService())->saveSources($ding, [0 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => $nr]]);
        $bomDinge[$nr] = $ding;
    }
    (new StockService())->reorder(array_fill_keys(array_values($bomDinge), '1'), null, '__BOM Bedarf');
    $bomDienst = new StockService();
    $bomBedarf = 0;
    foreach ($bomDienst->table('order')->ids() as $bomOrder) {
        if ($bomDienst->purchasing()->isDemand((int) $bomOrder, $bomDienst->table('order'))) {
            $drin = array_map(static fn ($pos): string => (string) $bomDienst->table('purchase')->first((int) $pos, $r['k_mod']), $bomDienst->table('order')->all((int) $bomOrder, $r['o_pos']));
            if (array_diff(array_map('strval', $bomDinge), $drin) === []) {
                $bomBedarf = (int) $bomOrder;
            }
        }
    }
    $bomErste = [];
    foreach ($bomDinge as $nr => $ding) {
        $begriffe = array_values(array_filter((new StockService())->offerQueries($ding, '__BOM Teil ' . $nr), static fn (array $t): bool => ! $t['name']
            && ($t['firm'] === '' || mb_strtolower($t['firm']) === mb_strtolower($apiShop))));
        $bomErste[$nr] = (string) ($begriffe[0]['query'] ?? '');
    }
    // Every search answers in the shop's name (it has an API); the exact number only for __BOM-A in the first run.
    $bomFake = static function (mixed $o, string $q) use ($apiShop, &$bomFragen, &$bomNurA): array {
        $o           = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];
        $bomFragen[] = $q;
        $o['list']   = [...(array) ($o['list'] ?? []), ['merchant' => $apiShop, 'number' => '__BOM-ANDERS', 'maker_number' => $q . '-X', 'stock' => 100000, 'currency' => 'EUR', 'breaks' => [[1, '0.001']]]];

        if (! $bomNurA || $q === '__BOM-A') {
            $o['list'][] = ['merchant' => $apiShop, 'number' => $q . '-SHOP', 'maker_number' => $q, 'stock' => 100000, 'currency' => 'EUR', 'breaks' => [[1, '0.10']]];
        }

        return $o;
    };
    $bomVorab = [];
    $bomHorch = static function (mixed $queries) use (&$bomVorab): void { $bomVorab[] = $queries; };
    $bomFragen = [];
    $bomNurA   = true;
    add_filter('taxmod_supplier_offers', $bomFake, 10, 2);
    add_action(StockService::OFFERS_PREFETCH, $bomHorch, 10, 1);
    $bomErst = $bomBedarf > 0 ? (new StockService())->askShopApi($bomBedarf, $apiFirma) : ['found' => 0];
    $pruefe($bomBedarf > 0 && ! in_array('', $bomErste, true) && count($bomVorab) === 1 && $bomVorab[0] === array_values($bomErste),
        'Stefan 16.12.: the demand\'s first numbers are named once, all together, before the searches per position (' . json_encode($bomVorab) . ')');
    $pruefe(in_array($bomErste['__BOM-A'], $bomFragen, true) && in_array($bomErste['__BOM-B'], $bomFragen, true) && in_array($bomErste['__BOM-C'], $bomFragen, true) && $bomErst['found'] === 1,
        'Stefan 16.12.: after naming them, every position is searched as before (' . implode(',', $bomFragen) . ')');
    $bomVorab  = [];
    $bomFragen = [];
    $bomNurA   = false;
    $bomZweit  = (new StockService())->askShopApi($bomBedarf, $apiFirma);
    remove_action(StockService::OFFERS_PREFETCH, $bomHorch, 10);
    remove_filter('taxmod_supplier_offers', $bomFake, 10);
    $pruefe(count($bomVorab) === 1 && $bomVorab[0] === [$bomErste['__BOM-B'], $bomErste['__BOM-C']] && ! in_array($bomErste['__BOM-A'], $bomFragen, true) && $bomZweit['found'] === 2,
        'Stefan 16.12.: a position the shop already priced is neither named nor searched again (' . json_encode($bomVorab) . ' · ' . implode(',', $bomFragen) . ')');

    // Stefan 16.12. (Karte «Jetzt bauen»): standard shops — the setting keeps firms of the register only, a new demand starts
    // asked at them, an existing one keeps what it has; «Alle Shops abfragen» asks every shop of the demand like «Shop hinzufügen».
    (new TaxmodStock\WordPress\Admin\SettingsPage())->save(['taxmod_stock_standard_shops_sent' => '1', 'taxmod_stock_standard_shops' => [(string) $apiFirma, '999999999', '']]);
    $stdGesetzt = (new StockService())->standardShops();
    // Live 28.12.: «Zoll €/Warenart» typed without shipping is saved; an empty row is not.
    $zollVorher = get_option(StockService::SHOP_SHIPPING, null);
    (new TaxmodStock\WordPress\Admin\SettingsPage())->save(['taxmod_stock_standard_shops_sent' => '1', 'taxmod_stock_standard_shops' => [(string) $apiFirma],
        'taxmod_stock_shop_shipping' => [0 => ['cost' => '', 'free_from' => '', 'customs' => '3']]]);
    $zollGespeichert = get_option(StockService::SHOP_SHIPPING);
    (new TaxmodStock\WordPress\Admin\SettingsPage())->save(['taxmod_stock_standard_shops_sent' => '1', 'taxmod_stock_standard_shops' => [(string) $apiFirma],
        'taxmod_stock_shop_shipping' => [0 => ['cost' => '', 'free_from' => '', 'customs' => '']]]);
    $pruefe($zollGespeichert === [$apiFirma => ['cost' => null, 'free_from' => null, 'customs' => 3.0]] && get_option(StockService::SHOP_SHIPPING) === [],
        'Live 28.12.: the duty alone is saved for a standard shop, an empty row drops it');
    // Koordinator 28.12. (cost price with tax): «Nettopreise» at a standard shop puts the VAT on its prices in the comparison.
    (new TaxmodStock\WordPress\Admin\SettingsPage())->save(['taxmod_stock_standard_shops_sent' => '1', 'taxmod_stock_standard_shops' => [(string) $apiFirma],
        'taxmod_stock_shop_shipping' => [0 => ['cost' => '', 'free_from' => '', 'customs' => '', 'net' => '1']], 'taxmod_stock_vat' => '19']);
    $mwstNetto = (new StockService())->shippingByName([]);
    $mwstHaken = (new StockService())->quotesNet($apiFirma, null);
    (new TaxmodStock\WordPress\Admin\SettingsPage())->save(['taxmod_stock_standard_shops_sent' => '1', 'taxmod_stock_standard_shops' => [(string) $apiFirma],
        'taxmod_stock_shop_shipping' => [0 => ['cost' => '', 'free_from' => '', 'customs' => '', 'net' => '0']]]);
    $mwstBrutto = (new StockService())->shippingByName([]);
    $pruefe(($mwstNetto[$apiShop]['net'] ?? null) === true && $mwstHaken && ($mwstBrutto[$apiShop]['net'] ?? null) === false
        && ! (new StockService())->quotesNet($apiFirma, null) && (new StockService())->quotesNet($apiFirma, true)
        && abs((new StockService())->grossFactor($apiFirma, true) - 1.19) < 1e-9 && (new StockService())->grossFactor($apiFirma, null) === 1.0,
        'Prüftor 28.12.: «Nettopreise» ticked counts net, unticked a firm (' . $apiShop . ') without `net` in its offer is gross whatever its name; an offer saying `net` gets 19 % (' . json_encode([$mwstNetto, $mwstBrutto]) . ')');
    update_option(StockService::SHOP_SHIPPING, [], false);
    $zollVorher === null ? delete_option(StockService::SHOP_SHIPPING) : update_option(StockService::SHOP_SHIPPING, $zollVorher, false);
    $stdVorher  = (new StockService())->askedFirms($bomBedarf);
    $stdDing    = (new StockService())->createThing('__STD Teil', $r['teile']);
    (new StockService())->saveSources($stdDing, [0 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => '__STD-1']]);
    (new StockService())->reorder([$stdDing => '1'], null, '__STD Bedarf');
    (new StockService())->reorder([$stdDing => '1'], $bomBedarf, '');
    $stdDienst = new StockService();
    $stdBedarf = 0;
    foreach ($stdDienst->table('order')->ids() as $stdOrder) {
        if ($stdDienst->purchasing()->isDemand((int) $stdOrder, $stdDienst->table('order')) && $stdDienst->table('order')->first((int) $stdOrder, $r['label']) === '__STD Bedarf') {
            $stdBedarf = (int) $stdOrder;
        }
    }
    $pruefe($stdGesetzt === [$apiFirma], 'Stefan 16.12.: the standard shops keep firms of the register only (' . implode(',', $stdGesetzt) . ')');
    $pruefe($stdBedarf > 0 && (new StockService())->askedFirms($stdBedarf) === [$apiFirma] && (new StockService())->askedFirms($bomBedarf) === $stdVorher,
        'Stefan 16.12.: a new demand starts asked at the standard shops; an existing demand keeps what it is asked at');
    $_GET     = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $stdBedarf];
    $stdSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET     = [];
    $pruefe(str_contains($stdSeite, 'Alle Shops abfragen') && str_contains($stdSeite, 'name="op" value="askall"'), 'Stefan 16.12.: a demand asked at shops offers «Alle Shops abfragen»');
    $stdFragen = [];
    $stdFake   = static function (mixed $o, string $q) use ($apiShop, &$stdFragen): array {
        $o           = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];
        $stdFragen[] = $q;
        $o['list']   = [...(array) ($o['list'] ?? []), ['merchant' => $apiShop, 'number' => $q . '-SHOP', 'maker_number' => $q, 'stock' => 100000, 'currency' => 'EUR', 'breaks' => [[1, '0.10']]]];

        return $o;
    };
    add_filter('taxmod_supplier_offers', $stdFake, 10, 2);
    TaxmodStock\WordPress\Admin\Notice::take();
    (new ReflectionMethod(TaxmodStock\WordPress\Admin\PurchasePage::class, 'askAll'))->invoke(new TaxmodStock\WordPress\Admin\PurchasePage(), $stdBedarf);
    remove_filter('taxmod_supplier_offers', $stdFake, 10);
    $stdHinweis = TaxmodStock\WordPress\Admin\Notice::take();
    $stdPreise  = [];
    foreach ((new StockService())->demandCartOffers($stdBedarf) as $line) {
        $stdPreise = [...$stdPreise, ...array_map(static fn (array $o): string => (string) $o['number'], array_filter($line['offers'], static fn (array $o): bool => ($o['merchant'] ?? '') === $apiShop))];
    }
    $pruefe($stdFragen !== [] && $stdPreise !== [] && str_contains($stdHinweis, 'Alle Shops: 1 Preis übernommen') && str_contains($stdHinweis, 'Nichts bestellt'),
        'Stefan 16.12.: «Alle Shops abfragen» fills the columns of the demand\'s shops (' . wp_strip_all_tags($stdHinweis) . ')');
    (new TaxmodStock\WordPress\Admin\SettingsPage())->save(['taxmod_stock_standard_shops_sent' => '1', 'taxmod_stock_standard_shops' => []]);
    $pruefe((new StockService())->standardShops() === [], 'Stefan 16.12.: standard shops can be emptied again');

    // Stefan 16.12. (Karte «Jetzt mitbauen», changes D-1314): the latest price stays at the «Bezugsquelle» — a shop's answer and a
    // receipt write it (price each, from which quantity, of which day), a demand shows it in the shop's column without asking,
    // marked «Gespeichert …»; it is no answer, so asking the shop again renews it; an older price never hides a newer one.
    $preisFelder = $apply([
        $field('qu_preis', (string) $c1Quellen['qu'], '__Preis je Stück', 4232, 'composition', '0..1'),
        $field('qu_ab', (string) $c1Quellen['qu'], '__Ab Menge', 1171, 'composition', '0..1'),
        $field('qu_vom', (string) $c1Quellen['qu'], '__Preis vom', 1183, 'composition', '0..1'),
    ])['refs'] ?? [];
    $opt = get_option('taxmod_stock_structure');
    if (is_array($opt) && isset($preisFelder['qu_preis'], $preisFelder['qu_ab'], $preisFelder['qu_vom'])) {
        $opt['fields'] += ['source_price' => (int) $preisFelder['qu_preis'], 'source_price_quantity' => (int) $preisFelder['qu_ab'], 'source_price_date' => (int) $preisFelder['qu_vom']];
        update_option('taxmod_stock_structure', $opt);
    }
    $prDing = (new StockService())->createThing('__PREIS Teil', $r['teile']);
    (new StockService())->saveSources($prDing, [0 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => '__PREIS-1']]);
    (new StockService())->reorder([$prDing => '1'], null, '__PREIS Bedarf');
    $prDienst = new StockService();
    $prBedarf = 0;
    foreach ($prDienst->table('order')->ids() as $prOrder) {
        if ($prDienst->purchasing()->isDemand((int) $prOrder, $prDienst->table('order')) && $prDienst->table('order')->first((int) $prOrder, $r['label']) === '__PREIS Bedarf') {
            $prBedarf = (int) $prOrder;
        }
    }
    (new StockService())->setAsked($prBedarf, [$apiFirma]);
    $prPreis = '0.20';
    $prFragen = 0;
    $prFake  = static function (mixed $o, string $q) use ($apiShop, &$prPreis, &$prFragen): array {
        $o = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];
        if ($q === '__PREIS-1') {
            $prFragen++;
            $o['list'] = [...(array) ($o['list'] ?? []), ['merchant' => $apiShop, 'number' => $q, 'stock' => 1000, 'currency' => 'EUR', 'breaks' => [[1, $prPreis]]]];
        }

        return $o;
    };
    add_filter('taxmod_supplier_offers', $prFake, 10, 2);
    $prErst    = (new StockService())->askShopApi($prBedarf, $apiFirma);
    $prErstGes = (new StockService())->storedPrices([$prDing])[$prDing][0] ?? [];
    delete_transient('taxmod_stock_cart_offers');
    $prAngebot = array_values(array_filter((new StockService())->demandCartOffers($prBedarf)[0]['offers'] ?? [], static fn (array $o): bool => ($o['merchant'] ?? '') === $apiShop));
    $_GET      = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $prBedarf];
    $prSeite   = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET      = [];
    $prPreis   = '0.18';
    $prZweit   = (new StockService())->askShopApi($prBedarf, $apiFirma);
    remove_filter('taxmod_supplier_offers', $prFake, 10);
    $prZweitGes = (new StockService())->storedPrices([$prDing])[$prDing][0] ?? [];
    $pruefe(($prErst['stored'] ?? 0) === 1 && abs((float) ($prErstGes['price'] ?? 0) - 0.2) < 1e-9 && ($prErstGes['merchant'] ?? '') === $apiShop && ($prErstGes['date'] ?? '') === current_time('Y-m-d'),
        'Stefan 16.12.: a shop\'s answer stays at the matching «Bezugsquelle» with its day (' . json_encode($prErstGes) . ')');
    $pruefe(count($prAngebot) === 1 && TaxmodStock\Core\StoredSourcePrice::isStored($prAngebot[0]) && str_contains($prSeite, 'Gespeichert ' . current_time('d.m.Y')),
        'Stefan 16.12.: without the shop\'s cached answer the demand shows the stored price, marked «Gespeichert …», without a call (' . json_encode($prAngebot) . ')');
    // Stefan 28.12. («wenn es veraltet ist, wird es halt neu gesucht»): a fresh stored price counts as the shop's answer — no call.
    $pruefe($prFragen === 1 && ($prZweit['asked'] ?? -1) === 0 && abs((float) ($prZweitGes['price'] ?? 0) - 0.2) < 1e-9,
        'Stefan 28.12.: a fresh stored price is not asked again (' . $prFragen . ' · ' . json_encode($prZweitGes) . ')');
    // … an old one is asked anew and written again.
    $prAltDing = (new StockService())->createThing('__PREIS Alt', $r['teile']);
    (new StockService())->saveSources($prAltDing, [0 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => '__PREIS-1']]);
    (new StockService())->rememberSourcePrices([['thing' => $prAltDing, 'firm' => $apiFirma, 'number' => '__PREIS-1', 'price' => 0.5, 'quantity' => 1.0, 'date' => '2020-01-01']]);
    (new StockService())->reorder([$prAltDing => '1'], $prBedarf, '');
    delete_transient('taxmod_stock_cart_offers');
    add_filter('taxmod_supplier_offers', $prFake, 10, 2);
    $prDritt = (new StockService())->askShopApi($prBedarf, $apiFirma);
    remove_filter('taxmod_supplier_offers', $prFake, 10);
    $prAltGes = (new StockService())->storedPrices([$prAltDing])[$prAltDing][0] ?? [];
    $pruefe(($prDritt['asked'] ?? 0) === 1 && $prFragen === 2 && abs((float) ($prAltGes['price'] ?? 0) - 0.18) < 1e-9 && ($prAltGes['date'] ?? '') === current_time('Y-m-d'),
        'Stefan 28.12.: a stored price older than the fresh days is asked anew and written again (' . json_encode($prDritt) . ' · ' . json_encode($prAltGes) . ')');
    // The receipt's part (purchase number, firm of the order) is checked in source-pack-check.php.
    $prAlt = (new StockService())->rememberSourcePrices([['thing' => $prDing, 'firm' => $apiFirma, 'number' => '__preis-1', 'price' => 0.5, 'quantity' => 1.0, 'date' => '2020-01-01']]);
    $pruefe($prAlt === 0 && abs((float) (((new StockService())->storedPrices([$prDing])[$prDing][0] ?? [])['price'] ?? 0) - 0.2) < 1e-9,
        'Stefan 16.12.: an older price never hides the newer one at the source');

    // Live 28.12. (TME Quick Buy found none of the maker numbers): a cart line «{nr!}» takes only the supplier's own numbers.
    $koDing  = (new StockService())->createThing('__KORB Teil', $r['teile']);
    $koOhne  = (new StockService())->createThing('__KORB Ohne', $r['teile']);
    (new StockService())->saveSources($koDing, [0 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => '__KORB-1']]);
    (new StockService())->reorder([$koDing => '3', $koOhne => '4'], null, '__KORB Bedarf');
    $koDienst = new StockService();
    $koBedarf = 0;
    foreach ($koDienst->table('order')->ids() as $koOrder) {
        if ($koDienst->table('order')->first((int) $koOrder, $r['label']) === '__KORB Bedarf') {
            $koBedarf = (int) $koOrder;
        }
    }
    $koZeilen = array_column((new StockService())->demandCartOffers($koBedarf), 'purchase', 'thing');
    (new StockService())->sourcePosition($koBedarf, (int) ($koZeilen[$koDing] ?? 0), null, $apiShop, '__KORB-1', null);
    (new StockService())->sourcePosition($koBedarf, (int) ($koZeilen[$koOhne] ?? 0), null, $apiShop, '', null);
    $koDienst = new StockService();
    $koEntwurf = 0;
    foreach ($koDienst->table('order')->ids() as $koOrder) {
        if (in_array((string) ($koZeilen[$koDing] ?? 0), $koDienst->table('order')->all((int) $koOrder, $koDienst->structure()->field('order_lines')), true)) {
            $koEntwurf = (int) $koOrder;
        }
    }
    $koKorb = TaxmodStock\Core\CartFile::build('', '{nr!};{menge}', (new StockService())->cartRows($koEntwurf, $apiFirma));
    $pruefe(in_array('__KORB-1;3', $koKorb->lines, true) && in_array('__KORB Ohne', $koKorb->foreign, true) && $koKorb->missing === [],
        'Live 28.12.: «{nr!}» puts only the supplier\'s own numbers into the cart, the rest listed as still without it (' . json_encode([$koKorb->lines, $koKorb->foreign]) . ')');
    // Stefan 28.12. («die einmal ausgewählten Ergebnisse in die Materialien reinschreiben mit Datum»): «Zuordnen» stores the hit's price.
    $prZeile = (int) (array_values(array_filter((new StockService())->demandCartOffers($prBedarf), static fn (array $l): bool => $l['thing'] === $prDing))[0]['purchase'] ?? 0);
    (new StockService())->assignOffer($prBedarf, $prZeile, $apiShop, '__PREIS-1', '', '0.15', 500);
    $prGewaehlt = (new StockService())->storedPrices([$prDing])[$prDing][0] ?? [];
    $pruefe(abs((float) ($prGewaehlt['price'] ?? 0) - 0.15) < 1e-9 && ($prGewaehlt['date'] ?? '') === current_time('Y-m-d'),
        'Stefan 28.12.: «Zuordnen» writes the chosen price with its day at the «Bezugsquelle» (' . json_encode($prGewaehlt) . ')');

    // Stefan 28.12. (50 wanted, TME sells 100s — cheaper than 50 at Mouser): the column prices what is bought, names it, and
    // «Bestellungen erzeugen» buys it; the rest stays free stock at the receipt.
    $mgDing = (new StockService())->createThing('__MENGE Teil', $r['teile']);
    (new StockService())->saveSources($mgDing, [0 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => '__MENGE-1']]);
    (new StockService())->reorder([$mgDing => '50'], null, '__MENGE Bedarf');
    $mgBedarf = 0;
    foreach ((new StockService())->table('order')->ids() as $mgOrder) {
        if ((new StockService())->table('order')->first((int) $mgOrder, $r['label']) === '__MENGE Bedarf') {
            $mgBedarf = (int) $mgOrder;
        }
    }
    (new StockService())->setAsked($mgBedarf, [$apiFirma]);
    $mgFake = static function (mixed $o, string $q) use ($apiShop): array {
        $o = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];
        if ($q === '__MENGE-1') {
            $o['list'] = [...(array) ($o['list'] ?? []), ['merchant' => $apiShop, 'number' => $q, 'stock' => 15200, 'currency' => 'EUR', 'min' => 100, 'mult' => 100, 'breaks' => [[100, '0.00785'], [1000, '0.0006']]]];
        }

        return $o;
    };
    add_filter('taxmod_supplier_offers', $mgFake, 10, 2);
    (new StockService())->askShopApi($mgBedarf, $apiFirma);
    remove_filter('taxmod_supplier_offers', $mgFake, 10);
    $mgZeile = (int) ((new StockService())->demandCartOffers($mgBedarf)[0]['purchase'] ?? 0);
    $_GET    = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $mgBedarf];
    $mgSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET    = [];
    $pruefe(str_contains($mgSeite, 'kauft 100 Stück') && str_contains($mgSeite, 'ab 1000 Stück: 0,60') && str_contains($mgSeite, '0,79'),
        'Stefan 28.12.: the shop\'s column prices the 100 it sells for 50 wanted, names them and a cheaper higher break');
    // Prüftor 28.12.: minimum and steps come from the kept offer, not from the form — a posted mult of 1000 still buys 100.
    (new StockService())->sourcePicked($mgBedarf, [$mgZeile => ['merchant' => $apiShop, 'number' => '__MENGE-1', 'price' => '0.0079', 'min' => 1000, 'mult' => 1000]]);
    $mgMenge = 0.0;
    $mgListe = new StockService();
    foreach ($mgListe->table('purchase')->ids() as $mgKauf) {
        if ((int) ($mgListe->table('purchase')->first((int) $mgKauf, $mgListe->structure()->field('purchase_model')) ?? 0) === $mgDing) {
            $mgMenge += (float) ($mgListe->table('purchase')->first((int) $mgKauf, $mgListe->structure()->field('purchase_quantity')) ?? 0);
        }
    }
    $pruefe(abs($mgMenge - 100.0) < 1e-9, 'Stefan 28.12.: «Bestellungen erzeugen» buys the 100 the shop sells, not the 50 wanted — a posted mult of 1000 is not read (' . $mgMenge . ')');

    // Stefan 12.12. (Karte «Jetzt bauen», D-1758): a shop of the demand without a hit stands in 🔍 as a row of its own —
    // Art.-Nr. and price by hand, «Bestellen» into its list (op source, as «Von Hand»).
    (new StockService())->setAsked($apiBedarf, [$apiFirma]);
    $leer = static fn (mixed $o): array => ['list' => [], 'errors' => [], 'notes' => []];
    add_filter('taxmod_supplier_offers', $leer, 99, 1);
    $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'angebote', 'order' => (string) $apiBedarf, 'purchase' => (string) $apiZeile, 'q' => '__KEIN-TREFFER', 'suchen' => '1'];
    $leerSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET = [];
    remove_filter('taxmod_supplier_offers', $leer, 99);
    (new StockService())->setAsked($apiBedarf, [$apiFirma], false);
    $leerForm = 'taxmod-shoprow-' . $apiZeile . '-' . $apiFirma;
    $pruefe(str_contains($leerSeite, 'id="' . $leerForm . '"') && str_contains($leerSeite, 'title="Bei ' . esc_attr($apiShop) . ' bestellen: Position in die Einkaufsliste dieses Shops"')
        && (bool) preg_match('~name="number"[^>]*form="' . $leerForm . '"|form="' . $leerForm . '"[^>]*name="number"~', $leerSeite) && str_contains($leerSeite, 'kein Treffer'),
        'D-1758: a shop of the demand without a hit stands in 🔍 as a row with Art.-Nr., price and «Bestellen» (' . $apiShop . ')');
    $pruefe((bool) preg_match('~<input[^>]*name="number"[^>]*form="' . $leerForm . '"[^>]*>|<input[^>]*form="' . $leerForm . '"[^>]*name="number"[^>]*>~', $leerSeite, $leerNr) && str_contains($leerNr[0], 'value="' . esc_attr($apiNr) . '"'),
        'e2e 12.12. (0.64.392): that row\'s Art.-Nr. is the material\'s «Bezugsquelle» at the shop (' . $apiNr . ')');

    // Stefan 28.12. (AliExpress item number brought EPROMs): a shop's own number asks only that shop — the word-search hits of
    // others to it, and their errors, are left out; its exact hit stands first.
    $fremd = static function (mixed $o, string $q) use ($apiShop, $apiNr): array {
        $o = is_array($o) ? $o : ['list' => [], 'errors' => [], 'notes' => []];
        $o['list'] = [...(array) ($o['list'] ?? []),
            ['merchant' => '__Fremd', 'number' => '__FREMD-' . $q, 'price' => '0.01', 'currency' => 'EUR', 'stock' => 5],
            ['merchant' => $apiShop, 'number' => $q === $apiNr ? $apiNr : '__AEHNLICH', 'price' => '0.90', 'currency' => 'EUR', 'stock' => 5]];
        $o['errors']['__Fremd'] = '__FREMD-FEHLER';

        return $o;
    };
    add_filter('taxmod_supplier_offers', $fremd, 99, 2);
    $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'angebote', 'order' => (string) $apiBedarf, 'purchase' => (string) $apiZeile, 'suchen' => '1'];
    $fremdSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'angebote', 'order' => (string) $apiBedarf, 'purchase' => (string) $apiZeile, 'q' => $apiNr, 'suchen' => '1'];
    $tippSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET = [];
    remove_filter('taxmod_supplier_offers', $fremd, 99);
    $pruefe(str_contains($fremdSeite, '>' . $apiNr . '<') && ! str_contains($fremdSeite, '__FREMD-' . $apiNr) && ! str_contains($fremdSeite, '__AEHNLICH') && ! str_contains($fremdSeite, '__FREMD-FEHLER'),
        'Stefan 28.12.: a source number asks only its shop — other shops\' hits and errors to it are left out');
    $pruefe(str_contains($tippSeite, '__FREMD-' . $apiNr) && strpos($tippSeite, '>' . $apiNr . '<') !== false && strpos($tippSeite, '>' . $apiNr . '<') < (int) strpos($tippSeite, '__FREMD-' . $apiNr),
        'Stefan 28.12.: a typed search shows every shop, the exact hit first even when another is cheaper');
    // Stefan 28.12. (Mouser «InvalidCharacters» on «RX24/100W-4Ω±1%»): a number with signs outside ASCII is not asked.
    $ohmDing = (new StockService())->createThing('__OHM Teil', $r['teile']);
    (new StockService())->saveSources($ohmDing, [0 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => 'RX24/100W-4Ω±1%'], 1 => [(string) $c1Quellen['qu_firma'] => (string) $apiFirma, (string) $c1Quellen['qu_nr'] => 'RX24-4R']]);
    $ohmFragen = array_column((new StockService())->offerQueries($ohmDing, '__OHM Teil'), 'query');
    $pruefe(! in_array('RX24/100W-4Ω±1%', $ohmFragen, true) && in_array('RX24-4R', $ohmFragen, true), 'Stefan 28.12.: a number with Ω or ± is not sent to the shops (' . implode(', ', $ohmFragen) . ')');

    // Stefan 12.12. (Karte «Zuordnen, bleibt im Bedarf»): a hit taken in 🔍 only assigns — number to the material, the shop
    // a column with the price in euro; the position stays in the demand, no draft is made.
    $zuVorher = (new StockService())->table('order')->all($apiBedarf, (new StockService())->structure()->field('order_lines'));
    (new StockService())->assignOffer($apiBedarf, $apiZeile, $apiShop, '__API-ZUGEORDNET', 'MK-ZU', '0.5', 7);
    $zuSpalte = [];
    foreach ((new StockService())->demandCartOffers($apiBedarf) as $zuLine) {
        if ($zuLine['purchase'] === $apiZeile) {
            $zuSpalte = array_values(array_filter($zuLine['offers'], static fn (array $o): bool => ($o['number'] ?? '') === '__API-ZUGEORDNET'));
        }
    }
    $pruefe((new StockService())->table('order')->all($apiBedarf, (new StockService())->structure()->field('order_lines')) === $zuVorher
        && in_array($apiFirma, (new StockService())->askedFirms($apiBedarf), true) && (float) ($zuSpalte[0]['price'] ?? 0) === 0.5,
        'Stefan 12.12.: «Zuordnen» in 🔍 puts number and price into the shop\'s column; the position stays in the demand');

    // Stefan 18.12. «kein Link zu AliExpress»: «Zuordnen» keeps the offer's page (http/https only) and the shop's column of
    // the demand links the number to it (the cheapest of the shop stands there); a javascript: address is dropped.
    $liAngebote = static function () use ($apiBedarf, $apiZeile): array {
        foreach ((new StockService())->demandCartOffers($apiBedarf) as $liLine) {
            if ($liLine['purchase'] === $apiZeile) {
                return array_column($liLine['offers'], null, 'number');
            }
        }

        return [];
    };
    (new StockService())->assignOffer($apiBedarf, $apiZeile, $apiShop, '__API-LINK', 'MK-LI', '0.2', null, 'https://example.test/item/__API-LINK.html');
    $liOffers = $liAngebote();
    $_GET = ['page' => TaxmodStock\WordPress\Admin\PurchasePage::PAGE, 'tab' => 'bedarf', 'bedarf' => (string) $apiBedarf];
    $liSeite = (new TaxmodStock\WordPress\Admin\PurchasePage())->render();
    $_GET = [];
    // Stefan 30.12. («wenn er einmal zugewiesen hat, macht er das nicht mehr»): the next choice at the same shop replaces this one.
    (new StockService())->assignOffer($apiBedarf, $apiZeile, $apiShop, '__API-JS', 'MK-JS', '0.3', null, 'javascript:alert(1)');
    $jsOffers = $liAngebote();
    $pruefe(($liOffers['__API-LINK']['url'] ?? '') === 'https://example.test/item/__API-LINK.html' && isset($jsOffers['__API-JS']) && ! isset($jsOffers['__API-JS']['url']),
        'Stefan 18.12.: «Zuordnen» stores the offer\'s page (http/https only, javascript: dropped)');
    $pruefe(isset($liOffers['__API-LINK']) && ! isset($jsOffers['__API-LINK']),
        'Stefan 30.12.: a new choice at the same shop replaces the earlier one in the column');
    $pruefe(str_contains($liSeite, 'href="https://example.test/item/__API-LINK.html"') && ! str_contains($liSeite, 'href="javascript:'),
        'Stefan 18.12. «kein Link zu AliExpress»: the shop\'s column of the demand links the number to the offer\'s page');
    (new StockService())->setAsked($apiBedarf, [$apiFirma], false);
    delete_transient('taxmod_stock_cart_offers');
}

// Stefan 12.12. live (0.64.386) «wenn ich was aus'm Bedarf lösche, springt der raus»: an act without its own way back
// returns to the demand it was pressed on (`bedarf`), not the demand list; elsewhere it keeps `order`.
$zurueck = new ReflectionMethod(TaxmodStock\WordPress\Admin\PurchasePage::class, 'backTo');
$imBedarf = $zurueck->invoke(null, 'bedarf', 4711);
$imEntwurf = $zurueck->invoke(null, 'bestellen', 4711);
$pruefe(($imBedarf['bedarf'] ?? 0) === 4711 && ! isset($imBedarf['order']) && ($imEntwurf['order'] ?? 0) === 4711
    && str_contains(TaxmodStock\WordPress\Admin\PurchasePage::url($imBedarf), 'bedarf=4711'), 'Bedarf: «Position entfernen» führt zurück auf die Bedarfsseite (back=bedarf), nicht auf die Liste');
// Stefan 12.12. (Bild «Angekommen» mit Bedarf 68480 ohne Haken): a demand opened by a «Wareneingang» link goes to «Einkauf».
if ($apiBedarf > 0) {
    $nachEinkauf = TaxmodStock\WordPress\Admin\PurchasePage::draftUrl($apiBedarf);
    $pruefe($nachEinkauf !== null && str_contains($nachEinkauf, 'bedarf=' . $apiBedarf) && TaxmodStock\WordPress\Admin\PurchasePage::draftUrl(PHP_INT_MAX) === null,
        'Wareneingang: a link to a demand opens it in «Einkauf», not under «Angekommen»');
}

// Stefan 13.12. «springt ins Material statt in den Ablängen-Dialog» (1×34 rest): a length made by «Zerlegen» gets a
// Lager record with the strip's «Teilbar nach», so the stock's «?zerlegen=<lot>-<place>» opens its dialog; a strip
// without a Lager record of its own is splittable by its poles.
$leiste = $apply([
    $field('pole', $r['teile'], '__Polzahl', 4232, 'composition', '0..1'),
    $field('raster', $r['teile'], '__Raster', 4232, 'composition', '0..1'),
    $field('lage', $r['teile'], '__Ausrichtung', 1175, 'composition', '0..1'),
    $field('teilbar', $r['mat'], '__Teilbar nach', 1175, 'composition', '0..1'),
    $field('schwund', $r['mat'], '__Schwund je Schnitt', 1171, 'composition', '0..1'),
]);
$lf = (array) ($leiste['refs'] ?? []);
$struktur['fields'] += ['connector_poles' => (int) ($lf['pole'] ?? 0), 'connector_pitch' => (int) ($lf['raster'] ?? 0), 'connector_orientation' => (int) ($lf['lage'] ?? 0),
    'lager_split_by' => (int) ($lf['teilbar'] ?? 0), 'lager_cut_loss' => (int) ($lf['schwund'] ?? 0)];
update_option(StockService::OPTION, $struktur);
$teilWert = static fn (string $n): array => ['neu' => ['4234' => $n]];
$leistenSatz = static fn (string $ref, string $name, string $pole): array => ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $r['teile'], 'values' => [
    (string) $r['label'] => $name, (string) $lf['pole'] => $teilWert($pole), (string) $lf['raster'] => $teilWert('2.54'), (string) $lf['lage'] => 'gerade',
]];
$leisten = $apply([
    $leistenSatz('l10', '__Leiste 1×10', '10'),
    $leistenSatz('l8', '__Leiste 1×8 ohne Lager-Satz', '8'),
    ['op' => 'create_record', 'ref' => 'l10lager', 'node' => (string) $r['mat'], 'values' => [
        (string) $r['m_ding'] => '@l10', (string) $r['m_einz'] => '0', (string) $lf['teilbar'] => (string) $lf['pole'],
    ]],
]);
$l10 = (int) ($leisten['refs']['l10'] ?? 0);
$l8  = (int) ($leisten['refs']['l8'] ?? 0);
(new StockService())->bookInventory([new InventoryRow($l10, null, '__Leiste 1×10', '1', null, '')], '2026-12-13', '__Leisten');
$teilen = new StockService();
$los10  = $teilen->ledger()->lotsOf($l10)[0] ?? 0;
$pruefe($l10 > 0 && isset($teilen->splittable([$l10])[$l10]) && isset($teilen->splittable([$l8])[$l8]), 'Stefan 13.12.: a strip with «Teilbar nach» and one without a Lager record of its own are splittable');
$teilen->splitStrips($los10, $r['lager'], [4], 1, 0, '2026-12-13', '__Zerlegen 1×10');
$nachher = new StockService();
$laengen = array_values(array_filter(array_map('intval', $nachher->tableOf($r['teile'])->ids()),
    static fn (int $ding): bool => $ding !== $l10 && (string) $nachher->tableOf($r['teile'])->first($ding, $r['label']) === '__Leiste 1×10'));
$teilbar = array_filter($laengen, static function (int $ding) use ($nachher, $lf): bool {
    $satz = $nachher->lagerRecordOf($ding);

    return $satz !== null && (string) $nachher->table('lager')->first($satz, $lf['teilbar']) === (string) $lf['pole'] && isset($nachher->splittable([$ding])[$ding]);
});
$pruefe(count($laengen) === 2 && count($teilbar) === 2, 'Stefan 13.12.: both cut lengths (4 and 6 polig) get a Lager record with the strip\'s «Teilbar nach» and stay splittable');
$rest = $laengen[0] ?? 0;
$restLos = $rest > 0 ? ($nachher->ledger()->lotsOf($rest)[0] ?? 0) : 0;
$_GET['zerlegen'] = $restLos . '-' . $r['lager'];
$restDialog = $restLos > 0 ? (string) (new ReflectionMethod(StockPage::class, 'splitDialog'))->invoke(new StockPage(), $rest, $restLos, $r['lager'], 1.0) : '';
unset($_GET['zerlegen']);
$pruefe(str_contains($restDialog, 'data-open="taxmod-stock-split-' . $restLos . '-' . $r['lager'] . '"'), 'Stefan 13.12.: «?zerlegen=<lot>-<place>» on a cut length opens the «Zerlegen» dialog');

// Stefan 28.12. «wieder was Generisches» (Auftrag 87247, U1 «Buchsenleiste 1×10» ohne Kontaktart): a piece naming no «Kontaktart»
// is cut from a strip of any kind and books the length of the source's kind with its rest; a piece naming one never gets another.
// The pieces go to another place than the strip's: a cut never takes from the place it books into.
$kontakt = $apply([$field('kontakt', $r['teile'], '__Kontaktart', 1175, 'composition', '0..1')]);
$kf      = (int) ($kontakt['refs']['kontakt'] ?? 0);
$struktur['fields']['connector_contact'] = $kf;
update_option(StockService::OPTION, $struktur);
$mitKontakt = static fn (string $ref, string $name, string $pole, ?string $art): array => ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $r['teile'], 'values' => [
    (string) $r['label'] => $name, (string) $lf['pole'] => $teilWert($pole), (string) $lf['raster'] => $teilWert('2.54'), (string) $lf['lage'] => 'gerade',
] + ($art === null ? [] : [(string) $kf => $art])];
$kl = (array) ($apply([
    $mitKontakt('f40', '__K Feder 1×40', '40', 'Feder'),
    $mitKontakt('f10', '__K Feder 1×10', '10', 'Feder'),
    $mitKontakt('g10', '__K Buchsenleiste 1×10', '10', null),
    $mitKontakt('r10', '__K Rund 1×10', '10', 'Rund'),
])['refs'] ?? []);
[$f40, $f10, $g10, $r10] = [(int) ($kl['f40'] ?? 0), (int) ($kl['f10'] ?? 0), (int) ($kl['g10'] ?? 0), (int) ($kl['r10'] ?? 0)];
(new StockService())->bookInventory([new InventoryRow($f40, null, '__K Feder 1×40', '2', null, '')], '2026-12-28', '__Kontaktart');
$kQuellen = (array) apply_filters('taxmod_stock_cut_sources', null, ['things' => [$g10 => 1, $r10 => 1], 'except' => 0]);
$pruefe(in_array($f40, array_column((array) ($kQuellen[$g10] ?? []), 'thing'), true),
    'Stefan 28.12.: a «Buchsenleiste 1×10» without Kontaktart is offered the Federkontakt 1×40 to cut from');
$pruefe(! in_array($f40, array_column((array) ($kQuellen[$r10] ?? []), 'thing'), true),
    'D-1724: a Rundkontakt piece is never offered a Federkontakt strip');
$kLos   = (new StockService())->ledger()->lotsOf($f40)[0] ?? 0;
$kAntw  = apply_filters('taxmod_stock_book_cut', null, ['reference' => 1, 'into' => $r['platz'], 'cuts' => [['from' => $kLos, 'thing' => $g10, 'pieces' => 1]], 'date' => '2026-12-28', 'pieces' => true]);
$kNach  = new StockService();
$kStk   = is_array($kAntw) ? (array) ($kAntw['pieces'][0] ?? []) : [];
$kTeile = $kNach->tableOf($r['teile']);
$kRest  = array_values(array_filter(array_map('intval', $kTeile->ids()), static fn (int $ding): bool => ! in_array($ding, [$f40, $f10, $g10, $r10], true)
    && (string) $kTeile->first($ding, $kf) === 'Feder' && $kNach->ledger()->stockOf($ding) > 1e-9));
$pruefe(is_array($kAntw) && (int) ($kStk['thing'] ?? 0) === $f10 && (int) ($kStk['quantity'] ?? 0) === 1 && $kNach->ledger()->stockOf($g10) < 1e-9,
    'Stefan 28.12.: the cut books the Federkontakt 1×10 length, never a generic piece (' . (is_wp_error($kAntw) ? $kAntw->get_error_code() : 'ok') . ')');
$pruefe(count($kRest) === 1 && abs($kNach->ledger()->stockOf($f40) - 1.0) < 1e-9,
    'Stefan 28.12.: the rest of the Federkontakt strip is a Federkontakt length, one strip of two stays whole');
$kFalsch = apply_filters('taxmod_stock_book_cut', null, ['reference' => 1, 'into' => $r['platz'], 'cuts' => [['from' => $kLos, 'thing' => $r10, 'pieces' => 1]], 'date' => '2026-12-28']);
$pruefe($kFalsch instanceof WP_Error && abs($kNach->ledger()->stockOf($f40) - 1.0) < 1e-9 && (new StockService())->ledger()->stockOf($r10) < 1e-9,
    'D-1724: cutting a Rundkontakt piece from a Federkontakt strip is refused, nothing booked');

// Earth e2e 16.12.: «lieferbar zuerst» — offers come through the supplier filter as the shop modules bring them; one in stock stands
// before a cheaper one that cannot deliver, and one without a stock figure counts as deliverable.
$angebote = static fn (mixed $offers, string $query): array => [
    ['merchant' => '__sc Cheap', 'price' => '0.10', 'currency' => 'EUR', 'stock' => 0],
    ['merchant' => '__sc Dear', 'price' => '0.50', 'currency' => 'EUR', 'stock' => 100],
    ['merchant' => '__sc Unknown', 'price' => '0.30', 'currency' => 'EUR'],
];
add_filter('taxmod_supplier_offers', $angebote, 999, 2);
$rang = array_column(\TaxmodStock\Core\OfferComparison::rank((array) apply_filters('taxmod_supplier_offers', [], 'BC547'), 5, static fn (): ?float => null), 'merchant');
remove_filter('taxmod_supplier_offers', $angebote, 999);
$pruefe(array_values(array_filter($rang, static fn (mixed $m): bool => str_starts_with((string) $m, '__sc '))) === ['__sc Unknown', '__sc Dear', '__sc Cheap'],
    'Earth e2e 16.12.: deliverable offers first (unknown stock counts as deliverable), a cheaper one without stock below');

if ($etikettUebersprung > 0) {
    echo "  skip Etikettenmodul nicht aktiv, {$etikettUebersprung} Etiketten-Zusagen übersprungen (D-1296)\n";
}
echo $fehler === 0 ? "all green ({$kind})\n" : "{$fehler} red ({$kind})\n";
exit($fehler === 0 ? 0 : 1);
