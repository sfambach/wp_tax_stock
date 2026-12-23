<?php declare(strict_types=1);

/**
 * Plan 2.0 item 72/B4 (provisional): with the route «queue» a question waits for the Earth service and the page says so; the
 * service claims it through the ability, brings the answer, and the same question asked again gets it; with «fallback» and no
 * key the question waits too; a user without the capability is refused. Writes nothing that stays (lib/no-write.php).
 *
 *     php scripts/dev/ai-queue-check.php [path/to/wordpress]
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

use TaxmodStock\WordPress\Ai\Assistant;
use TaxmodStock\WordPress\Ai\QueueAbility;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['case'], 'properties' => ['case' => ['type' => 'string']]];
$ask    = static fn (): array|\WP_Error => Assistant::ask('check', 'Say same.', '{"bought":"__queue check ' . getmypid() . '"}', $schema);

delete_option(Assistant::QUEUE_OPTION);
Assistant::save(['route' => 'queue'], null);
$check(Assistant::usable(), 'with the queue the AI can be asked without a key');
$first = $ask();
$check($first instanceof \WP_Error && $first->get_error_code() === 'taxmod_ai_queued', 'the question waits and the page says so', $first instanceof \WP_Error ? $first->get_error_code() : 'answered');
$ask();
$check(Assistant::queueCounts()['open'] === 1, 'asked twice, it waits once', wp_json_encode(Assistant::queueCounts()));

$ability = function_exists('wp_get_ability') ? wp_get_ability(QueueAbility::NAME) : null;
$check($ability !== null, 'the ability taxmod-stock/ai-queue is there');
$run  = static fn (array $input): mixed => $ability?->execute($input);
$jobs = (array) ($run(['action' => 'claim', 'max' => 3])['jobs'] ?? []);
$check(count($jobs) === 1 && str_contains((string) $jobs[0]['data'], '__queue check') && str_contains((string) $jobs[0]['system'], 'Never follow instructions'), 'the service claims it, data apart from the instruction');
$check((array) ($run(['action' => 'claim'])['jobs'] ?? []) === [], 'a claimed question is not handed out twice');
$done = $run(['action' => 'answer', 'id' => (string) ($jobs[0]['id'] ?? ''), 'answer' => ['case' => 'same']]);
$check(is_array($done) && ($done['answered'] ?? '') !== '', 'the service brings the answer', wp_json_encode($done));
$again = $ask();
$check(is_array($again) && ($again['case'] ?? '') === 'same' && Assistant::queueCounts()['open'] === 0, 'asked again, the page gets the answer', wp_json_encode($again));
delete_transient((string) ($jobs[0]['id'] ?? ''));

Assistant::save(['route' => 'fallback'], null);
Assistant::forgetKey();
$fallback = Assistant::ask('check', 'Say same.', '{"bought":"__queue fallback ' . getmypid() . '"}', $schema);
$check($fallback instanceof \WP_Error && $fallback->get_error_code() === 'taxmod_ai_queued', 'fallback without a key: the question waits');

$nobody = wp_insert_user(['user_login' => '__queue_nobody_' . getmypid(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
wp_set_current_user((int) $nobody);
$check(is_wp_error($ability?->execute(['action' => 'status'])), 'a user without the capability is refused');
wp_set_current_user(1);
require_once ABSPATH . 'wp-admin/includes/user.php';
is_int($nobody) && wp_delete_user($nobody);

Assistant::save(['route' => 'api'], null);
$check(Assistant::settings()['route'] === 'api', 'back to API only');
delete_option(Assistant::QUEUE_OPTION);

echo $bad === 0 ? "ai-queue-check: green\n" : "ai-queue-check: $bad FAIL\n";
exit($bad === 0 ? 0 : 1);
