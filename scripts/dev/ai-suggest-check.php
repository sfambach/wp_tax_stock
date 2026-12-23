<?php declare(strict_types=1);

/**
 * Stage 1.6 KI-Hilfe (provisional): the key is sealed and never shown, the AI stays off without key or limit, one call books its
 * cost into the month and is kept a week, a foreign answer shape is refused, and «Material vorschlagen» answers candidates
 * without AI and the AI's verdict with it. The API is never called: the HTTP answer is faked (pre_http_request). Writes nothing
 * that stays (lib/no-write.php).
 *
 *     php scripts/dev/ai-suggest-check.php [path/to/wordpress]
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
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

delete_option(Assistant::KEY_OPTION);
delete_option(Assistant::USAGE_OPTION);
$check(! Assistant::ready() && Assistant::ask('t', 's', 'd', ['type' => 'object']) instanceof WP_Error, 'without key the AI is off and asks nothing');
$check(Assistant::settings()['model'] === 'claude-haiku-5-5', 'the cheap model is the default', Assistant::settings()['model']);

Assistant::save(['limit' => '2,50', 'model' => 'claude-opus-5-6', 'price_in' => '4', 'price_out' => '20'], 'sk-test-123');
$sealed = (string) get_option(Assistant::KEY_OPTION, '');
$check($sealed !== '' && ! str_contains($sealed, 'sk-test-123') && Assistant::ready(), 'the key is stored sealed, with a limit the AI is on');

$calls = 0;
$sent  = [];
$reply = '{"case":"similar","candidate":0,"differences":[{"field":"Spannung","candidate_value":"5 V","bought_value":"3 V"}],"note":"Gleiche Bauform"}';
add_filter('pre_http_request', static function ($pre, array $args, string $url) use (&$calls, &$sent, &$reply) {
    if (! str_contains($url, 'api.anthropic.com')) {
        return $pre;
    }
    $calls++;
    $sent = ['headers' => $args['headers'], 'body' => json_decode((string) $args['body'], true)];

    return ['headers' => [], 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => null,
        'body' => (string) wp_json_encode(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => $reply]], 'usage' => ['input_tokens' => 1000, 'output_tokens' => 200]])];
}, 10, 3);

$schema = ['type' => 'object', 'additionalProperties' => false, 'required' => ['case'], 'properties' => ['case' => ['type' => 'string']]];
$answer = Assistant::ask('check', 'Compare.', 'Buzzer 3V', $schema);
$check(is_array($answer) && ($answer['case'] ?? '') === 'similar', 'one call answers in the asked structure');
$check(($sent['headers']['x-api-key'] ?? '') === 'sk-test-123' && ($sent['body']['output_config']['format']['type'] ?? '') === 'json_schema' && ($sent['body']['model'] ?? '') === 'claude-opus-5-6',
    'it sends the opened key, the model and the JSON structure');
$check(abs(Assistant::budget()->spent() - 0.008) < 1e-9, 'its cost is booked into the month (1000 in × 4 € + 200 out × 20 € per million)', (string) Assistant::budget()->spent());
Assistant::ask('check', 'Compare.', 'Buzzer 3V', $schema);
$check($calls === 1, 'the same question again is answered from the store, no second call');

$check(($sent['body']['fallbacks'] ?? '') === 'default', 'an Opus asks with the server-side fallback');
Assistant::save(['model' => 'claude-haiku-5-5', 'price_in' => '0,10', 'price_out' => '0,50'], '');
Assistant::ask('check', 'Compare.', 'Buzzer 5V', $schema);
$check(($sent['body']['model'] ?? '') === 'claude-haiku-5-5' && ! isset($sent['body']['fallbacks']) && ! isset($sent['headers']['anthropic-beta']), 'a Haiku asks without the fallback it has not');
Assistant::save(['model' => 'claude-opus-5-6', 'price_in' => '4', 'price_out' => '20'], '');

$reply = 'not json';
$check(Assistant::ask('check', 'Compare.', 'other', $schema) instanceof WP_Error, 'an answer that is not the structure is refused');

update_option(Assistant::USAGE_OPTION, ['month' => wp_date('Y-m'), 'euro' => 2.5]);
$check(! Assistant::ready(), 'at the monthly limit the AI is off');
update_option(Assistant::USAGE_OPTION, []);

$stock = new StockService();
$s     = $stock->structure();
$door  = new \Taxmod\WordPress\ModelDoor();
$thing = (int) ($door->write([['op' => 'create_record', 'node' => $door->targetOf($s->field('lot_thing')), 'values' => [(string) $s->field('label') => '__ai Buzzer 3V']]])['applied'][0]['id'] ?? 0);
$made  = $s->hasNode('purchase') && $thing > 0 ? $door->write([
    ['op' => 'create_record', 'ref' => 'old', 'node' => (string) $s->node('purchase'), 'values' => [(string) $s->field('label') => '__ai Buzzer 3V aktiv', (string) $s->field('purchase_model') => (string) $thing]],
    ['op' => 'create_record', 'ref' => 'new', 'node' => (string) $s->node('purchase'), 'values' => [(string) $s->field('label') => '__ai buzzer 3V  aktiv']],
]) : [];
$p     = (int) ($made['refs']['new'] ?? 0);
$reply = '{"case":"similar","candidate":0,"differences":[],"note":"x"}';

if ($p === 0) {
    echo "  --   no order item in this site: «Material vorschlagen» not checked\n";
} else {
    $got = $stock->suggestMaterial($p);
    $check(in_array($thing, array_column(array_filter($got['candidates'], static fn (array $c): bool => $c['reason'] === 'same_title'), 'record'), true), 'an earlier order item of the same title brings its material as candidate', wp_json_encode($got['candidates']));
    $check(isset($got['candidates']) && is_array($got['ai']) && ($got['ai']['case'] ?? '') === 'similar', '«Material vorschlagen» answers candidates and the AI verdict', wp_json_encode($got));
    Assistant::forgetKey();
    $off = (new StockService())->suggestMaterial($p);
    $check($off['ai'] === null, 'without the AI it still answers the candidates, ai empty');
}

echo $bad === 0 ? "all green\n" : "$bad failed\n";
exit($bad === 0 ? 0 : 1);
