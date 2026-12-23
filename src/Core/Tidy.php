<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stage 1.6 «Aufräumseite» (without AI): what in the materials asks to be tidied — the same name more than once (a double,
 * suspected), and a material missing what makes it findable (picture) or never used (no lot ever).
 * Only a list: merging or deleting stays the person's act on the material's own page.
 */
final class Tidy
{
    public const NO_PICTURE = 'no_picture';
    public const NEVER_STOCKED = 'never_stocked';

    /**
     * Materials whose names are the same apart from case, spaces and punctuation.
     *
     * @param array<int, string> $labels material → name
     * @return list<list<int>> groups of two or more, each sorted, the groups by their first name
     */
    public static function doubles(array $labels): array
    {
        $by = [];

        foreach ($labels as $thing => $label) {
            $key = self::key($label);

            if ($key !== '') {
                $by[$key][] = (int) $thing;
            }
        }

        $out = [];
        ksort($by, SORT_STRING);

        foreach ($by as $things) {
            if (count($things) > 1) {
                sort($things);
                $out[] = $things;
            }
        }

        return $out;
    }

    /**
     * @param array<int, string> $labels   material → name
     * @param array<int, int>    $pictures material → title picture (0: none)
     * @param array<int, bool>   $stocked  material → it has a lot (ever)
     * @return array<int, list<string>> material → what is missing, only materials missing something
     */
    public static function incomplete(array $labels, array $pictures, array $stocked): array
    {
        $out = [];

        foreach (array_keys($labels) as $thing) {
            $missing = [];

            if (($pictures[$thing] ?? 0) === 0) {
                $missing[] = self::NO_PICTURE;
            }

            if (! ($stocked[$thing] ?? false)) {
                $missing[] = self::NEVER_STOCKED;
            }

            if ($missing !== []) {
                $out[(int) $thing] = $missing;
            }
        }

        return $out;
    }

    public static function key(string $label): string
    {
        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($label)));
    }
}
