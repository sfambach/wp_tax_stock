<?php declare(strict_types=1);

/**
 * D-1666 against a local WordPress: the eye on a logistics page opens a record no page here keeps on this module's record page,
 * never on the modeller's; in the modeller it stays the modeller's. The page shows the record read-only with links that stay here,
 * offers «Bearbeiten» only with the right to write data, and asks «Verwendet von» only when that section is opened. A ceiling on
 * the queries of one record page holds the drawing to one read per kind, not one per field (CD-7, Prüftor 2026-12-02).
 *
 *     php scripts/dev/record-page-check.php [path/to/wordpress]
 *
 * Uses the modeller's no-write bracket: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodStock\WordPress\Admin\Pages;
use TaxmodStock\WordPress\Admin\RecordPage;

wp_set_current_user(1);

// As navigation-check: on a database without the owner's structure the check builds the small one stock-check uses.
global $wpdb;
$gespeichert = (array) get_option(\TaxmodStock\WordPress\StockService::OPTION, []);
$lagerKnoten = (int) ($gespeichert['nodes']['lager'] ?? 0);

if ($lagerKnoten === 0 || (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}taxmod_nodes WHERE id = %d", $lagerKnoten)) === 0) {
    $kind = 'aggregation';
    require __DIR__ . '/lib/struktur.php';
}

$fehler = 0;
$pruefe = static function (bool $gut, string $was) use (&$fehler): void {
    printf("  %-4s %s\n", $gut ? 'ok' : 'FAIL', $was);
    $fehler += $gut ? 0 : 1;
};

$apply = static fn (array $changes): array => (array) wp_get_ability('taxmod/apply')->execute(['changes' => $changes]);
$bau   = $apply([
    ['op' => 'create_node', 'ref' => 'ast', 'name' => '__rp Ast', 'parent' => 402],
    ['op' => 'create_node', 'ref' => 'hersteller', 'name' => '__rp Hersteller', 'parent' => '@ast'],
    ['op' => 'add_field', 'ref' => 'hname', 'node' => '@hersteller', 'name' => '__rp Name', 'target' => 1175, 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'create_node', 'ref' => 'teil', 'name' => '__rp Teil', 'parent' => '@ast'],
    ['op' => 'add_field', 'ref' => 'tname', 'node' => '@teil', 'name' => '__rp Name', 'target' => 1175, 'kind' => 'composition', 'multiplicity' => '0..1'],
    ['op' => 'add_field', 'ref' => 'von', 'node' => '@teil', 'name' => '__rp Hersteller', 'target' => '@hersteller', 'kind' => 'aggregation', 'multiplicity' => '0..1'],
    ['op' => 'create_record', 'ref' => 'ti', 'node' => '@hersteller'],
    ['op' => 'set_values', 'record' => '@ti', 'values' => ['@hname' => '__rp TI']],
    ['op' => 'create_record', 'ref' => 'chip', 'node' => '@teil'],
]);
$ref = static fn (string $name): int => (int) ($bau['refs'][$name] ?? 0);

if ($ref('chip') === 0) {
    echo "record-page-check: FAIL — Aufbau abgelehnt: " . wp_json_encode($bau) . "\n";
    exit(1);
}

$apply([['op' => 'set_values', 'record' => (string) $ref('chip'), 'values' => [(string) $ref('tname') => '__rp NE555', (string) $ref('von') => (string) $ref('ti')]]]);

$open      = \Taxmod\WordPress\Admin\NodesScreen::openRecordArgument();
$toModeller = static fn (string $html): bool => preg_match('/page=taxmod(&|&amp;|"|\')/', $html) === 1;

// Prüftor Auflage 3: the contact branch is the one the structure names, never a node found by its name.
$kontakte = (new \TaxmodStock\WordPress\StockService())->contactRoot();

if ($kontakte <= 0) {
    $ast      = $apply([['op' => 'create_node', 'ref' => 'k', 'name' => '__rp Kontakte', 'parent' => 402]]);
    $kontakte = (int) ($ast['refs']['k'] ?? 0);
    $option   = (array) get_option(\TaxmodStock\WordPress\StockService::OPTION, []);
    $option['nodes']['contact'] = $kontakte;
    update_option(\TaxmodStock\WordPress\StockService::OPTION, $option);
}


echo "== das Auge ==\n";
$_GET  = ['page' => Pages::RECORD];
$heim  = (string) apply_filters('taxmod_record_home', null, $ref('ti'), $ref('hersteller'));
$pruefe(str_contains($heim, 'page=' . Pages::RECORD) && str_contains($heim, $open . '=' . $ref('ti')), "auf einer Logistik-Seite öffnet ein Satz ohne eigene Seite die Satzansicht ({$heim})");
$_GET  = ['page' => 'taxmod'];
$pruefe(apply_filters('taxmod_record_home', null, $ref('ti'), $ref('hersteller')) === null, 'im Modeller bleibt er beim Modeller');
$_GET  = ['page' => Pages::RECORD];
$pruefe(apply_filters('taxmod_record_home', null, 2147483646, 0) === null, 'einen Satz, den es nicht gibt, öffnet keine Seite');
$kontakt = (int) ($apply([['op' => 'create_record', 'ref' => 'c', 'node' => (string) $kontakte]])['refs']['c'] ?? 0);
$adresse = (string) apply_filters('taxmod_record_home', null, $kontakt, $kontakte);
$pruefe($kontakt > 0 && str_contains($adresse, 'page=' . Pages::CONTACTS) && str_contains($adresse, 'kontakt=' . $kontakt), "ein Kontakt öffnet die Seite Kontakte ({$adresse})");

echo "\n== die Satzansicht ==\n";
$_GET = ['page' => Pages::RECORD, $open => (string) $ref('chip')];
global $wpdb;
// D-1666 (Prüftor 2026-12-03): «Verwendet von» is read on opening, not on loading — counted at the SQL that asks who points here.
$fragtVerweise = static function (callable $tue, int $satz): array {
    $gefragt = 0;
    $zaehle  = static function (string $sql) use (&$gefragt, $satz): string {
        $gefragt += preg_match("/value_ref_kind = 'record' AND value_ref (= {$satz}\\b|IN \\([^)]*\\b{$satz}\\b)/", $sql) === 1 ? 1 : 0;

        return $sql;
    };
    add_filter('query', $zaehle);
    $html = $tue();
    remove_filter('query', $zaehle);

    return [$html, $gefragt];
};
$vorher         = $wpdb->num_queries;
[$seite, $beim] = $fragtVerweise(static fn (): string => (new RecordPage())->render(), $ref('chip'));
$zahl           = $wpdb->num_queries - $vorher;
$pruefe($beim === 0, "beim Laden fragt die Seite nicht, wer auf den Satz verweist ({$beim})");
$pruefe(str_contains($seite, '__rp NE555') && str_contains($seite, '__rp TI'), 'sie zeigt die Werte des Satzes, auch den gewählten Hersteller');
$pruefe(str_contains($seite, $open . '=' . $ref('ti')) && str_contains($seite, 'page=' . Pages::RECORD), 'der Hersteller ist ein Link auf die Satzansicht hier');
$pruefe(! $toModeller($seite), 'kein Link führt auf die Seite des Modellers');
$pruefe(str_contains($seite, 'bearbeiten=1'), '«Bearbeiten» steht da, mit dem Recht, Daten zu schreiben');
$pruefe(! str_contains($seite, '<input') || ! str_contains($seite, 'taxmod-record-editor'), 'die Ansicht selbst ist kein Formular');
$pruefe(str_contains($seite, 'taxmod-list-lazy') && str_contains($seite, RecordPage::DETAILS) && ! str_contains($seite, esc_html__('Referred to by', 'taxmod')),
    '«Verwendet von» ist zugeklappt und noch nicht geladen');
// Prüftor 2026-12-02, Auflage 1: one read per kind, not per field. Measured 2026-12-03: the first page of a run reads the model's
// caches too (45–61); the next one 38, and the same 38 with eight more filled fields — the ceiling is on that one, with a little room.
$messe  = static function () use ($wpdb): int {
    $vorher = $wpdb->num_queries;
    (new RecordPage())->render();

    return $wpdb->num_queries - $vorher;
};
$warm   = $messe();
$pruefe($warm <= 45, "eine Satzseite fragt die Datenbank höchstens 45-mal ({$warm}, die erste des Laufs {$zahl})");
$mehr   = [];
$felder = $apply(array_map(static fn (int $i): array => ['op' => 'add_field', 'ref' => 'f' . $i, 'node' => (string) $ref('teil'), 'name' => '__rp Feld ' . $i, 'target' => 1175, 'kind' => 'composition', 'multiplicity' => '0..1'], range(1, 8)));

foreach ((array) ($felder['refs'] ?? []) as $id) {
    $mehr[(string) $id] = '__rp Wert';
}

$apply([['op' => 'set_values', 'record' => (string) $ref('chip'), 'values' => $mehr]]);
// Since 18.12. the record view and its head share the modeller's screen until the next write: the first page after the write builds it
// again, so it is measured warm here as above — the fields are what is compared, not the screen.
$messe();
$breit = $messe();
$pruefe(count($mehr) === 8 && $breit <= $warm, "acht Felder mehr kosten keine Abfrage mehr ({$warm} → {$breit}, CD-7)");

echo "\n== Verwendet von, beim Aufklappen ==\n";
[$verweise, $auf] = $fragtVerweise(static fn (): string => (new RecordPage())->referrers(['record' => (string) $ref('ti')]), $ref('ti'));
$pruefe($auf === 1, "das Aufklappen liest die Verweise in einer Abfrage ({$auf})");
$pruefe(str_contains($verweise, $open . '=' . $ref('chip')) && ! $toModeller($verweise), 'der Hersteller nennt das Teil, das auf ihn zeigt, als Link hierher');
$pruefe(str_contains((new RecordPage())->referrers(['record' => (string) $ref('chip')]), esc_html__('No other record refers to this.', 'taxmod-stock')), 'wo nichts verweist, steht das da');

echo "\n== Bearbeiten nur mit Recht ==\n";
$_GET    = ['page' => Pages::RECORD, $open => (string) $ref('chip'), 'bearbeiten' => '1'];
$pruefe(str_contains((new RecordPage())->render(), '<form'), 'mit dem Recht öffnet «Bearbeiten» den Satz-Editor');
$leser = wp_insert_user(['user_login' => '__rp_leser', 'user_pass' => wp_generate_password(), 'role' => 'subscriber']);
$leser = is_int($leser) ? new WP_User($leser) : null;
$leser?->add_cap(\Taxmod\WordPress\Rights::VIEW);
wp_set_current_user($leser?->ID ?? 0);
$nurLesen = (new RecordPage())->render();
// D-1876: the scan field in the head is a search form on every page, not an edit form.
$ohneKopf = (string) preg_replace('~<form[^>]*class="taxmod-head-scan".*?</form>~s', '', $nurLesen);
$pruefe($leser !== null && str_contains($nurLesen, '__rp NE555') && ! str_contains($nurLesen, 'bearbeiten=1') && ! str_contains($ohneKopf, '<form'),
    'ohne das Recht: nur lesen, kein «Bearbeiten», kein Formular');
wp_set_current_user(1);
$_GET = [];

echo "\n== Ablehnung nach dem Speichern (Earth r89) ==\n";
// The modeller's save comes back as NodesScreen builds it: `taxmod_message` rawurlencoded into the host's address.
$abgelehnt = 'Nicht gespeichert: «Bauform» – __rp gibt es in dieser Auswahl nicht & <b>so</b>';
$zurueck   = add_query_arg(['taxmod_message' => rawurlencode($abgelehnt)], RecordPage::url($ref('chip')));
parse_str((string) parse_url($zurueck, PHP_URL_QUERY), $_GET);
$seite = (new RecordPage())->render();
$pruefe(str_contains($seite, '<div class="notice notice-error inline is-dismissible"><p>' . esc_html(sanitize_text_field($abgelehnt)) . '</p></div>'),
    'Earth r89: die Ablehnung steht ganz auf der Seite, als Fehler (inline, D-1916), escaped');
$_GET[\Taxmod\WordPress\Admin\NodesScreen::openRecordArgument()] = (string) $ref('chip');
$_GET['bearbeiten'] = '1';
$pruefe(str_contains((new RecordPage())->render(), 'notice notice-error inline'), 'Earth r89: auch im Satz-Editor');
$_GET = ['page' => Pages::RECORD, $open => (string) $ref('chip'), 'taxmod_message' => 'ok'];
$pruefe(! str_contains((new RecordPage())->render(), 'notice-error'), 'Earth r89: «ok» ist keine Ablehnung');
$_GET = [];

echo $fehler === 0 ? "\nrecord-page-check: ok\n" : "\nrecord-page-check: {$fehler} FAIL\n";
exit($fehler === 0 ? 0 : 1);
