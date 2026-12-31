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
use TaxmodStock\WordPress\Admin\StockPage;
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

// Stefan 30.12.2026 («Ja, je Bestellung»): «Eingebucht» lists orders, the booked items stand in each order's details.
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'booked', 'order' => $order];
$html = (new InboundPage())->render();
$form = 'taxmod-stock-bookout-' . $lot . '-' . $place . '-form';
$pruefe(preg_match('/<td class="taxmod-stock-receipt-acts">(?:(?!<\/td>).)*?id="' . preg_quote($form, '/') . '"/s', $html) === 1,
    'S13: the booked order item carries the «Ausbuchen» dialog in its action cell (' . $form . ')');
$pruefe(preg_match('/id="' . preg_quote($form, '/') . '"[^>]*action="[^"]*admin-post\.php".*?name="lot" value="' . $lot . '".*?name="place" value="' . $place . '".*?value="verbrauch"/s', $html) === 1,
    'S13: the dialog fixes lot and place and posts the consumption');

// Earth r80 (1.9.21): «Ausbuchen» without «Art» booked nothing and said nothing; the quantity was gone. The real handler, its redirect
// caught: a refused «Ausbuchen» (here for a material the lot is not of — this model has no kinds below «Verbrauch») goes back where the dialog
// was, the error waits there, the stock is untouched.
$zurueck = admin_url('admin.php?page=' . InboundPage::PAGE . '&tab=booked&order=' . $order);
delete_transient(StockPage::NOTICE . get_current_user_id());
$_POST = $_REQUEST = ['action' => StockPage::ACTION, '_wpnonce' => wp_create_nonce(StockPage::ACTION), 'booking' => 'verbrauch', 'thing' => (string) (int) $refs['lager'],
    'lot' => (string) $lot, 'place' => (string) $place, 'quantity' => '2', 'reason' => '', 'return' => rawurlencode($zurueck), 'in_dialog' => '1'];
$wohin = '';
$weg   = static function (string $to): never {
    throw new RuntimeException('r80 redirect ' . $to);
};
add_filter('wp_redirect', $weg, 1);
try {
    (new StockPage())->handle();
} catch (RuntimeException $redirect) {
    if (! str_starts_with($redirect->getMessage(), 'r80 redirect ')) {
        throw $redirect;
    }
    $wohin = substr($redirect->getMessage(), strlen('r80 redirect '));
}
remove_filter('wp_redirect', $weg, 1);
$_POST = $_REQUEST = [];
$gesagt = get_transient(StockPage::NOTICE . get_current_user_id());
$pruefe(is_array($gesagt) && ($gesagt['type'] ?? '') === 'error' && count((new InboundService(new StockService()))->lotsOf($purchase)) === 1,
    'Earth r80: a refused «Ausbuchen» says why, nothing booked (' . json_encode($gesagt) . ')');
$pruefe(str_starts_with($wohin, $zurueck), 'Earth r80: a refused «Ausbuchen» goes back where its dialog was (' . $wohin . ')');
parse_str((string) parse_url($wohin, PHP_URL_QUERY), $_GET);
$_GET  = $_GET + ['page' => InboundPage::PAGE];
$seite = (new InboundPage())->render();
$_GET  = [];
$pruefe(str_contains($seite, 'notice notice-error inline') && str_contains($seite, esc_html((string) ($gesagt['text'] ?? '-'))), 'Earth r80/r83: the page it goes back to shows the error on the page (inline, not only in the message field), its words included');
$pruefe(get_transient(StockPage::NOTICE . get_current_user_id()) === false, 'Earth r80: shown once, the error is taken');
// D-1921: the modeller marks the kind required (ModelDoor::controls `$required`), the module no longer patches the markup.
$pflicht = (new StockService())->consumptionControls()['kind'];
$pruefe($pflicht === '' || (preg_match_all('/<select[^>]*\brequired\b/', $pflicht) === 1 && str_contains($pflicht, '<option value="" selected>')),
    'Earth r80: «Art» of Ausbuchen is required, once, nothing chosen in advance (' . substr($pflicht, 0, 160) . ')');

// Grundlast 30.12. (Earth, «Eingebucht»): each row's «Ausbuchen» dialog read its material's name and form alone, two statements a
// row. Three more booked rows of three more materials may not cost two statements more each for that.
$zaehlen = static function (int $order): int {
    global $wpdb;
    // A write that changes nothing: the request's door forgets what it read, as a fresh request would.
    $wpdb->query('UPDATE ' . \Taxmod\WordPress\Persistence\Schema::table('node_records') . ' SET id = id WHERE 1 = 0');
    $_GET = ['page' => InboundPage::PAGE, 'tab' => 'booked', 'order' => $order];
    $vor  = (int) $wpdb->num_queries;
    (new InboundPage())->render();

    return (int) $wpdb->num_queries - $vor;
};
// The second render of each counts: the first one fills what every request finds filled (snapshots, primed options).
$zaehlen($order);
$einer = $zaehlen($order);

