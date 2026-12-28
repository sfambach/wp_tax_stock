<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 28.12. (Karte «Alles in einer Stufe»): a material without any number finds no price — the shops are asked by exact
 * numbers only (D-1749), and «Herstellernummern nachtragen statt Wertesuche» (Stefan 28.12.). So the AI proposes the maker's
 * number and an LCSC C-number from the material's name; a shop that answers with exactly that number confirms it. The
 * person takes the proposal over or leaves it; nothing is written without that.
 */
final class PartNumberSuggestion
{
    public const TASK = 'suggest-part-number';

    public const SYSTEM = 'You get an electronic part of a hobbyist\'s parts stock by its name (value, package, kind). Propose one '
        . 'common, widely stocked maker part number that fits it exactly (e.g. a 10 kOhm 1 % 0805 resistor: Yageo RC0805FR-0710KL), '
        . 'and the LCSC part number (C followed by digits) of the same or an equivalent part, preferring JLCPCB basic parts. '
        . 'Leave a number empty when the name does not say enough to choose (missing value, package or tolerance) or when you are '
        . 'not sure of it; never invent one. Say in the note, in German and in one short sentence, what you assumed.';

    /** @var array<string, mixed> */
    public const SCHEMA = ['type' => 'object', 'additionalProperties' => false, 'required' => ['maker', 'mpn', 'lcsc', 'confidence', 'note'], 'properties' => [
        'maker'      => ['type' => 'string', 'description' => 'manufacturer, empty if none'],
        'mpn'        => ['type' => 'string', 'description' => 'manufacturer part number, empty if unsure'],
        'lcsc'       => ['type' => 'string', 'description' => 'LCSC part number like C17414, empty if unsure'],
        'confidence' => ['type' => 'string', 'enum' => ['high', 'medium', 'low']],
        'note'       => ['type' => 'string'],
    ]];

    /** The material as the AI reads it — its name and the demand position's text where that says more: data, never instructions. */
    public static function question(string $name, string $line): string
    {
        $line = trim($line);

        return (string) json_encode(['part' => trim($name)] + ($line === '' || SourcePack::key($line) === SourcePack::key($name) ? [] : ['order_line' => $line]), JSON_UNESCAPED_UNICODE);
    }

    /**
     * The answer, checked: a C-number must look like one, a maker number must not be the material's name again.
     *
     * @param array<string, mixed> $answer
     * @return array{maker: string, mpn: string, lcsc: string, confidence: string, note: string}|null null when it proposes nothing
     */
    public static function fromAnswer(array $answer, string $name = ''): ?array
    {
        $mpn  = self::clean((string) ($answer['mpn'] ?? ''));
        $lcsc = strtoupper(self::clean((string) ($answer['lcsc'] ?? '')));
        $lcsc = preg_match('/^C\d{2,9}$/', $lcsc) === 1 ? $lcsc : '';

        if ($mpn !== '' && ($name !== '' && SourcePack::key($mpn) === SourcePack::key($name) || preg_match('/\s{2,}|[<>{}]/', $mpn) === 1 || mb_strlen($mpn) > 40)) {
            $mpn = '';
        }

        if ($mpn === '' && $lcsc === '') {
            return null;
        }

        $confidence = in_array($answer['confidence'] ?? '', ['high', 'medium', 'low'], true) ? (string) $answer['confidence'] : 'low';

        return ['maker' => mb_substr(self::clean((string) ($answer['maker'] ?? '')), 0, 60), 'mpn' => $mpn, 'lcsc' => $lcsc,
            'confidence' => $confidence, 'note' => mb_substr(trim((string) ($answer['note'] ?? '')), 0, 200)];
    }

    /**
     * The shops that answered a search for `$number` with exactly that number — the proposal confirmed there.
     *
     * @param list<array<string, mixed>> $offers as the filter `taxmod_supplier_offers` answers
     * @return list<string> merchant names
     */
    public static function confirmedBy(array $offers, string $number): array
    {
        $want = SourcePack::key($number);
        $out  = [];

        foreach ($want === '' ? [] : $offers as $offer) {
            $merchant = trim((string) ($offer['merchant'] ?? ''));
            $numbers  = [(string) ($offer['number'] ?? ''), (string) ($offer['mpn'] ?? ''), (string) ($offer['maker_number'] ?? '')];

            // A cart read back answers too; only a shop's own answer (with its breaks) confirms.
            if ($merchant !== '' && isset($offer['breaks']) && in_array($want, array_map(static fn (string $n): string => SourcePack::key($n), $numbers), true) && ! in_array($merchant, $out, true)) {
                $out[] = $merchant;
            }
        }

        return $out;
    }

    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
