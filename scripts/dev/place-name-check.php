<?php declare(strict_types=1);
/**
 * Stefan 22.12.2026 «wenn ich einen neuen Platz anlege und der Name ist noch leer und ich wähle ein Projekt, soll der Name mit dem
 * Projektnamen vorgefüllt werden, ansonsten nicht»: the dialog «New storage place» marks its project field and queues
 * assets/place-name.js; in a headless browser, on the dialog as drawn, a chosen project fills an empty name and leaves a typed one.
 *
 *     php scripts/dev/place-name-check.php [path/to/wordpress]
 *
 * Needs node with Playwright and a Chromium for its second half; without them that half is not checked (exit 3).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\StockPage;
use TaxmodStock\WordPress\StockService;
use Taxmod\WordPress\ModelDoor;

wp_set_current_user(1);

$bad   = 0;
$check = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$stock = new StockService();

if (! $stock->structure()->hasNode('project')) {
    echo "place-name-check: skipped, no project node in the stock structure\n";
    exit(0);
}

// A fresh test site has no project; one made here dies with the no-write bracket.
if ($stock->projects() === []) {
    ModelDoor::shared()->write([
        ['op' => 'create_record', 'ref' => 'p', 'node' => (string) $stock->structure()->node('project')],
        ['op' => 'set_values', 'record' => '@p', 'values' => [(string) $stock->structure()->field('label') => '__Place name project']],
    ]);
}

$check((new StockService())->projects() !== [], 'there is a project to choose');

$html = (string) (new ReflectionMethod(StockPage::class, 'newPlaceDialog'))->invoke(new StockPage(), 0, 'lagerstruktur');

$check(str_contains($html, 'data-taxmod-stock-name-from-project="1"'), 'the dialog marks its project field');
$check(wp_script_is('taxmod-stock-place-name', 'enqueued'), 'the script taxmod-stock-place-name is queued');
$check(str_contains($html, 'name="project"') && str_contains($html, 'name="name"'), 'the dialog has the name and the project chooser');

$dir = sys_get_temp_dir() . '/place-name-check-' . getmypid();
@mkdir($dir);
copy(__DIR__ . '/../../assets/place-name.js', $dir . '/place-name.js');
file_put_contents($dir . '/dialog.html', '<!doctype html><html><head><meta charset="utf-8"></head><body>' . $html . '<script src="place-name.js"></script></body></html>');
file_put_contents($dir . '/run.js', <<<'JS'
const { chromium } = require('playwright');
(async () => {
  const b = await chromium.launch(); const p = await b.newPage(); const errs = []; p.on('pageerror', e => errs.push(e.message));
  await p.goto('file://' + __dirname + '/dialog.html');
  const pick = () => p.evaluate(() => {
    const r = [...document.querySelectorAll('input[type="radio"][name="project"]')].find(x => x.value !== '' && x.closest('label') && x.closest('label').textContent.trim() !== '');
    if (!r) { return null; }
    r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true }));
    return r.closest('label').textContent.trim();
  });
  const name = () => p.$eval('input[name="name"]', n => n.value);
  const word = await pick(); await p.waitForTimeout(50); const filled = await name();
  await p.$eval('input[name="name"]', n => { n.value = 'Typed by hand'; });
  await pick(); await p.waitForTimeout(50); const kept = await name();
  console.log(JSON.stringify({ errs, word, filled, kept })); await b.close();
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
$check(is_string($got['word']) && $got['word'] !== '', 'the dialog offers a project to pick');
$check(($got['filled'] ?? '') === ($got['word'] ?? null), 'a chosen project fills the empty name with its name');
$check(($got['kept'] ?? '') === 'Typed by hand', 'a name already there stays as it is');

echo $bad === 0 ? "place-name-check: green\n" : "place-name-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
