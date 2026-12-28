<?php declare(strict_types=1);

/**
 * Every page of the logistics navigation, opened in a browser as a person opens it (Stefan 28.12.: «Das haben wir gebaut,
 * nachdem wir alles definiert haben. Dennoch schaut's anders aus» — the module «Entwicklung» passed the gate with a list without
 * bar, without «+», in English, and the revision page of Fertigung without its head). The static guards read the code; this
 * reads the drawn page, whatever module drew it, so a new module is measured the day it hangs a page into the navigation.
 *
 * ```mermaid
 * flowchart LR
 *   N["Logistik navigation: every link"] --> P["page"]
 *   P --> F["M1 one masthead (ListPage::page)"]
 *   P --> L["M2 a counted list «What (n)» has the list bar"]
 *   P --> D["M3 German: no English word in heading, menu, column heads, buttons"]
 *   P --> R["first record link of each list"] --> H["M4 a record page has its head"]
 *   L --> C["M5 a list of records that can be made has «+» (lib/menu-pages-create.json)"]
 * ```
 *
 *     php scripts/dev/menu-pages-check.php [path/to/wordpress]     (WP_URL: default http://127.0.0.1:8080)
 *
 * Needs the test system served (php -S) and node with playwright. Reads only (GET); nothing is written.
 */

$root = rtrim((string) ($argv[1] ?? getenv('WP_ROOT') ?: '/home/user/wordpress'), '/');

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$url = rtrim((string) (getenv('WP_URL') ?: 'http://127.0.0.1:8080'), '/');

if (@file_get_contents($url . '/wp-login.php') === false) {
    echo "  --   the test system does not answer at {$url}: nothing checked\n";
    exit(3);
}

$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$admin   = (int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 1);
$expires = time() + HOUR_IN_SECONDS;
$token   = WP_Session_Tokens::get_instance($admin)->create($expires);
$auth    = wp_generate_auth_cookie($admin, $expires, 'auth', $token);
$logged  = wp_generate_auth_cookie($admin, $expires, 'logged_in', $token);

/**
 * Pages whose list makes records a person adds by hand: they carry «+» or «Neu…» (M5). A list that only shows what a process made
 * (Bestand, Wareneingang, In Bau …) is not named. Keyed `page=…&module=…&tab=…` (only those the address carries).
 */
$create = json_decode((string) file_get_contents(__DIR__ . '/lib/menu-pages-create.json'), true)['pages'] ?? [];

/**
 * Pages known to fail one rule, with the reason (lib/menu-pages-known.json): reported as «known», not red. Take a page out once fixed.
 */
$known = json_decode((string) file_get_contents(__DIR__ . '/lib/menu-pages-known.json'), true)['pages'] ?? [];
$checkPage = static function (string $key, string $rule, bool $ok, string $what, string $detail = '') use ($check, $known): void {
    if (! $ok && isset($known[$key][$rule])) {
        echo "  known {$what} — {$known[$key][$rule]}\n";
        return;
    }
    $check($ok, $what, $detail);
};

