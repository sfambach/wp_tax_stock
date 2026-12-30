<?php declare(strict_types=1);
/**
 * Stefan 30.12.2026 «Auf der Wareneingangsseite lädt immer noch alle Positionen neu … da sollte man zumindest so ein Warten-Logo
 * hinmachen»: an order's lazy items show a spinner while they load; once loaded they are kept (data-taxmod-keep) when the page is
 * drawn again after a save, and only the order the save came from loads its items again. In a headless browser on the page's
 * own script, with the positions request answered by a stub.
 *
 *     php scripts/dev/positions-reload-check.php [path/to/wordpress]
 *
 * Needs node with Playwright and a Chromium; without them nothing is checked (exit 3).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\StockPage;

wp_set_current_user(1);

$bad   = 0;
$check = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

(new StockPage())->script(true);
$code = implode("\n", (array) wp_scripts()->get_data('taxmod-stock-stockpage-script-7', 'after'));
$check(str_contains($code, 'spinner is-active') && str_contains($code, 'data-taxmod-keep'), 'the page script draws a spinner and keeps loaded items');

$box  = static fn (int $order): string => '<div class="taxmod-stock-positions" id="taxmod-stock-positions-' . $order . '" data-order="' . $order . '" data-stage="arrived"></div>';
$dir  = sys_get_temp_dir() . '/positions-reload-check-' . getmypid();
@mkdir($dir);
file_put_contents($dir . '/page.js', $code);
file_put_contents($dir . '/page.html', '<!doctype html><html><head><meta charset="utf-8"></head><body><div class="wrap">' . $box(1) . $box(2) . '</div>'
    . '<script>window.asked=[];window.hold=false;window.fetch=function(u){var o=new URL(u,location.href).searchParams.get("order");if(o===null){return Promise.reject();}window.asked.push(o);'
    . 'return new Promise(function(done){var go=function(){if(window.hold){return setTimeout(go,20);}done({json:function(){return {success:true,data:{html:\'<form id="f\'+o+\'"><button type="submit">Save</button></form><p>rows of \'+o+\'</p>\'}};}});};setTimeout(go,20);});};</script>'
    . '<script src="page.js"></script></body></html>');
file_put_contents($dir . '/run.js', <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage(); const errs = []; p.on('pageerror', e => errs.push(e.message));
  await p.goto('file://' + __dirname + '/page.html');
  await p.evaluate(() => { window.hold = true; });
  const busy = await p.$eval('#taxmod-stock-positions-1', d => ({ spinner: !!d.querySelector('.spinner.is-active'), aria: d.getAttribute('aria-busy') }));
  await p.evaluate(() => { window.hold = false; });
  await p.waitForFunction(() => document.querySelectorAll('[data-taxmod-keep]').length === 2, null, { timeout: 5000 }).catch(() => {});
  const first = await p.evaluate(() => window.asked.slice());
  // A save without a box: the page drawn again asks for nothing.
  await p.evaluate(() => { window.asked = []; document.querySelector('.wrap').dispatchEvent(new CustomEvent('taxmod:replaced', { bubbles: true })); });
  await p.waitForTimeout(150); const none = await p.evaluate(() => window.asked.slice());
  // A save in order 2's items: only order 2 loads again.
  await p.evaluate(() => { const f = document.getElementById('f2'); f.addEventListener('submit', e => e.preventDefault()); f.requestSubmit(); document.querySelector('.wrap').dispatchEvent(new CustomEvent('taxmod:replaced', { bubbles: true })); });
  await p.waitForTimeout(200); const again = await p.evaluate(() => window.asked.slice());
  const text1 = await p.$eval('#taxmod-stock-positions-1', d => d.textContent);
  console.log(JSON.stringify({ errs, busy, first, none, again, text1 })); await b.close();
})().catch(e => { console.log(JSON.stringify({ fatal: String(e) })); });
JS);

$out = shell_exec('cd ' . escapeshellarg($dir) . ' && node run.js 2>/dev/null');
$got = is_string($out) ? json_decode(trim((string) strrchr("\n" . trim($out), "\n")), true) : null;
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);

if (! is_array($got) || isset($got['fatal'])) {
    echo '  --   no headless browser here: the script is not checked', is_array($got) ? ' (' . $got['fatal'] . ')' : '', "\n";
    exit($bad === 0 ? 3 : 1);
}

$check($got['errs'] === [], 'the script runs without an error' . ($got['errs'] === [] ? '' : ' — ' . implode('; ', $got['errs'])));
$check(($got['busy']['spinner'] ?? false) && ($got['busy']['aria'] ?? '') === 'true', 'while the items load, the box shows a spinner and is marked busy');
$check(count($got['first'] ?? []) === 2, 'both open orders load their items once');
$check(($got['none'] ?? null) === [], 'the page drawn again after a save loads no items again');
$check(($got['again'] ?? null) === ['2'], 'a save in one order\'s items loads only that order again');
$check(str_contains((string) ($got['text1'] ?? ''), 'rows of 1'), 'the other order keeps its items');

echo $bad === 0 ? "positions-reload-check: green\n" : "positions-reload-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
