<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Review 12.12.2026: «reservieren» stood in two arms of the same `match` of the stock page — the reservation of material and
 * the flag «reserviert für Produktion» of a place (D-1082). PHP takes the first arm and says nothing, so the flag was never
 * set. A word may stand in one arm of a `match` only; this reads the sources and names every second one.
 */
final class MatchArmsTest extends TestCase
{
    #[Test]
    public function no_word_stands_in_two_arms_of_one_match(): void
    {
        $doubles = [];
        $files   = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (str_ends_with((string) $file, '.php')) {
                $doubles = [...$doubles, ...self::doubleArms((string) $file)];
            }
        }

        self::assertSame([], $doubles);
    }

    /** @return list<string> «Datei:Zeile 'wort' (zuerst Zeile n)» for each literal that opens a second arm of the same match. */
    private static function doubleArms(string $file): array
        {
        $t = token_get_all((string) file_get_contents($file));
        $n = count($t); $found = [];
        for ($i = 0; $i < $n; $i++) {
            if (! is_array($t[$i]) || $t[$i][0] !== T_MATCH) { continue; }
            $line = $t[$i][2];
            // skip the subject «( … )»
            $j = $i + 1; $depth = 0;
            for (; $j < $n; $j++) { $x = is_array($t[$j]) ? '' : $t[$j]; if ($x === '(') { $depth++; } elseif ($x === ')') { if (--$depth === 0) { break; } } }
            for (; $j < $n && $t[$j] !== '{'; $j++) {}
            $depth = 0; $inCondition = true; $seen = [];
            for ($j++; $j < $n; $j++) {
                $tok = $t[$j]; $x = is_array($tok) ? '' : $tok;
                if ($x === '(' || $x === '[' || $x === '{') { $depth++; continue; }
                if ($x === ')' || $x === ']') { $depth--; continue; }
                if ($x === '}') { if ($depth === 0) { break; } $depth--; continue; }
                if (is_array($tok) && ($tok[0] === T_CURLY_OPEN || $tok[0] === T_DOLLAR_OPEN_CURLY_BRACES)) { $depth++; continue; }
                if ($depth !== 0) { continue; }
                if (is_array($tok) && $tok[0] === T_DOUBLE_ARROW) { $inCondition = false; continue; }
                if ($x === ',' && ! $inCondition) { $inCondition = true; continue; }
                if ($inCondition && is_array($tok) && $tok[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $prev = $t[$j - 1]; $k = $j - 1; while (is_array($t[$k]) && $t[$k][0] === T_WHITESPACE) { $k--; } $prev = $t[$k];
                    $k2 = $j + 1; while (is_array($t[$k2]) && $t[$k2][0] === T_WHITESPACE) { $k2++; } $next = $t[$k2];
                    $alone = ($prev === ',' || $prev === '{' || (is_array($prev) && $prev[0] === T_COMMENT) || (is_array($prev) && $prev[0] === T_DOC_COMMENT)) && ($next === ',' || (is_array($next) && $next[0] === T_DOUBLE_ARROW));
                    if (! $alone) { continue; }
                    if (isset($seen[$tok[1]])) { $found[] = basename($file) . ':' . $tok[2] . ' ' . $tok[1] . ' (zuerst Zeile ' . $seen[$tok[1]] . ', match ab Zeile ' . $line . ')'; }
                    else { $seen[$tok[1]] = $tok[2]; }
                }
            }
        }
        return $found;
    }
}
