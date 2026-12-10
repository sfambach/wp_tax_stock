<?php declare(strict_types=1);

namespace TaxmodStock\Core;

use Taxmod\Core\Renderer\DecimalText;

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
    public const NOT_WHOLE_UNITS = 'not_whole_units';

    /**
     * @param string $missing why nothing is converted; '' when the factor comes from the source
     * @param int    $unit    with NOT_WHOLE_UNITS: the pieces of the material's bought unit the content does not fill whole
     */
    private function __construct(public readonly int $factor, public readonly string $missing, public readonly int $unit = 0)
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

        if (trim($match[0]->content) === '') {
            return new self(1, self::NO_CONTENT);
        }

        $content = DecimalText::typed($match[0]->content);

        // ⚠️ INFERRED: the purchase counts whole units, so a content that is no whole number (0.5 m) is not converted but shown.
        if ($content === null || (float) $content < 1 || abs((float) $content - round((float) $content)) > 1e-9) {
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
        // Stefan 10.12.: a lot may carry the mark of a new source as a line of its own ({@see self::sourceNote()}).
        return preg_match('/^D-1646: (\d+) × (\d+)$/um', trim($note), $m) === 1 && (int) $m[1] > 0 && (int) $m[2] > 1 ? [(int) $m[1], (int) $m[2]] : null;
    }

    /**
     * Stefan 10.12., Prüftor (D-1611): the receipt's own lot says which «Bezugsquelle» this receipt created, so its Storno takes
     * back that one and no source that stood before. A mark, read back by {@see self::sourcesFromNote()}.
     */
    public static function sourceNote(int $part): string
    {
        return sprintf('Bezugsquelle neu: #%d', $part);
    }

    /** @return list<int> the source parts the lot's receipt created */
    public static function sourcesFromNote(string $note): array
    {
        preg_match_all('/^Bezugsquelle neu: #(\d+)$/um', $note, $m);

        return array_values(array_unique(array_filter(array_map('intval', $m[1]))));
    }

    /** The lot's note with one more mark on a line of its own. */
    public static function withMark(string $note, string $mark): string
    {
        return trim($note) === '' ? $mark : rtrim($note) . "\n" . $mark;
    }

    /**
     * D-1646 counts the source's content in the base unit; for a material bought in units of several pieces (a strip of 40 pins,
     * D-1596) a content that is no whole number of such units cannot be what one pack holds (Prüftor-Befund #15: «10» at a 1×40
     * strip booked 12 strips as 120 pins). Then nothing is converted by the source and the row says why — the receipt counts whole units.
     * ⚠️ INFERRED for the Prüftor: D-1646 does not say what a content means that splits a strip.
     */
    public function inWholes(int $unit): self
    {
        return $unit > 1 && $this->converts() && $this->factor % $unit !== 0 ? new self(1, self::NOT_WHOLE_UNITS, $unit) : $this;
    }

    public function converts(): bool
    {
        return $this->factor > 1;
    }

    public static function key(string $number): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $number)));
    }
}
