<?php declare(strict_types=1);

/**
 * Flow test 23.12., two texts of the goods receipt: «Nicht einlagern …» says it is also the way for a wrong or doubled order
 * item (S06, the receipt deletes nothing), and the price-check refusal names the rows as «#id name», not bare ids (S09).
 *
 *     php scripts/dev/flow-texts-check.php [path/to/wordpress]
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

use TaxmodStock\WordPress\Admin\StockPage;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$privat = static function (object $on, string $method, mixed ...$args): mixed {
    $m = new ReflectionMethod($on, $method);

    return $m->invoke($on, ...$args);
};

$result = wp_get_ability('taxmod/apply')->execute(['changes' => [
    ['op' => 'create_record', 'ref' => 'b', 'node' => (string) $r['ord']],
    ['op' => 'set_values', 'record' => '@b', 'values' => [(string) $r['label'] => '__Bestellung S09', (string) $r['o_pos'] => ['k' => [
        (string) $r['label'] => '__Widerstand 10k', (string) $r['k_offen'] => '0', (string) $r['k_anz'] => $anzahlWert('10'),
    ]]]],
]]);
if (is_wp_error($result) || ! isset($result['refs']['b'])) {
    echo 'setup: ', is_wp_error($result) ? $result->get_error_message() : json_encode($result), "\n";
    exit(1);
}
$purchase = (int) ((new \TaxmodStock\WordPress\StockService())->table('order')->all((int) $result['refs']['b'], $r['o_pos'])[0] ?? 0);
$page     = new StockPage();

$named = (string) $privat($page, 'namedPurchases', [$purchase]);
$pruefe($named === '#' . $purchase . ' __Widerstand 10k', 'S09: the price-check refusal names the row as «#id name» (' . $named . ')');

$source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php');
$pruefe(str_contains($source, '$this->namedPurchases($this->priceLeftOut)') && ! str_contains($source, "'#' . implode(', #', \$this->priceLeftOut)"),
    'S09: the notice «Left out for the price check» uses the named rows');

switch_to_locale('de_DE');
$html = (string) $privat($page, 'closeControls', $purchase);
restore_previous_locale();
$pruefe(str_contains($html, 'Auch für falsche oder doppelte Bestellpositionen'), 'S06: «Nicht einlagern …» says it is also for a wrong or doubled order item');

echo $fehler === 0 ? "all ok\n" : "{$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
