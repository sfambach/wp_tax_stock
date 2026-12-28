<?php declare(strict_types=1);

/**
 * D-1438, the question «Platz leer?» after an Umbuchen (his word 2026-11-21: «die null durchgangs abfrage dialog ist immer
 * hinter dem umbuchen dialog evtl umbuche vorher verstecken»): drawn after the page and alone — every other open dialog closes.
 *
 *     php scripts/dev/source-question-check.php
 *
 * Reads the source only; needs no WordPress.
 */

$root = dirname(__DIR__, 2);
$page = (string) file_get_contents($root . '/src/WordPress/Admin/StockPage.php');
$red  = 0;

foreach ([
    'the question is drawn before the page, under its dialogs' => str_contains($page, "[['html' => \$html . \$question . \$this->script("),
    'the question is still added at the top'                   => ! str_contains($page, '$html .= $this->sourceEmptyQuestion();'),
    // Nachtest 1.9.3: the menu «Bestand» draws through parts(); the script must come from there, render() alone never ran.
    'every stock page brings the question\'s script'            => (bool) preg_match('/public function parts\(\): array\s*\{(?:\s*\/\/[^\n]*)*\s*self::enqueueDialogAlone\(\);/', $page),
    // Design-Nachtcheck 20.12. (G3): the closing lives in assets/dialog-alone.js; the question's form names its switch.
    // Gesamttest 1.9.2: render() brings it on every stock page as well (third call).
    'other open dialogs stay open behind the question'         => substr_count($page, 'data-taxmod-stock-alone="') === 2 && substr_count($page, 'self::enqueueDialogAlone();') === 3
        && str_contains((string) file_get_contents($root . '/assets/dialog-alone.js'), "if ( sw !== me ) {"),
    'a question dialog still carries its own script'          => ! str_contains($page, '<script>(function(){function only()'),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "source-question-check: green\n" : "source-question-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
