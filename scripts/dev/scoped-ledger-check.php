<?php declare(strict_types=1);

/**
 * Profiled 26.12. live: reserve, release and the order page built the whole book (≈ 100 000 rows) for a handful of lots. They
 * now read the lots they touch and those lots' reservations along the references. This check guards that the narrow read
 * answers as the whole book does — free stock per place, what is bound, what a subject holds, what is refused — over two lots
 * at two places, two subjects, a released and a cancelled reservation; and that the narrow paths stream no book node whole.
 * Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/scoped-ledger-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use Taxmod\WordPress\Persistence\Query;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

/** Statements one narrow reserve may send: measured 26.12. at 87 on the seed; the whole book sent rows, not statements. */
const STATEMENT_LIMIT = 150;

$stock  = new StockService();
$s      = $stock->structure();
$door   = new \Taxmod\WordPress\ModelDoor();
$create = static fn (int $node, string $label): int => (int) ($door->write([['op' => 'create_record', 'node' => $node, 'values' => [(string) $s->field('label') => $label]]])['applied'][0]['id'] ?? 0);
$atA    = $create($s->node('location'), '__sl Fach A');
$atB    = $create($s->node('location'), '__sl Fach B');
$stock  = new StockService();
$things = $door->targetOf($s->field('lot_thing'));
$thing  = $create($things, '__sl Widerstand');
$first  = $create($things, '__sl Auftrag 1');
$second = $create($things, '__sl Auftrag 2');
$stock->bookCorrection([['thing' => $thing, 'place' => $atA, 'quantity' => '10']], '__sl in A', '2026-12-26');
$stock = new StockService();
$stock->bookCorrection([['thing' => $thing, 'place' => $atB, 'quantity' => '5']], '__sl in B', '2026-12-26');

$whole  = static function (): StockService {
    $service = new StockService();
    $service->ledger();

    return $service;
};
$book   = static fn (): array => [$s->node('lot'), $s->node('line'), $s->node('transaction')];
$readsOfBook = static function () use ($book): int {
    $reads = 0;

    foreach (Query::streamed() as $key => $read) {
        foreach ($book() as $node) {
            $reads += preg_match('/#' . $node . '\b/', $key) === 1 ? $read['reads'] : 0;
        }
    }

    return $reads;
};
$same = static function (string $when) use ($check, $whole, $thing, $first, $second): void {
    $narrow = new StockService();
    $full   = $whole();
    $check($narrow->freeStockByPlace([$thing]) == $full->freeStockByPlace([$thing]), $when . ': free per place as over the whole book', wp_json_encode([(new StockService())->freeStockByPlace([$thing]), $whole()->freeStockByPlace([$thing])]));
    $check($narrow->freeStockByPlace([$thing], 0, 0, $first) == $full->freeStockByPlace([$thing], 0, 0, $first), $when . ': free for order 1 (its own reservation free to it) as over the whole book');
    $check((new StockService())->reservationsOf([$first, $second]) == $whole()->reservationsOf([$first, $second]), $when . ': what each order holds as over the whole book');
};

// The door reads each node once a request and again after a write: each narrow path is measured right after a write, before
// anything reads the whole book, so a whole read would show.
$asked = Query::asked();
$reads = $readsOfBook();
$out   = apply_filters('taxmod_stock_reserve', null, ['subject' => $first, 'rows' => [['thing' => $thing, 'quantity' => '4', 'place' => $atA]], 'deadline' => '', 'date' => '2026-12-26', 'title' => '__sl Res 1']);
$check(! is_wp_error($out), 'order 1 reserves 4 at A', is_wp_error($out) ? $out->get_error_message() : '');
$check($readsOfBook() === $reads, 'the reserve streams no node of the book whole');
$check(Query::asked() - $asked < STATEMENT_LIMIT, 'the reserve stays under ' . STATEMENT_LIMIT . ' statements', (string) (Query::asked() - $asked));

$reads = $readsOfBook();
$where = apply_filters('taxmod_stock_places_of', null, ['things' => [$thing]]);
$check(is_array($where) && $readsOfBook() === $reads, 'the order page asks where the material lies without streaming the book');

$check($atA > 0 && $atB > 0 && $thing > 0 && $first > 0 && $second > 0, 'two places, a material and two orders');
$same('after reserving 4 for order 1');

