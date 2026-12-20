<?php declare(strict_types=1);

/**
 * Umbuchung #140497 (Stefan 2026-12-19 «ich habe 140497 umgebucht und habe gesagt das der bestand dann leer ist er hat wohl die
 * anderen beiden postionen storniert»): «Umbuchen» with «Quelle danach leer» while other lots of the material lie at the place
 * books nothing and asks first — «Alle mitnehmen», «Trotzdem ausbuchen», «Abbrechen». With one lot there, no question.
 *
 *     php scripts/dev/other-lots-question-check.php [path/to/wordpress]
 *
 * Drives the real handler (its redirect caught) and the real service. Runs inside the modeller's no-write clamp: nothing
 * survives the run (WP_ROOT, TAXMOD_ROOT).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\Core\InventoryRow;
use TaxmodStock\Core\NewThing;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

final class OtherLotsRedirect extends RuntimeException
{
}

add_filter('wp_redirect', static function (string $to): never {
    throw new OtherLotsRedirect($to);
}, 1);

$question = 'taxmod_stock_others_question_' . get_current_user_id();
$zeilen   = static fn (): int => count((new StockService())->table('line')->ids());
$amPlatz  = static fn (int $lot, int $place): float => (new StockService())->ledger()->restAt($lot, $place);

// Two lots of one material at the same place: counted twice.
(new StockService())->bookInventory([new InventoryRow(null, new NewThing($r['teile'], '__W140497'), '__W140497', '120', '0,05', 'Fach 1')], '2026-12-19', 'Inventur');
$thing = max((new StockService())->tableOf($r['teile'])->ids());
(new StockService())->bookInventory([new InventoryRow($thing, null, '__W140497', '120', '0,05', 'Fach 1')], '2026-12-19', 'Inventur');
$lots  = (new StockService())->ledger()->lotsOf($thing);
$von   = (new StockService())->ledger()->homeOf($lots[0] ?? 0);
$pruefe(count($lots) === 2 && $von > 0 && $amPlatz($lots[0], $von) === 120.0 && $amPlatz($lots[1], $von) === 120.0, 'two lots of 120 of one material at one place');
[$erster, $zweiter] = $lots + [0, 0];
$ziel = $von === $r['platz'] ? $r['lager'] : $r['platz'];

/** One submit of «Umbuchen» through the real handler; the redirect it ends with is caught. */
$umbuchen = static function (array $felder) use ($thing, $von, $ziel): string {
    $_POST = $_REQUEST = ['action' => StockPage::ACTION, '_wpnonce' => wp_create_nonce(StockPage::ACTION), 'booking' => 'umbuchen',
        'thing' => (string) $thing, 'from' => (string) $von, 'location' => (string) $ziel, 'quantity' => '120', ...$felder];

    try {
        (new StockPage())->handle();
    } catch (OtherLotsRedirect $weg) {
        return $weg->getMessage();
    } finally {
        $_POST = $_REQUEST = [];
    }

    return '';
};

// 1. «Quelle danach leer» with the other lot there: held back, nothing booked; the page asks with all three ways.
delete_transient($question);
$vorher = $zeilen();
$umbuchen(['lot' => (string) $erster, 'source_empty' => '1']);
$held = get_transient($question);
$pruefe(is_array($held) && array_keys((array) ($held['others'] ?? [])) === [$zweiter] && $zeilen() === $vorher,
    '«Quelle danach leer» with another lot of the material at the place books nothing and holds the Umbuchung back, naming that lot');
$_GET  = ['page' => StockPage::PAGE, 'tab' => 'material', 'thing' => $thing, 'view' => 'bestand'];
$frage = (new StockPage())->render();
$pruefe(str_contains($frage, 'Weitere Posten am Platz? ') && str_contains($frage, 'name="others_answer" value="mit"') && str_contains($frage, 'name="others_answer" value="aus"')
    && str_contains($frage, 'Abbrechen') && str_contains($frage, 'name="others_checked" value="1"') && str_contains($frage, 'taxmod-stock-other-lots-' . $erster . '-' . $von . '" checked'),
    'the page comes back with the question open: «Alle mitnehmen», «Trotzdem ausbuchen», «Abbrechen»');
