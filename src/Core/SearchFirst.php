<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Load time 28.12. (Bestandsliste 5.7 s): the material list read the whole book for every material before a search narrowed it
 * to a handful of rows. With a search, the materials that can match are found first from what costs no book — number, name,
 * group, other names, Bauform — and from the places whose path matches; only those are read and drawn. The list's own search
 * then narrows exactly as before, so this is a superset, never a narrower answer. That holds only for words these texts can
 * hold: a word that is a number may stand in a quantity or a value, so the caller reads the whole list for it (Prüftor 28.12.).
 *
 * As the list's search ({@see \Taxmod\Core\Listing\ListView::holdsEveryWord()}): every word must stand in some text of the
 * row. A word counts for a material when one of its own texts holds it, or when it lies at a place whose path holds it.
 */
final class SearchFirst
{
    /**
     * @param list<string>               $words   the search split as the list splits it, none empty
     * @param array<int, list<string>>   $texts   material → its texts that cost no book read
     * @param array<int, string>         $places  place → its path
     * @param callable(list<int>): list<int> $thingsAt the materials lying (or having lain) at these places
     * @param callable(string, string): bool $matches  the list's matching rule (text, word)
     * @param array<int, int>            $parentOf variant → its parent (D-1479), so a parent row keeps its variants and back
     * @return list<int> the materials that can match, ascending
     */
    public static function candidates(array $words, array $texts, array $places, callable $thingsAt, callable $matches, array $parentOf = []): array
    {
        $kept = null;

        foreach ($words as $word) {
            $hits = [];

            foreach ($texts as $thing => $own) {
                foreach ($own as $text) {
                    if ($matches($text, $word)) {
                        $hits[$thing] = true;
                        break;
                    }
                }
            }

            $at = array_keys(array_filter($places, static fn (string $path): bool => $matches($path, $word)));

            foreach ($at === [] ? [] : $thingsAt($at) as $thing) {
                $hits[(int) $thing] = true;
            }

            $kept = $kept === null ? $hits : array_intersect_key($kept, $hits);
        }

        $kept ??= array_fill_keys(array_keys($texts), true);

        // D-1479: a parent and its variants are one unit of the list — the parent's row sums its variants' stock.
        foreach ($parentOf as $variant => $parent) {
            if (isset($kept[$variant]) || isset($kept[$parent])) {
                $kept[$variant] = true;
                $kept[$parent]  = true;
            }
        }

        $out = array_map('intval', array_keys($kept));
        sort($out);

        return $out;
    }
}