// A lot a reservation names gives nothing more at a place (lotsAtPlaces, as before): order 2 finds A taken.
$out = apply_filters('taxmod_stock_reserve', null, ['subject' => $second, 'rows' => [['thing' => $thing, 'quantity' => '1', 'place' => $atA]], 'deadline' => '', 'date' => '2026-12-26', 'title' => '__sl Res 2']);
$check(is_wp_error($out), 'order 2 cannot take from the lot at A that order 1 holds');
$out = apply_filters('taxmod_stock_reserve', null, ['subject' => $second, 'rows' => [['thing' => $thing, 'quantity' => '6', 'place' => $atB]], 'deadline' => '', 'date' => '2026-12-26', 'title' => '__sl Res 2']);
$check(is_wp_error($out), 'order 2 cannot take 6 at B where 5 lie');
$out = apply_filters('taxmod_stock_reserve', null, ['subject' => $second, 'rows' => [['thing' => $thing, 'quantity' => '2', 'place' => $atB]], 'deadline' => '', 'date' => '2026-12-26', 'title' => '__sl Res 2']);
$check(! is_wp_error($out), 'order 2 takes 2 at B', is_wp_error($out) ? $out->get_error_message() : '');
$same('after reserving for order 2');

$out = apply_filters('taxmod_stock_reserve', null, ['subject' => $first, 'rows' => [['thing' => $thing, 'quantity' => '1', 'lot' => (int) ((new StockService())->reservationsOf([$first])[$first][0]['lot'] ?? 0)]], 'deadline' => '', 'date' => '2026-12-26', 'title' => '__sl Res 1']);
$check(! is_wp_error($out) && count((new StockService())->reservationsOf([$first])[$first] ?? []) === 2, 'a second reservation of order 1, naming its lot, joins its open one', is_wp_error($out) ? $out->get_error_message() : '');

$reads = $readsOfBook();
$out   = apply_filters('taxmod_stock_release', null, ['subject' => $second, 'lines' => null]);
$check(! is_wp_error($out), 'order 2 releases all', is_wp_error($out) ? $out->get_error_message() : '');
$check($readsOfBook() === $reads, 'the release streams no node of the book whole');
$same('after order 2 released');

$held = (new StockService())->reservationsOf([$first])[$first] ?? [];
(new StockService())->cancelReservation((int) ($held[0]['deal'] ?? 0), (int) ($held[0]['line'] ?? 0), '2026-12-26 12:00:00', 'check');
$check(count((new StockService())->reservationsOf([$first])[$first] ?? []) === 1, 'cancelling one position of order 1 leaves the other');
$same('after one position was cancelled');

// R8 load time (G7, 26.12.): the Storno of a consumption — «Zurück in Bau» cancels each consumption Vorgang of the build — reads
// the Vorgang, its lines and their Storno lines, and the book of its lots only where the Storno takes goods out again.
$leaves = (new StockService())->consumptionLeaves();
$used   = (new StockService())->bookConsumption($thing, null, '3', \TaxmodStock\Core\Purpose::none(), '2026-12-26', '__sl Verbrauch', $atB, '', (int) ($leaves[0] ?? 0));
$deal   = 0;

foreach ((array) ($used['refs'] ?? []) as $ref => $id) {
    $deal = preg_match('/^v\d+$/', (string) $ref) === 1 ? (int) $id : $deal;
}

$check($deal > 0, 'a consumption of 3 at B is booked');
$asked = Query::asked();
$reads = $readsOfBook();
(new StockService())->cancelConsumption($deal, '2026-12-26 13:00:00', 'check');
$check($readsOfBook() === $reads, 'the Storno of the consumption streams no node of the book whole');
$check(Query::asked() - $asked < STATEMENT_LIMIT, 'the Storno stays under ' . STATEMENT_LIMIT . ' statements', (string) (Query::asked() - $asked));
$same('after the Storno of the consumption');

try {
    (new StockService())->cancelConsumption($deal, '2026-12-26 13:05:00', 'check');
    $check(false, 'a second Storno of the same consumption is refused');
} catch (\TaxmodStock\Core\StockError $refused) {
    $check(true, 'a second Storno of the same consumption is refused');
}

try {
    (new StockService())->cancelConsumption($thing, '2026-12-26 13:05:00', 'check');
    $check(false, 'a record that is no Vorgang is refused');
} catch (\TaxmodStock\Core\StockError $refused) {
    $check(true, 'a record that is no Vorgang is refused');
}

// «Eingebucht»: where the lots of a purchase lie, read for that purchase only — order 1's lot lies at A.
$bought = $create($door->targetOf($s->field('lot_purchase')), '__sl Kauf');
$lot    = (int) ((new StockService())->reservationsOf([$first])[$first][0]['lot'] ?? 0);
$door->write([['op' => 'set_values', 'record' => $lot, 'values' => [(string) $s->field('lot_purchase') => (string) $bought]]]);
$reads  = $readsOfBook();
$lying  = (new StockService())->placesOfPurchases([$bought, 999999999]);
$check($readsOfBook() === $reads, '«Eingebucht» asks where a purchase lies without streaming the book');
$paths  = (new StockService())->places();
$check($lying === [$bought => [(string) ($paths[$atA] ?? '#' . $atA)]], 'the purchase lies at A, as the whole book says', wp_json_encode($lying));
$check((new StockService())->placesOfPurchases([]) === [], 'no purchase lies nowhere');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";

exit($bad === 0 ? 0 : 1);