$pruefe(! str_contains((new StockPage())->render(), 'Weitere Posten am Platz? '), 'the question is asked once');

// 2. «Abbrechen» posts nothing: the stock is as before.
$pruefe($zeilen() === $vorher && $amPlatz($erster, $von) === 120.0 && $amPlatz($zweiter, $von) === 120.0, '«Abbrechen» changes nothing');

// 3. «Alle mitnehmen»: both lots move, the place is empty, nothing is booked out; one act.
$seit = max([0, ...(new StockService())->table('transaction')->ids()]);
$umbuchen(['lot' => (string) $erster, 'source_empty' => '1', 'others_checked' => '1', 'others_answer' => 'mit']);
$neu  = array_values(array_filter((new StockService())->table('transaction')->ids(), static fn (int $v): bool => $v > $seit));
$pruefe($amPlatz($erster, $ziel) === 120.0 && $amPlatz($zweiter, $ziel) === 120.0 && (new StockService())->restOfThingAt($erster, $von) === 0.0
    && count($neu) === 1 && (int) (new StockService())->table('transaction')->first($neu[0], (new StockService())->structure()->field('transaction_kind')) === (int) $r['k_um'],
    '«Alle mitnehmen» moves both lots in one Umbuchung; the source is empty, nothing booked out');
foreach (array_reverse($neu) as $vorgang) {
    (new StockService())->cancelTransferDeal($vorgang, '2026-12-19 10:00:00', 'check');
}
$pruefe($amPlatz($erster, $von) === 120.0 && $amPlatz($zweiter, $von) === 120.0, 'its Storno puts both back');

// 4. «Trotzdem ausbuchen»: the one lot moves, the other is booked out by stocktaking — as D-1438, one act, taken back by Storno.
$seit = max([0, ...(new StockService())->table('transaction')->ids()]);
$umbuchen(['lot' => (string) $erster, 'source_empty' => '1', 'others_checked' => '1', 'others_answer' => 'aus']);
$neu  = array_values(array_filter((new StockService())->table('transaction')->ids(), static fn (int $v): bool => $v > $seit));
$pruefe($amPlatz($erster, $ziel) === 120.0 && $amPlatz($zweiter, $ziel) === 0.0 && $amPlatz($zweiter, $von) === 0.0 && count($neu) === 2,
    '«Trotzdem ausbuchen» moves the one lot and books the other out by stocktaking');
foreach (array_reverse($neu) as $vorgang) {
    $art = (int) (new StockService())->table('transaction')->first($vorgang, (new StockService())->structure()->field('transaction_kind'));
    $art === (int) $r['k_in'] ? (new StockService())->cancelCount($vorgang, null, '2026-12-19 10:00:00', 'check') : (new StockService())->cancelTransferDeal($vorgang, '2026-12-19 10:00:00', 'check');
}
$pruefe($amPlatz($erster, $von) === 120.0 && $amPlatz($zweiter, $von) === 120.0, 'and Storno takes both back');

// 5. One lot alone at the place: no question, «Quelle danach leer» books as before.
try {
    (new StockService())->moveLot($zweiter, $von, $ziel, '120', '2026-12-19', 'weg');
} catch (\Throwable) {
    // Without the question (before the fix) the other lot is already booked out; the checks above are red then.
}
delete_transient($question);
$seit = max([0, ...(new StockService())->table('transaction')->ids()]);
$umbuchen(['lot' => (string) $erster, 'source_empty' => '1']);
$pruefe(get_transient($question) === false && $amPlatz($erster, $ziel) === 120.0 && $amPlatz($erster, $von) === 0.0
    && max([0, ...(new StockService())->table('transaction')->ids()]) > $seit, 'with one lot at the place there is no question; it moves at once');

wp_set_current_user(0);
echo $fehler === 0 ? "other-lots-question-check: green\n" : "other-lots-question-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