// One order of four items of four materials, against the order of one.
$aenderungen = [];
$teile       = [];
foreach (['2', '3', '4', '5'] as $n) {
    $aenderungen[] = ['op' => 'create_record', 'ref' => 'teil' . $n, 'node' => (string) $r['teile']];
    $aenderungen[] = ['op' => 'set_values', 'record' => '@teil' . $n, 'values' => [(string) $r['label'] => '__Widerstand ' . $n . 'k S13']];
    $aenderungen[] = ['op' => 'create_record', 'ref' => 'lager' . $n, 'node' => (string) $r['mat']];
    $aenderungen[] = ['op' => 'set_values', 'record' => '@lager' . $n, 'values' => [(string) $r['m_ding'] => '@teil' . $n, (string) $r['m_einz'] => '0']];
    $teile['k' . $n] = [(string) $r['label'] => '__Widerstand ' . $n . 'k', (string) $r['k_offen'] => '0', (string) $r['k_mod'] => '@teil' . $n, (string) $r['k_anz'] => $anzahlWert('10')];
}
$aenderungen[] = ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['ord']];
$aenderungen[] = ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $r['label'] => '__Bestellung S13 vier', (string) $r['o_pos'] => $teile]];
$mehr = (array) wp_get_ability('taxmod/apply')->execute(['changes' => $aenderungen]);
$b    = (int) ($mehr['refs']['b'] ?? 0);
(new StockService())->bookReceipt($b, array_fill_keys(array_map('intval', (new StockService())->table('order')->all($b, $r['o_pos'])), ReceiptChoice::keep()->at($place)), current_time('Y-m-d'), '__Wareneingang S13 vier');

$zaehlen($b);
$vier = $zaehlen($b);
$_GET = ['page' => InboundPage::PAGE, 'tab' => 'booked', 'order' => $b];
$pruefe(substr_count((new InboundPage())->render(), 'taxmod-stock-bookout-') >= 4, 'setup: four booked rows with «Ausbuchen»');
$pruefe(($vier - $einer) / 3 < 2, sprintf('Grundlast: a further booked row costs fewer than 2 statements (1 row %d, 4 rows %d, %.1f a row)', $einer, $vier, ($vier - $einer) / 3));

// Earth r83 (#903 only in part): with kinds below «Verbrauch» (as live), «Art» is asked — the bar's novalidate form keeps its
// confirm off until it is chosen; a refusal on the page «Verbrauch buchen» opens it again with lot, material and place.
$art = (array) wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_node', 'ref' => 'vb_projekt', 'name' => '__Projekt S13', 'parent' => (string) $r['k_vb'], 'class' => 'Constant']]]);
$s83  = new StockService();
$name = $s83->consumptionKindName();
$pruefe($name !== '' && str_starts_with($name, 'vorgang['), 'Earth r83: «Art» has a posted name once «Verbrauch» has kinds (' . $name . ', ' . json_encode($art['refs'] ?? $art) . ')');
$sammel = (string) json_encode((new ReflectionMethod(StockPage::class, 'lotsBookOutAsk'))->invoke(new StockPage()));
$pruefe($name !== '' && str_contains($sammel, 'disabled data-taxmod-needs=\\"' . $name . '\\"'),
    'Earth r83: «Ausbuchen …» of ticked lots keeps its confirm off until «Art» is chosen');
$abfangen = static function (array $post): array {
    delete_transient(StockPage::NOTICE . get_current_user_id());
    $_POST = $_REQUEST = ['action' => StockPage::ACTION, '_wpnonce' => wp_create_nonce(StockPage::ACTION), 'booking' => 'verbrauch'] + $post;
    $wohin = '';
    $weg   = static function (string $to): never {
        throw new RuntimeException('r83 redirect ' . $to);
    };
    add_filter('wp_redirect', $weg, 1);
    try {
        (new StockPage())->handle();
    } catch (RuntimeException $redirect) {
        if (! str_starts_with($redirect->getMessage(), 'r83 redirect ')) {
            throw $redirect;
        }
        $wohin = substr($redirect->getMessage(), strlen('r83 redirect '));
    }
    remove_filter('wp_redirect', $weg, 1);
    $_POST = $_REQUEST = [];

    return [$wohin, get_transient(StockPage::NOTICE . get_current_user_id())];
};
$woher = admin_url('admin.php?page=' . StockPage::PAGE . '&tab=material&thing=' . (int) $refs['teil'] . '&view=bestand');
[$wohin, $gesagt] = $abfangen(['lot' => (string) $lot, 'place' => (string) $place, 'quantity' => '1', 'return' => rawurlencode($woher)]);
parse_str((string) parse_url($wohin, PHP_URL_QUERY), $zurueckIn);
$pruefe(is_array($gesagt) && ($gesagt['type'] ?? '') === 'error' && count((new InboundService(new StockService()))->lotsOf($purchase)) === 1
    && ($zurueckIn['tab'] ?? '') === 'verbrauch' && (int) ($zurueckIn['thing'] ?? 0) === (int) $refs['teil'] && (int) ($zurueckIn['lot'] ?? 0) === $lot && (int) ($zurueckIn['place'] ?? 0) === $place
    && StockPage::returnUrl((string) ($zurueckIn['return'] ?? '')) === $woher,
    'Earth r83: «Verbrauch buchen» without «Art» is refused and opens again with lot, material, place and its way back (' . $wohin . ')');
