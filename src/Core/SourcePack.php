<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * D-1646 (closes D-1019): how many pieces one bought unit of a purchase is — the «Packungsinhalt» of the one source of its
 * material whose firm is the order's shop and whose number is the purchase's article number (the pairing D-1071 creates a
 * source with). Without exactly one such source, or without a whole content, nothing is converted and the receipt says why.
 * A converting receipt marks its lot ({@see self::note()}), and only such a mark lets the reversal count the purchase in packs again.
 *
 * ```mermaid
 * flowchart LR
 *   K["Kauf: Händler + Artikelnummer"] --> Q{"Bezugsquellen des Materials"}
 *   Q -->|"genau eine, Inhalt n"| U["Anzahl × n Stück"]
 *   Q -->|"keine · mehrere · Inhalt leer"| H["Faktor 1 + Hinweis"]
 * ```
 */
final class SourcePack
{
    public const NO_SOURCE       = 'no_source';
    public const SEVERAL_SOURCES = 'several_sources';
    public const NO_CONTENT      = 'no_content';
    public const NOT_WHOLE       = 'not_whole';

    /** @param string $missing why nothing is converted; '' when the factor comes from the source */
    private function __construct(public readonly int $factor, public readonly string $missing)
    {
    }

    /** A model without «Packungsinhalt» at its sources: nothing to convert, nothing to say. */
    public static function none(): self
    {
        return new self(1, '');
    }

    /** @param list<SourceRow> $sources the sources of the purchase's material */
    public static function find(array $sources, ?int $firm, string $number): self
    {
        $key = self::key($number);

        if ($firm === null || $key === '') {
            return new self(1, self::NO_SOURCE);
        }

        $match = array_values(array_filter($sources, static fn (SourceRow $row): bool => $row->firm === $firm && self::key($row->number) === $key));

        if ($match === []) {
            return new self(1, self::NO_SOURCE);
        }

        if (count($match) > 1) {
            return new self(1, self::SEVERAL_SOURCES);
        }

        $content = trim(str_replace(',', '.', $match[0]->content));

        if ($content === '') {
            return new self(1, self::NO_CONTENT);
        }

        // ⚠️ INFERRED: the purchase counts whole units, so a content that is no whole number (0.5 m) is not converted but shown.
        if (! is_numeric($content) || (float) $content < 1 || abs((float) $content - round((float) $content)) > 1e-9) {
            return new self(1, self::NOT_WHOLE);
        }

        return new self((int) round((float) $content), '');
    }

    /**
     * D-1611, Prüftor 02.12.: the receipt's own lot says that this receipt converted and from how many packs — the proof its
     * reversal needs. A mark, not a sentence: no words to translate (AR-2), read back by {@see self::fromNote()}.
     */
    public static function note(int $packs, int $factor): string
    {
        return sprintf('D-1646: %d × %d', $packs, $factor);
    }

    /** @return array{0: int, 1: int}|null packs and content as the receipt wrote them; null where the lot says nothing of it */
    public static function fromNote(string $note): ?array
    {
        return preg_match('/^D-1646: (\d+) × (\d+)$/u', trim($note), $m) === 1 && (int) $m[1] > 0 && (int) $m[2] > 1 ? [(int) $m[1], (int) $m[2]] : null;
    }

    public function converts(): bool
    {
        return $this->factor > 1;
    }

    private static function key(string $number): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $number)));
    }
}
