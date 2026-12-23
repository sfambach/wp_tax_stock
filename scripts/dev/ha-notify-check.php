<?php declare(strict_types=1);

/**
 * Stage 1.7 «Home-Assistant-Meldungen» (provisional): the webhook is stored sealed, nothing is sent without it or for an event
 * not ticked, a ticked event goes out as one JSON POST, and the stock check's findings report themselves. No network: the
 * HTTP call is caught (pre_http_request). Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/ha-notify-check.php [path/to/wordpress]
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

use TaxmodStock\WordPress\Notify\HomeAssistant;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$sent = [];
add_filter('pre_http_request', static function ($pre, array $args, string $url) use (&$sent) {
    if (! str_contains($url, '/api/webhook/')) {
        return $pre;
    }
    $sent[] = ['url' => $url, 'blocking' => $args['blocking'] ?? true, 'body' => json_decode((string) $args['body'], true)];

    return ['headers' => [], 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null, 'body' => ''];
}, 10, 3);

HomeAssistant::forget();
HomeAssistant::save(['wanted_arrived'], null);
do_action(HomeAssistant::ACTION, 'wanted_arrived', 't', 'm', '');
$check($sent === [] && ! HomeAssistant::hasUrl(), 'without a webhook nothing is sent');

$hook = 'https://example.ui.nabu.casa/api/webhook/taxmod-secret-123';
HomeAssistant::save(['wanted_arrived', 'consistency_findings', 'nonsense'], $hook);
$stored = (string) get_option(HomeAssistant::URL_OPTION, '');
$check($stored !== '' && ! str_contains($stored, 'taxmod-secret-123'), 'the webhook is stored sealed');
$check(HomeAssistant::events() === ['consistency_findings', 'wanted_arrived'], 'only known events are kept', implode(',', HomeAssistant::events()));

do_action(HomeAssistant::ACTION, 'parcel_delivered', 't', 'm', '');
$check($sent === [], 'an event not ticked is not sent');

do_action(HomeAssistant::ACTION, 'wanted_arrived', 'Fehlteile', '2 Positionen', 'https://example.org/x');
$last = $sent[0] ?? [];
$check(count($sent) === 1 && ($last['url'] ?? '') === $hook && ($last['blocking'] ?? true) === false
    && ($last['body']['event'] ?? '') === 'wanted_arrived' && ($last['body']['title'] ?? '') === 'Fehlteile' && isset($last['body']['site']),
    'a ticked event goes out as one non-blocking JSON POST', wp_json_encode($last));

$sent = [];
$kept = \TaxmodStock\WordPress\ConsistencyWatch::run();
$total = isset($kept['counts']) ? (int) array_sum($kept['counts']) : 0;
$check($total === 0 ? $sent === [] : (count($sent) === 1 && ($sent[0]['body']['event'] ?? '') === 'consistency_findings'),
    'the stock check reports its findings (' . $total . ') and stays quiet without', wp_json_encode($sent));

HomeAssistant::forget();
$check(! HomeAssistant::hasUrl(), 'forgetting removes the webhook');

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