$_GET  = $zurueckIn;
$seite = (new StockPage())->render();
$_GET  = [];
$pruefe(str_contains($seite, 'notice notice-error inline') && str_contains($seite, esc_html((string) ($gesagt['text'] ?? '-'))) && str_contains($seite, 'name="lot" value="' . $lot . '"'),
    'Earth r83: there the error stands on the page and the lot is chosen again');
[$wohin] = $abfangen(['thing' => (string) (int) $refs['teil'], 'lot' => (string) $lot, 'place' => (string) $place, 'quantity' => '1', 'return' => rawurlencode($zurueck), 'in_dialog' => '1']);
$pruefe(str_starts_with($wohin, $zurueck), 'Earth r83: the row\'s dialog without «Art» goes back to its own page (' . $wohin . ')');

// Earth r85 (also live): 999 booked out where 10 lay left −989. Every way in is refused at the service, the stock unchanged;
// the page names the rest. «Umbuchen» of 999 asks no «empty afterwards?» but is refused with its words.
$vorher = (new StockService())->ledger()->restAt($lot, $place);
$grund  = '';
try {
    (new StockService())->bookConsumption((int) $refs['teil'], $lot, '999', \TaxmodStock\Core\Purpose::none(), current_time('Y-m-d'), '__r85', $place, '', (int) ($art['refs']['vb_projekt'] ?? 0));
} catch (\TaxmodStock\Core\StockError $e) {
    $grund = $e->reason;
}
$pruefe($grund === 'consumption_too_large' && abs((new StockService())->ledger()->restAt($lot, $place) - $vorher) < 1e-9 && $vorher > 0.0,
    'Earth r85: 999 booked out where ' . $vorher . ' lie is refused, the stock unchanged (' . $grund . ')');
[$wohin, $gesagt] = $abfangen([StockService::CONSUMPTION_KIND => [(string) $s83->structure()->field('transaction_kind') => (string) (int) ($art['refs']['vb_projekt'] ?? 0)],
    'lot' => (string) $lot, 'place' => (string) $place, 'quantity' => '999']);
$pruefe(is_array($gesagt) && ($gesagt['type'] ?? '') === 'error' && str_contains((string) $gesagt['text'], '#' . $lot) && str_contains((string) $gesagt['text'], \Taxmod\WordPress\Admin\ListPage::number($vorher))
    && abs((new StockService())->ledger()->restAt($lot, $place) - $vorher) < 1e-9, 'Earth r85: the page «Verbrauch buchen» says the rest at the place (' . json_encode($gesagt) . ')');
$ziel = (array) wp_get_ability('taxmod/apply')->execute(['changes' => [['op' => 'create_record', 'ref' => 'p2', 'node' => (string) $r['lo']], ['op' => 'set_values', 'record' => '@p2', 'values' => [(string) $r['label'] => '__Ziel r85']]]]);
delete_transient(StockPage::NOTICE . get_current_user_id());
delete_transient('taxmod_stock_empty_question_' . get_current_user_id());
$_POST = $_REQUEST = ['action' => StockPage::ACTION, '_wpnonce' => wp_create_nonce(StockPage::ACTION), 'booking' => 'umbuchen', 'thing' => (string) (int) $refs['teil'],
    'lot' => (string) $lot, 'from' => (string) $place, 'location' => (string) (int) ($ziel['refs']['p2'] ?? 0), 'quantity' => '999'];
$weg = static function (string $to): never {
    throw new RuntimeException('r85 redirect ' . $to);
};
add_filter('wp_redirect', $weg, 1);
try {
    (new StockPage())->handle();
} catch (RuntimeException $redirect) {
    if (! str_starts_with($redirect->getMessage(), 'r85 redirect ')) {
        throw $redirect;
    }
}
remove_filter('wp_redirect', $weg, 1);
$_POST  = $_REQUEST = [];
$gesagt = get_transient(StockPage::NOTICE . get_current_user_id());
$pruefe(get_transient('taxmod_stock_empty_question_' . get_current_user_id()) === false && is_array($gesagt) && ($gesagt['type'] ?? '') === 'error'
    && abs((new StockService())->ledger()->restAt($lot, $place) - $vorher) < 1e-9, 'Earth r85: «Umbuchen» of 999 is refused with an error, not asked, nothing moved (' . json_encode($gesagt) . ')');

echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
