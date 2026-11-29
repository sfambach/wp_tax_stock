<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The chips of the material chooser (D-1590 (3)): the criteria it opens with, one per part of the wanted material's computed
 * name, each removable. A hit keeps a chip when one part of its own computed name is that chip — «1 kΩ» keeps «1 kΩ», not
 * «10 kΩ».
 *
 * ```mermaid
 * flowchart LR
 *   W["1 kΩ · ±1 % · 0603"] -->|split at the separator| C["[1 kΩ ×] [±1 % ×] [0603 ×]"]
 *   C --> H{"each chip a part of the hit's name?"}
 *   H -->|yes| K[kept]
 *   H -->|no| D[left out]
 * ```
 *
 * ⚠️ *INFERRED: the parts of the computed name stand for the parts-list row's package, value and tolerance, because the
 * position names its material and that material's name is computed from exactly those fields (D-1540). A name with one part
 * gives no chips — the search stays a text search then.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1590 (modeller)
 */
final class SearchChips
{
    /** @param \Closure(string): string $canonical the modeller's spelling rule for search, so «1k», «1 k» and «1 kΩ» meet */
    public function __construct(private readonly string $separator, private readonly \Closure $canonical)
    {
    }

    /** @return list<string> the parts of a computed name; none when it has only one */
    public function of(string $name): array
    {
        $parts = array_values(array_filter(array_map('trim', explode(trim($this->separator), $name)), static fn (string $part): bool => $part !== ''));

        return count($parts) > 1 ? $parts : [];
    }

    /** @param list<string> $chips */
    public function keeps(string $name, array $chips): bool
    {
        $own = array_map($this->canonical, array_map('trim', explode(trim($this->separator), $name)));

        foreach ($chips as $chip) {
            if (! in_array(($this->canonical)(trim($chip)), $own, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The words to look the candidates up with: every word of every chip, at most `$limit` — the exact comparison is {@see self::keeps()}.
     *
     * @param list<string> $chips
     */
    public static function words(array $chips, int $limit): string
    {
        $words = [];

        foreach ($chips as $chip) {
            foreach (preg_split('/\s+/u', trim($chip)) ?: [] as $word) {
                if (mb_strlen($word) >= 2) {
                    $words[] = $word;
                }
            }
        }

        return implode(' ', array_slice($words, 0, $limit));
    }
}
