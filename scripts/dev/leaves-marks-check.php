<?php declare(strict_types=1);
/**
 * F62 (Stefan 28.12.2026, «hätte ich darauf hingewiesen werden müssen. Und dann noch speichern können»): the step forms of
 * Einkauf (Bedarf, Bestellung) and the bulk result of Wareneingang › Test carry `data-taxmod-leaves`, so the modeller's
 * save-state.js asks «Speichern und weiter / Ohne Speichern weiter / Abbrechen» before unsaved quantities or a typed test result
 * go — only from the modeller that asks on it (Plugin::LEAVES_MODELLER), older ones are left as they were.
 *
 *     php scripts/dev/leaves-marks-check.php
 *
 * Reads the source and asks the gate with a stand-in modeller version; needs no WordPress.
 */

namespace Taxmod\WordPress {
    if (! class_exists(Plugin::class, false)) {
        final class Plugin
        {
            public const VERSION = '9.9.9';
        }
    }
}

namespace {
    $root     = dirname(__DIR__, 2);
    $purchase = (string) file_get_contents($root . '/src/WordPress/Admin/PurchasePage.php');
    $inbound  = (string) file_get_contents($root . '/src/WordPress/Admin/InboundPage.php');
    $plugin   = (string) file_get_contents($root . '/src/WordPress/Plugin.php');
    $red      = 0;
    $mark     = '\\TaxmodStock\\WordPress\\Plugin::leaves()';

    preg_match('/public static function leaves\(\): string\s*\{\s*return (.*?);\s*\}/s', $plugin, $gate);
    preg_match("/LEAVES_MODELLER = '([0-9.]+)'/", $plugin, $min);
    $asks = static fn (string $version): string => (string) eval('return ' . str_replace(['\\Taxmod\\WordPress\\Plugin::VERSION', 'self::LEAVES_MODELLER'], [var_export($version, true), var_export($min[1] ?? '', true)], $gate[1] ?? "''") . ';');

    foreach ([
        'the gate names the modeller with F62'                       => ($min[1] ?? '') !== '' && isset($gate[1]),
        'a modeller with F62 gets the mark'                          => $asks($min[1] ?? '0') === ' data-taxmod-leaves',
        'an older modeller gets no mark'                             => $asks('1.9.9') === '',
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