$dir = sys_get_temp_dir() . '/taxmod-menu-pages-' . getmypid();
@mkdir($dir);
file_put_contents($dir . '/run.js', <<<'JS'
const { chromium } = require('playwright');
const [base, auth, authName, logged, loggedName, createJson] = process.argv.slice(2);
const create = JSON.parse(createJson);
// Words of the source language a German screen never shows in its frame (Stefan 28.12.: «Development», «Projects», «Project type»).
const ENGLISH = /\b(Development|Manufacturing|Projects?|Project type|Revisions?|Orders?|Settings|Save|Back|Search|Delete|Edit|Add|New|Labels?|Printers?|Workplaces?|Contacts?|Purchasing|Warehouse|Goods in|Underway|Logistics|Material groups|Choice lists|Units|No \w+ yet|Project type|Quantity|Price)\b/;
const key = u => { const q = new URL(u).searchParams; return ['page', 'module', 'tab'].filter(n => q.get(n)).map(n => n + '=' + q.get(n)).join('&'); };
const MEASURE = () => {
  const root = document.querySelector('#wpbody-content') || document.body;
  const text = e => (e.innerText || e.value || e.getAttribute('title') || '').trim();
  const mast = root.querySelectorAll('.taxmod-masthead-card');
  const frame = [...root.querySelectorAll('.taxmod-masthead-card h1, th, .button, .taxmod-page-section > h2, .taxmod-list-head')]
    .map(text).filter(t => t !== '');
  const lists = [...root.querySelectorAll('.taxmod-page-section')].map(s => {
    const h = s.querySelector(':scope > h2, .taxmod-list-head');
    const head = h ? text(h) : '';
    const counted = /\(\d+\)\s*$/.test(head);
    const rows = [...s.querySelectorAll('table tbody tr')];
    const links = rows.map(r => r.querySelector('a[href*="admin.php?page=taxmod"]')).filter(a => a).map(a => a.href);
    return { head, counted, bar: !!s.querySelector('.taxmod-list-bar'), table: !!s.querySelector('table'), first: links[0] || '' };
  });
  const shown = e => !!(e.offsetWidth || e.offsetHeight || e.getClientRects().length);
  const plus = [...root.querySelectorAll('.button, button, a.taxmod-button, label.taxmod-dialog-open')].some(e => shown(e)
    && (e.querySelector('.dashicons-plus, .dashicons-plus-alt, .dashicons-plus-alt2') || /^(\+|Neu|Neue|Neuer|Neues|Anlegen)\b/.test(text(e))));
  const record = !!root.querySelector('.taxmod-record-details, .taxmod-record-tabbed');
  const head = !!root.querySelector('.taxmod-record-head');
  const fatal = /Fatal error|Kritischer Fehler|could not be drawn|konnte nicht gezeichnet/.test(root.innerText || '');
  const nav = [...document.querySelectorAll('#taxmod-shell-nav a[href]')].map(a => ({ href: a.href, label: text(a) }));
  return { mast: mast.length, frame, lists, plus, record, head, fatal, nav };
};
(async () => {
  const out = { pages: [], records: [] };
  const browser = await chromium.launch();
  try {
    const context = await browser.newContext({ locale: 'de-DE' });
    const host = new URL(base).hostname;
    await context.addCookies([
      { name: authName, value: auth, domain: host, path: '/wp-admin' },
      { name: loggedName, value: logged, domain: host, path: '/' },
    ]);
    const page = await context.newPage();
    await page.goto(base + '/wp-admin/admin.php?page=taxmod-lager-cockpit', { waitUntil: 'domcontentloaded' });
    const first = await page.evaluate(MEASURE);
    const seen = new Set();
    const queue = first.nav.filter(n => { const k = key(n.href); if (seen.has(k) || !/^page=taxmod/.test(k)) return false; seen.add(k); return true; });
    out.nav = first.nav.map(n => n.label);
    for (const n of queue) {
      await page.goto(n.href, { waitUntil: 'domcontentloaded', timeout: 60000 });
      const m = await page.evaluate(MEASURE);
      m.key = key(n.href); m.label = n.label; m.wantsPlus = create.includes(m.key);
      delete m.nav;
      out.pages.push(m);
      for (const l of m.lists.filter(l => l.first !== '').slice(0, 1)) {
        await page.goto(l.first, { waitUntil: 'domcontentloaded', timeout: 60000 });
        const r = await page.evaluate(MEASURE);
        out.records.push({ from: m.key, url: l.first.replace(base, ''), record: r.record, head: r.head, mast: r.mast, fatal: r.fatal });
      }
    }
  } catch (e) {
    out.fatal = String(e);
  }
  await browser.close();
  console.log(JSON.stringify(out));
})();
JS);

$raw = shell_exec('cd ' . escapeshellarg($dir) . ' && node run.js ' . implode(' ', array_map('escapeshellarg', [$url, $auth, AUTH_COOKIE, $logged, LOGGED_IN_COOKIE, (string) wp_json_encode($create)])) . ' 2>&1');
$got = is_string($raw) ? json_decode(trim((string) strrchr("\n" . trim($raw), "\n")), true) : null;
array_map('unlink', glob($dir . '/*') ?: []);
@rmdir($dir);
WP_Session_Tokens::get_instance($admin)->destroy($token);

$check(is_array($got) && ! isset($got['fatal']), 'the browser went through the navigation', is_array($got) ? (string) ($got['fatal'] ?? '') : 'no answer from node/playwright: ' . substr((string) $raw, 0, 300));

if (! is_array($got) || isset($got['fatal'])) {
    exit(1);
}

$english = '/\b(Development|Manufacturing|Projects?|Project type|Revisions?|Orders?|Settings|Save|Back|Search|Delete|Edit|Add|New|Labels?|Printers?|Workplaces?|Contacts?|Purchasing|Warehouse|Goods in|Underway|Logistics|Material groups|Choice lists|Units|No \w+ yet|Project type|Quantity|Price)\b/';
$check(count($got['pages']) >= 5, 'the navigation names its pages', (string) count($got['pages']));
$check(preg_grep($english, $got['nav']) === [], 'M3 the navigation is German', implode(', ', preg_grep($english, $got['nav'])));

foreach ($got['pages'] as $p) {
    $name = $p['label'] . ' (' . $p['key'] . ')';
    $checkPage($p['key'], 'M0', ! $p['fatal'], "M0 {$name}: drawn without error");
    $checkPage($p['key'], 'M1', $p['mast'] === 1, "M1 {$name}: one masthead (page drawn by the shared page)", (string) $p['mast']);
    $words = array_values(preg_grep($english, $p['frame']));
    $checkPage($p['key'], 'M3', $words === [], "M3 {$name}: German in heading, column heads and buttons", implode(' | ', array_slice($words, 0, 6)));

    foreach ($p['lists'] as $l) {
        if ($l['counted']) {
            $checkPage($p['key'], 'M2', $l['bar'], "M2 {$name}: the list «{$l['head']}» has the list bar");
        }
    }

    if ($p['wantsPlus']) {
        $checkPage($p['key'], 'M5', $p['plus'], "M5 {$name}: records are made here, so «+» stands on the page");
    }
}

foreach ($got['records'] as $r) {
    if ($r['record']) {
        $check($r['head'], "M4 record page {$r['url']} (from {$r['from']}): has its head");
    }
}

echo $bad === 0 ? "\nall green\n" : "\n{$bad} failed\n";
exit($bad === 0 ? 0 : 1);
