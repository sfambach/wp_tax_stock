<?php declare(strict_types=1);
/**
 * Earth-e2e 19.12. (Lagerort 67972): the «Zerlegen» drawing stood outside its form, its script read `closest("form")` as null and
 * stopped — no box after it was drawn. The script now finds the form by the id the drawing names. This check runs the page's real
 * script in a headless browser on two drawings: one outside its form (its fields name the form), one inside.
 *
 *     php scripts/dev/split-script-check.php [path/to/wordpress]
 *
 * Needs node with Playwright and a Chromium; without them nothing is checked (exit 3).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';

wp_set_current_user(1);
(new ReflectionMethod(\TaxmodStock\WordPress\Admin\StockPage::class, 'splitAssets'))->invoke(null);
$script = implode("\n", (array) wp_scripts()->get_data('taxmod-stock-split', 'after'));
$dir    = sys_get_temp_dir() . '/split-script-check-' . getmypid();
@mkdir($dir);
file_put_contents($dir . '/split.js', $script);
file_put_contents($dir . '/split.html', '<!doctype html><html><head><meta charset="utf-8"></head><body>'
    . '<form id="F1"><input name="strips" value="2"><input name="extra_loss" value="0"></form>'
    . '<div class="taxmod-dialog-panel"><div class="taxmod-stock-split" data-columns="40" data-rows="1" data-loss="0" data-min="2" data-form="F1"><div class="taxmod-stock-split-strip"></div><div class="taxmod-stock-split-labels"></div><input type="hidden" name="pattern" form="F1"></div><div class="taxmod-stock-split-result">-</div></div>'
    . '<form id="F2"><div class="taxmod-dialog-panel"><div class="taxmod-stock-split" data-columns="20" data-rows="1" data-loss="1" data-min="2" data-form="F2"><div class="taxmod-stock-split-strip"></div><div class="taxmod-stock-split-labels"></div><input type="hidden" name="pattern"></div><input name="strips" value="1"><input name="extra_loss" value="0"><div class="taxmod-stock-split-result">-</div></div></form>'
    . '<script src="split.js"></script></body></html>');
file_put_contents($dir . '/run.js', <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage(); const errs = []; p.on('pageerror', e => errs.push(e.message));
  await p.goto('file://' + __dirname + '/split.html');
  const pins = await p.$$eval('.taxmod-stock-split', bs => bs.map(b => b.querySelectorAll('.taxmod-stock-split-pin').length));
  await p.$eval('.taxmod-stock-split', b => b.querySelectorAll('.taxmod-stock-split-gap')[9].dispatchEvent(new MouseEvent('click', { bubbles: true })));
  const result = await p.$$eval('.taxmod-stock-split-result', rs => rs.map(r => r.textContent));
  const pattern = await p.$eval('#F1', f => new FormData(f).get('pattern'));
  console.log(JSON.stringify({ errs, pins, result, pattern })); await b.close();
})().catch(e => { console.log(JSON.stringify({ fatal: String(e) })); });
JS);

$out = shell_exec('cd ' . escapeshellarg($dir) . ' && node run.js 2>/dev/null');
$got = is_string($out) ? json_decode(trim((string) strrchr("\n" . trim($out), "\n")), true) : null;
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

if (! is_array($got) || isset($got['fatal'])) {
    echo '  --   no headless browser here: nothing checked', is_array($got) ? ' (' . $got['fatal'] . ')' : '', "\n";
    exit(3);
}

$bad   = 0;
$check = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$check($got['errs'] === [], 'the script runs without an error' . ($got['errs'] === [] ? '' : ' — ' . implode('; ', $got['errs'])));
$check(($got['pins'] ?? []) === [40, 20], 'both drawings are drawn, also the one after a drawing outside its form');
$check(str_contains((string) ($got['result'][0] ?? ''), '2 ×'), 'the drawing outside its form shows its result, counted for its form\'s two strips');
$check(($got['pattern'] ?? '') === '10', 'its cut is sent with its form');

echo $bad === 0 ? "split-script-check: green\n" : "split-script-check: $bad failed\n";
exit($bad === 0 ? 0 : 1);
