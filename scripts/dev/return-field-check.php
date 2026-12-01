<?php declare(strict_types=1);

/**
 * Fertigung-Meldung 01.12.: a form's hidden `return` field held the address decoded, and the act decodes it once more
 * (`returnUrl`). An origin from another module (D-1179, `taxmod_from`) then split into the address's own arguments — after
 * «Ausbuchen» the page jumped to Fertigung › Projekte «Diese Ansicht gibt es nicht». Every `return` and `host_return` field
 * carries its value encoded once; this finds one that does not, without WordPress.
 *
 *     php scripts/dev/return-field-check.php
 */

$file = dirname(__DIR__, 2) . '/src/WordPress/Admin/StockPage.php';
$code = (string) file_get_contents($file);
$red  = 0;

preg_match_all('/name="(?:return|\'\s*\.\s*self::HOST_RETURN\s*\.\s*\')" value="\'\s*\.\s*esc_attr\((.*?)\)\s*\.\s*\'">/', $code, $fields, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

foreach ($fields as $field) {
    if (! str_starts_with($field[1][0], 'rawurlencode(')) {
        $red++;
        echo 'RED  StockPage.php:' . (substr_count(substr($code, 0, $field[0][1]), "\n") + 1) . ' return field not encoded: ' . $field[1][0] . "\n";
    }
}

if (count($fields) === 0) {
    $red++;
    echo "RED  no return field found — the pattern no longer matches StockPage.php\n";
}

echo $red === 0 ? 'GREEN ' . count($fields) . " return fields encoded once\n" : "RED\n";
exit($red === 0 ? 0 : 1);
