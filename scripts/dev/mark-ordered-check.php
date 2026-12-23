<?php declare(strict_types=1);

/**
 * Plan 1.1 P2 (Aktionen-Matrix Nr. 7): «Als bestellt markieren» as a bulk action under «Bestellen» — the ticked draft goes to
 * «Bestellt» with a notice, the unticked one stays; nothing ticked is refused with a notice, never silent (Earth 23.12.).
 *
 *     php scripts/dev/mark-ordered-check.php [path/to/wordpress]
 *
 * Builds on `lib/struktur.php`; runs inside the modeller's no-write clamp: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';
$kind      = 'composition';

define('WP_USE_THEMES', false);
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\PurchasePage;
use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %s %s\n", $gut ? 'ok  ' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

require __DIR__ . '/lib/struktur.php';

$antwort = static function (mixed $result, string $step): array {
    if (is_wp_error($result) || ! is_array($result) || ! isset($result['refs'])) {
        echo $step, ': ', is_wp_error($result) ? $result->get_error_message() : json_encode($result, JSON_UNESCAPED_UNICODE), "\n";
        exit(1);
    }

    return (array) $result['refs'];
};

$entwurf = static fn (string $ref, string $name, string $haendler): array => [
    ['op' => 'create_record', 'ref' => $ref, 'node' => (string) $r['ord']],
    ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $r['label'] => $name, (string) $r['o_stat'] => (string) $r['s_entw'], (string) $r['o_hand'] => $haendler,
        (string) $r['o_pos'] => ['k' => [(string) $r['label'] => 'Teil ' . $name, (string) $r['k_offen'] => '0', (string) $r['k_mod'] => (string) $r['lm'], (string) $r['k_anz'] => $anzahlWert('2')]]]],
];
$d = $antwort(wp_get_ability('taxmod/apply')->execute(['changes' => [...$entwurf('d1', '__Entwurf A', 'retro-shop'), ...$entwurf('d2', '__Entwurf B', 'kram-shop')]]), 'drafts');

final class MarkOrderedRedirect extends RuntimeException
{
}

add_filter('wp_redirect', static function (string $to): never {
    throw new MarkOrderedRedirect($to);
}, 1);

$notice = StockPage::NOTICE . get_current_user_id();
$bulk   = static function (array $selected) use ($notice): array {
    delete_transient($notice);
    $_POST = $_REQUEST = ['action' => PurchasePage::ACTION, '_wpnonce' => wp_create_nonce(PurchasePage::ACTION), 'op' => 'orderedorders', 'tab' => 'bestellen', 'selected' => $selected];
    $went  = '';

    try {
        (new PurchasePage())->handle();
    } catch (MarkOrderedRedirect $redirect) {
        $went = $redirect->getMessage();
    }
    $_POST = $_REQUEST = [];

    return [$went, get_transient($notice)];
};
$status = static fn (int $order): string => (string) (new StockService())->table('order')->first($order, $r['o_stat']);

[$went, $said] = $bulk([(string) $d['d1']]);
$pruefe(str_contains($went, 'tab=bestellt') && is_array($said) && ($said['type'] ?? '') === 'success',
    'Earth 23.12. K04: one ticked draft, «Als bestellt markieren» goes to «Bestellt» with a notice (' . ($went === '' ? 'no redirect' : 'redirect') . ', ' . (is_array($said) ? (string) ($said['type'] ?? '?') : 'no notice') . ')');
$pruefe($status((int) $d['d1']) === (string) $r['s_best'] && $status((int) $d['d2']) === (string) $r['s_entw'],
    'the ticked draft is ordered, the other stays a draft');

[$went, $said] = $bulk([]);
$pruefe($went !== '' && is_array($said) && ($said['type'] ?? '') === 'error', 'nothing ticked is refused with a notice, never silent');

wp_set_current_user(0);
echo $fehler === 0 ? "mark-ordered-check: green\n" : "mark-ordered-check: {$fehler} red\n";
exit($fehler === 0 ? 0 : 1);
