<?php declare(strict_types=1);
/**
 * F62 (Stefan 28.12.2026, «hätte ich darauf hingewiesen werden müssen. Und dann noch speichern können»): the step forms of
 * Einkauf (Bedarf, Bestellung) and the bulk result of Wareneingang › Test carry `data-taxmod-leaves`, so the modeller's
 * save-state.js asks «Speichern und weiter / Ohne Speichern weiter / Abbrechen» before unsaved quantities or a typed test result
 * go — only from the modeller that asks on it (Plugin::LEAVES_MODELLER), older ones are left as they were.
 *
 *     php scripts/dev/leaves-marks-check.php
 *
 * Reads the source; needs no WordPress.
 */

namespace {
    $root     = dirname(__DIR__, 2);
    $purchase = (string) file_get_contents($root . '/src/WordPress/Admin/PurchasePage.php');
    $inbound  = (string) file_get_contents($root . '/src/WordPress/Admin/InboundPage.php');
    $plugin   = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
    $red      = 0;
    $mark     = '\\TaxmodStock\\WordPress\\Plugin::leaves()';

    preg_match('/public static function leaves\(\): string\s*\{\s*return (.*?);\s*\}/s', $plugin, $gate);
    preg_match("/LEAVES_MODELLER = '([0-9.]+)'/", $plugin, $min);
    $asks = static fn (string $version): bool => version_compare($version, $min[1] ?? '99', '>=');

    // Prüftor 28.12.: each marked form opener, put together as PHP builds it, read back by DOMDocument — action ends on
    // admin-post.php and the hidden fields after it stay fields (a lost quote ate the markup up to the next one).
    $openers = [];
    preg_match_all("/'<form method=\"post\"[^;]*?" . preg_quote($mark, '/') . "[^;]*?'>'/s", $purchase . $inbound, $found);

    foreach ($found[0] as $code) {
        $code = preg_replace('/esc_attr\([^()]*(\([^()]*\))?[^()]*\)/', "'taxmod-x'", $code);
        $code = str_replace(["esc_url(admin_url('admin-post.php'))", $mark, '($confirm === \'\' ? \'\' : ListPage::confirm($confirm))'], ["'/wp-admin/admin-post.php'", "' data-taxmod-leaves'", "''"], $code);
        $openers[] = (string) eval('return ' . $code . ';');
    }

    $formsHold = $openers !== [];

    foreach ($openers as $opener) {
        $dom = new DOMDocument();
        @$dom->loadHTML('<html><body>' . $opener . '<input type="hidden" name="order" value="1"></form></body></html>');
        $form  = $dom->getElementsByTagName('form')->item(0);
        $formsHold = $formsHold && $form !== null && str_ends_with((string) $form->getAttribute('action'), 'admin-post.php')
            && $form->hasAttribute('data-taxmod-leaves') && $dom->getElementsByTagName('input')->length === 1;
    }

    foreach ([
        'every marked form keeps its action and its fields (' . count($openers) . ' read back)' => $formsHold && count($openers) >= 3,
        'the gate names the modeller with F62 and asks its version'  => ($min[1] ?? '') !== '' && isset($gate[1])
            && str_contains($gate[1], "version_compare(\\Taxmod\\WordPress\\Plugin::VERSION, self::LEAVES_MODELLER, '>=') ? ' data-taxmod-leaves' : ''"),
        'a modeller with F62 gets the mark, an older one none'       => $asks($min[1] ?? '0') && ! $asks('1.9.9'),
        'Einkauf: each act form (back, discard, private …) is marked' => str_contains($purchase, 'class="taxmod-inline"\' . ' . $mark),
        'Einkauf › Bedarf: the move and «Bestellungen anlegen» forms are marked' => substr_count($purchase, $mark) >= 4,
        'Wareneingang › Test: the bulk result is marked'             => str_contains($inbound, "'id=\"' . self::BULK_FORM . '\"' . " . $mark),
    ] as $what => $green) {
        echo ($green ? '  ok   ' : '  FAIL ') . $what . "\n";
        $red += $green ? 0 : 1;
    }

    echo $red === 0 ? "leaves-marks-check: green\n" : "leaves-marks-check: {$red} red\n";
    exit($red === 0 ? 0 : 1);
}
