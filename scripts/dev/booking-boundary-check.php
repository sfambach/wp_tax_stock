<?php declare(strict_types=1);

/**
 * The Verbucher against a real database (his word 2026-11-30 19:18 «wenn eins davon schief geht, muss es zurückgerollt werden»):
 * a booking that fails after a first write leaves nothing behind, a booking inside a booking does not wait for itself, and two
 * identical POSTs book once (Prüftor, Live-Check 69).
 *
 *     php scripts/dev/booking-boundary-check.php [path/to/wordpress]
 *
 * Runs inside the modeller's no-write clamp: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Admin\OnceMark;
use Taxmod\WordPress\ModelDoor;
use TaxmodStock\WordPress\Plugin;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$vorgaenge = static fn (): int => count((new StockService())->table('transaction')->ids());
$schreibe  = static fn (string $ref): array => ModelDoor::shared()->write([['op' => 'create_record', 'ref' => $ref, 'node' => $r['vg']]]);

// 1. A booking that writes and then refuses: the refusal comes back, the write is gone.
$vorher  = $vorgaenge();
$antwort = Plugin::booking(static function () use ($schreibe): \WP_Error {
    $schreibe('halb');

    return new \WP_Error('taxmod_stock_probe', 'refused after a write');
});
$pruefe($antwort instanceof \WP_Error && $antwort->get_error_code() === 'taxmod_stock_probe', 'Verbucher: a refusal after a write comes back as the WP_Error');
$pruefe($vorgaenge() === $vorher, 'Verbucher: the write before the refusal is rolled back — nothing half booked');

// 2. Several writes of one booking in one act (ModelDoor::inAct, what the module's whole() was until D-1644): the second fails, the first is gone too.
$vorher = $vorgaenge();
try {
    ModelDoor::inAct(static function () use ($schreibe): void {
        $schreibe('erst');
        throw new \RuntimeException('second write fails');
    });
    $geworfen = false;
} catch (\RuntimeException) {
    $geworfen = true;
}
$pruefe($geworfen && $vorgaenge() === $vorher, 'ModelDoor::inAct: a failure after the first write rolls back every write of the booking');

// 3. A booking that succeeds stands, and one change number covers it.
$vorher  = $vorgaenge();
$antwort = Plugin::booking(static function () use ($schreibe): int {
    $schreibe('a');
    $schreibe('b');

    return 1;
});
$pruefe($antwort === 1 && $vorgaenge() === $vorher + 2, 'Verbucher: a booking that succeeds stands whole');

// 4. Re-entry: a booking inside a page act that holds «stock» already (Fertigung admin-post) neither waits for itself nor fails.
$start = microtime(true);
$innen = null;
Plugin::serially(static function () use (&$innen): void {
    $innen = Plugin::booking(static fn (): int => Plugin::booking(static fn (): int => 7));
});
$pruefe($innen === 7 && microtime(true) - $start < 2.0, 'Verbucher: a booking inside the stock lock (and inside another booking) runs at once, no self-deadlock');

// 5. Two identical POSTs (Live-Check 69: «Reservieren» sent twice): the second carries the same mark and books nothing.
$vorher           = $vorgaenge();
$_POST            = [OnceMark::FIELD => 'booking-check-' . wp_generate_password(12, false)];
$erster           = OnceMark::enter();
$gebucht          = $erster === null ? Plugin::booking(static fn (): array => $schreibe('einmal')) : null;
OnceMark::leave('https://example.test/after');
$zweiter          = OnceMark::enter();
$gebuchtZweimal   = $zweiter === null ? Plugin::booking(static fn (): array => $schreibe('zweimal')) : null;
$pruefe($erster === null && is_array($gebucht), 'two POSTs: the first acts');
$pruefe($zweiter === 'https://example.test/after' && $gebuchtZweimal === null, 'two POSTs: the second is not acted on and goes where the first went');
$pruefe($vorgaenge() === $vorher + 1, 'two POSTs: one booking');
$_POST = [];


// 6. The lock is free again after a booking that threw, and after one that was refused (Prüftor 2026-11-30, 503 suspicion).
$frei = static fn (): bool => (string) $GLOBALS['wpdb']->get_var($GLOBALS['wpdb']->prepare('SELECT IS_FREE_LOCK(%s)', \Taxmod\WordPress\Persistence\WriteLock::name('stock'))) === '1';
try {
    Plugin::booking(static function (): never {
        throw new \RuntimeException('probe');
    });
} catch (\RuntimeException) {
}
$pruefe($frei(), 'lock: free again after a booking that threw');
Plugin::booking(static fn (): \WP_Error => new \WP_Error('taxmod_stock_probe', 'refused'));
$pruefe($frei(), 'lock: free again after a booking that was refused');

// 7. Drawing pages (GET) takes no lock: no GET_LOCK is asked while the stock pages render.
$sperren = 0;
$zaehler = static function (string $query) use (&$sperren): string {
    $sperren += stripos($query, 'GET_LOCK(') !== false ? 1 : 0;

    return $query;
};
add_filter('query', $zaehler);
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach (['', 'gruppenbestand', 'lagerstruktur'] as $tab) {
    $_GET = ['page' => \TaxmodStock\WordPress\Admin\StockPage::PAGE, 'tab' => $tab];
    (new \TaxmodStock\WordPress\Admin\StockPage())->render();
}
$_GET = [];
remove_filter('query', $zaehler);
$pruefe($sperren === 0, "lock: drawing the stock pages (GET) asks for no lock ({$sperren} GET_LOCK)");

echo $fehler === 0 ? "booking-boundary-check: green\n" : "booking-boundary-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
