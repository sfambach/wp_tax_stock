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
    public const FROM_DEMAND     = 'from_demand';
    public const IN_PIECES       = 'in_pieces';
    public const TYPED_PIECES    = 'typed_pieces';

    /**
     * @param string $missing why nothing is converted; '' when the factor comes from the source
     * @param int    $unit    with NOT_WHOLE_UNITS: the pieces of the material's bought unit the content does not fill whole
     */
    private function __construct(public readonly int $factor, public readonly string $missing, public readonly int $unit = 0, public readonly bool $fromText = false)
    {
    }

    /**
     * Stefan 10.12. «menge nicht richtig erkannt» («Pin Header 40 pin x 10 Stück» booked as 1): where no source says the pack
     * content, the purchase's own words do — «10 Stück», «10 pcs», «10er Pack», «Packung mit 10», «5 x 10 Stück». Shown on the
     * row, so it is never guessed silently; with several different counts in the text nothing is taken.
     *
     * Stefan 22.12. («10 mal 10, das wären 100, aber das ist einmal 10»): a purchase whose own words say «1 × 10 Stück» and that
     * holds 10 is counted in pieces already — the import wrote packs × content — and is not converted again.
     *
     * @param int   $unit   the pieces of the material's bought unit (a «Stück» of the text is one such unit)
     * @param float $bought the purchase's «Anzahl»; 0 where it is not known
     */
    public function orFromText(string $text, int $unit = 1, float $bought = 0.0): self
    {
        if (! in_array($this->missing, [self::NO_SOURCE, self::NO_CONTENT], true)) {
            return $this;
        }

        if ($bought > 1.0 && self::namesPiecesOf($text, $bought)) {
            return new self(1, self::IN_PIECES);
        }

        $count = self::countInText($text);

        return $count === null ? $this : new self($count * max(1, $unit), '', 0, true);
    }

    /**
     * The text with umlauts as one character: shops (Amazon 01.01.2027) send «Stu\u{0308}ck» — «u» plus a combining diaeresis —
     * which no «Stück» matches. Without the intl extension the German umlauts are composed by hand.
     */
    public static function composed(string $text): string
    {
        if (class_exists(\Normalizer::class)) {
            $done = \Normalizer::normalize($text, \Normalizer::FORM_C);

            if (is_string($done)) {
                return $done;
            }
        }

        return str_replace(["a\u{0308}", "o\u{0308}", "u\u{0308}", "A\u{0308}", "O\u{0308}", "U\u{0308}"], ['ä', 'ö', 'ü', 'Ä', 'Ö', 'Ü'], $text);
    }

    /** Whether the text names packs × content («1 × 10 Stück») whose product is what the purchase holds. */
    private static function namesPiecesOf(string $text, float $bought): bool
    {
        $text = mb_strtolower(str_replace("\u{00A0}", ' ', self::composed($text)));

        if (preg_match_all('/(?<![\p{L}\d])(?<!\d[.,])(\d{1,4})\s*[x×*]\s*(\d{1,5})\s*' . self::PIECE . '/u', $text, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                if (abs((int) $hit[1] * (int) $hit[2] - $bought) < 1e-7) {
                    return true;
                }
            }
        }

        return false;
    }

    private const PIECE = '(?:stück|stueck|stk\.?|st\.|pcs?\.?|pieces?|er[\s-]*(?:packung|pack|set|beutel))(?!\p{L})';

    /** The one count of pieces the text names, more than one; null where it names none or several different ones. */
    public static function countInText(string $text): ?int
    {
        $text   = mb_strtolower(str_replace("\u{00A0}", ' ', self::composed($text)));
        $piece  = self::PIECE;
        $counts = [];

        // Stefan 22.12. («11 Typen x 5 Stück, insgesamt 55 Stück», «5 Farben x 20 Stück = 100 Stück»): the total named as such is the pack.
        if (preg_match_all('/(?:insgesamt|gesamt|total|=)\s*(\d{1,5})\s*-?\s*' . $piece . '/u', $text, $m) > 0 && count(array_unique($m[1])) === 1 && (int) $m[1][0] > 1) {
            return (int) $m[1][0];
        }

        // «10x stk Buchsenleiste»: ten pieces, the «x» between number and word.
        $text = (string) preg_replace('/(?<![\d])(?<!\d[.,])(\d{1,5})\s*[x×]\s*(?=' . $piece . ')/u', '$1 ', $text);

        // «5 x 10 Stück»: five packs of ten; «M3 x 10 Stück» is a size and ten pieces (01.01.2027).
        $text = (string) preg_replace_callback('/(?<![\p{L}\d])(?<!\d[.,])(\d{1,4})\s*[x×*]\s*(\d{1,5})\s*' . $piece . '/u', static function (array $m) use (&$counts): string {
            $counts[] = (int) $m[1] * (int) $m[2];

            return ' ';
        }, $text);

        // A range like «1-10pcs» (a choice at AliExpress) names no count; «2,5 Stück» is no count either, «Lampe,10 Stück» is (e2e 10.12.).
        if (preg_match_all('/(?<![\d\-–])(?<!\d[.,])(\d{1,5})\s*-?\s*' . $piece . '/u', $text, $m, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($m[1] as [$number, $at]) {
                if (preg_match('/\d\s*[-–]\s*$/u', substr($text, max(0, $at - 6), min(6, $at))) !== 1) {
                    $counts[] = (int) $number;
                }
            }
        }

        if (preg_match_all('/(?:packung|pack|set|beutel|lot)\s+(?:mit|of|von|à)\s+(\d{1,5})(?![\d.,])/u', $text, $m) > 0) {
            array_push($counts, ...array_map('intval', $m[1]));
        }

        $counts = array_values(array_unique(array_filter($counts, static fn (int $n): bool => $n > 1)));

        return count($counts) === 1 ? $counts[0] : null;
    }

    /**
     * Stefan 11.12. (E8): a position that came from a demand counts in pieces — «bedarf ist ja schon 2 stück»; a pack of 10 is
     * ordered as 10, not as 1. Nothing is converted, and the row says why.
     */
    public static function fromDemand(): self
    {
        return new self(1, self::FROM_DEMAND);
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
        return preg_match('/^D-1646: (\d+) × (\d+)$/u', trim($note), $m) === 1 && (int) $m[1] > 0 && (int) $m[2] > 1 ? [(int) $m[1], (int) $m[2]] : null;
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

    /**
     * Stefan 22.12. («schöner wäre, wenn die richtige Menge da erscheinen würde»): the pieces the receipt row shows for what the
     * purchase holds — packs × content where it converts, else the quantity as it is.
     */
    public function drawn(float $bought): float
    {
        return $this->converts() ? $bought * $this->factor : $bought;
    }

    /**
     * Whether the quantity typed in the row is the one it was drawn with: then the receipt converts by the pack. Any other number
     * is pieces, even one equal to the packs the purchase holds.
     */
    public function isDrawn(string $typed, float $bought): bool
    {
        $number = DecimalText::typed(trim($typed));

        return $number !== null && abs((float) $number - $this->drawn($bought)) < 0.0000001;
    }

    /**
     * Schlusslauf 1.0 (3a): the mark a receipt save leaves in the purchase's «Beschreibung» when it wrote pieces that are no whole
     * packs — from then on the purchase counts pieces and no pack converts it again. A mark, not a sentence (AR-2), like {@see self::note()}.
     */
    public const PIECES_MARK = 'D-1646: Stück';

    public static function markedInPieces(string $text): bool
    {
        return str_contains($text, self::PIECES_MARK);
    }

    public static function inPieces(): self
    {
        return new self(1, self::IN_PIECES);
    }

    /** Stefan 22.12.: pieces typed over the shown ones replace the pack — the row's number is what goes in. */
    public static function typedPieces(): self
    {
        return new self(1, self::TYPED_PIECES);
    }

    public static function key(string $number): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $number)));
    }
}
