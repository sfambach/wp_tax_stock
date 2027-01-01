<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stage 2.0 item B2 (provisional, recommendation 23.12. «nur als Hinweis, keine Sperre»): one building block that weighs an
 * order item against plain rules and says what looks wrong — it never blocks, never changes anything, never assigns.
 *
 * ```mermaid
 * flowchart LR
 *   F["facts of an order item: text, form, key values, pack, dates"] --> R{"rules (data)"}
 *   R -->|limit| L["key value above the most the form carries"]
 *   R -->|text_factor| T["text names the value × 1000"]
 *   R -->|pack| P["text names pieces, no pack known"]
 *   R -->|dates| D["arrived before ordered / in the future"]
 *   L & T & P & D --> H["hints beside the row"]
 * ```
 *
 * The rules are data ({@see self::DEFAULT_RULES}, a filter can replace them); a rule names a form by a word its «Bauform» holds
 * and a key value by the symbol of its base unit, never a field or node id. Key values come in their base unit (F, V), as the
 * modeller folds them (D-1540). The three cases of 23.12. stay where they are: price per pack (D-1646), set quantity, an order
 * item entered twice.
 */
final class Plausibility
{
    public const LIMIT       = 'limit';
    public const TEXT_FACTOR = 'text_factor';
    public const PACK        = 'pack';
    public const DATES       = 'dates';

    /**
     * ⚠️ *ASSUMPTION (B2, provisional, open question to Stefan): the limits of P7 (23.12.) — ceramic SMD above 47 µF in 1206 or
     * 22 µF in 0805, above 10 µF in 0603, above 50 V in 0402. A tantalum or an electrolytic of that size has no such form word.*
     *
     * @var list<array<string, mixed>>
     */
    public const DEFAULT_RULES = [
        ['kind' => self::LIMIT, 'form' => '1206', 'symbol' => 'F', 'max' => 47e-6],
        ['kind' => self::LIMIT, 'form' => '0805', 'symbol' => 'F', 'max' => 22e-6],
        ['kind' => self::LIMIT, 'form' => '0603', 'symbol' => 'F', 'max' => 10e-6],
        ['kind' => self::LIMIT, 'form' => '0402', 'symbol' => 'V', 'max' => 50.0],
        ['kind' => self::TEXT_FACTOR, 'symbol' => 'F'],
        ['kind' => self::PACK, 'min' => 2],
        ['kind' => self::DATES],
    ];

    /** The prefixes a text may put before a symbol. */
    private const PREFIXES = ['p' => 1e-12, 'n' => 1e-9, 'u' => 1e-6, 'µ' => 1e-6, 'μ' => 1e-6, 'm' => 1e-3, '' => 1.0, 'k' => 1e3, 'M' => 1e6, 'G' => 1e9];

    /** Two numbers meet when they lie within this share of each other — 100 nF and 0,1 µF are one value. */
    private const SAME = 0.01;

    /**
     * @param array<int, array{text?: string, form?: string, values?: list<array{base: float, symbol: string}>, quantity?: float, pack?: int, ordered?: ?string, arrived?: ?string}> $facts
     *        order item → what is known of it; `quantity` is the count bought, `pack` the content the receipt multiplies it by (1 when none)
     * @param list<array<string, mixed>> $rules
     * @return array<int, list<array{kind: string, form?: string, symbol?: string, max?: float, value?: float, text?: float, pieces?: int, ordered?: string, arrived?: string, today?: string}>>
     *         order item → its hints, in the order of the rules; an order item without any is absent
     */
    public static function hints(array $facts, array $rules, string $today): array
    {
        $out = [];

        foreach ($facts as $id => $fact) {
            $found = [];

            foreach ($rules as $rule) {
                array_push($found, ...match ($rule['kind'] ?? '') {
                    self::LIMIT       => self::limit($fact, $rule),
                    self::TEXT_FACTOR => self::textFactor($fact, (string) ($rule['symbol'] ?? '')),
                    self::PACK        => self::pack($fact, max(2, (int) ($rule['min'] ?? 2))),
                    self::DATES       => self::dates($fact, substr($today, 0, 10)),
                    default           => [],
                });
            }

            if ($found !== []) {
                $out[$id] = $found;
            }
        }

        return $out;
    }

    /**
     * The numbers a text gives in this symbol, in its base unit — «100nF», «0,1 µF», «4.7uF» for F.
     *
     * @return list<float>
     */
    public static function textValues(string $text, string $symbol): array
    {
        if ($symbol === '' || preg_match_all('/(?<![\p{L}\p{N}.,])(\d+(?:[.,]\d+)?)\s?([pnuµμmkMG]?)' . preg_quote($symbol, '/') . '(?![\p{L}])/u', $text, $m, PREG_SET_ORDER) === 0) {
            return [];
        }

        return array_map(static fn (array $hit): float => (float) \Taxmod\Core\Renderer\DecimalText::typed($hit[1]) * self::PREFIXES[$hit[2]], $m);
    }

    /**
     * The pieces a text names for one order item — «100 Stück», «x100», «100pcs», «100 St.»; 0 when it names none or several.
     * A count named with a piece word wins and is read as the goods receipt reads it ({@see SourcePack::countInText()}, «2x 50
     * Stück» = 100). Only without one does a bare «x100» count — never as part of a size: «3,5 x 20 mm», «10 x 20 cm» and
     * «M3 x 10» name no pieces (Stefan 01.01.2027, SPAX «3,5 x 20 mm, 360 Stu\u{0308}ck» from Amazon read as 20).
     */
    public static function textPieces(string $text): int
    {
        $text  = SourcePack::composed($text);
        $named = SourcePack::countInText($text);

        if ($named !== null) {
            return $named;
        }

        if (preg_match('/(?<![\p{L}\p{N}])\d{1,6}\s?(?:Stück|Stk\.?|St\.|pcs|pc|pieces|Pcs|PCS)(?![\p{L}])/u', $text) === 1) {
            return 0;
        }

        preg_match_all('/(?<![\p{L}\p{N}])[x×]\s?(\d{1,6})(?!\s?[x×\d.,])(?!\s?' . self::SIZE_UNIT . ')/u', $text, $m, PREG_OFFSET_CAPTURE);
        $numbers = [];

        foreach ($m[0] as $i => [, $at]) {
            // «3,5 x 20», «10 x 20», «M3 x 10»: a plain number or thread before the «x» makes it a size; «1N4148 x50» is a count.
            if (preg_match('/(?<![\p{L}\p{N}.,])M?\d+(?:[.,]\d+)?\s?$/u', substr($text, 0, $at)) !== 1) {
                $numbers[] = (int) $m[1][$i][0];
            }
        }

        $numbers = array_values(array_unique($numbers));

        return count($numbers) === 1 ? $numbers[0] : 0;
    }

    /** Units of a size or an amount: a number followed by one is a measure, never a count of pieces. */
    private const SIZE_UNIT = '(?:mm|cm|dm|km|µm|μm|nm|m|in|inch|zoll|mil|ft|["″\'′]|g|kg|mg|ml|l|V|mV|kV|A|mA|W|kW|Ω|ohm|Hz|kHz|MHz|F|µF|uF|nF|pF|MB|GB|KB)(?![\p{L}\p{N}])';

    /**
     * @param array<string, mixed> $fact
     * @param array<string, mixed> $rule
     * @return list<array<string, mixed>>
     */
    private static function limit(array $fact, array $rule): array
    {
        $form = (string) ($rule['form'] ?? '');

        if ($form === '' || ! self::formHolds((string) ($fact['form'] ?? ''), $form)) {
            return [];
        }

        $max = (float) ($rule['max'] ?? 0.0);
        $out = [];

        foreach ($fact['values'] ?? [] as $value) {
            if ($value['symbol'] === ($rule['symbol'] ?? '') && $max > 0.0 && $value['base'] > $max * (1.0 + self::SAME)) {
                $out[] = ['kind' => self::LIMIT, 'form' => $form, 'symbol' => $value['symbol'], 'max' => $max, 'value' => $value['base']];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $fact
     * @return list<array<string, mixed>>
     */
    private static function textFactor(array $fact, string $symbol): array
    {
        $own  = array_values(array_filter($fact['values'] ?? [], static fn (array $v): bool => $v['symbol'] === $symbol && $v['base'] > 0.0));
        $text = self::textValues((string) ($fact['text'] ?? ''), $symbol);

        if ($own === [] || $text === []) {
            return [];
        }

        foreach ($own as $value) {
            foreach ($text as $named) {
                if (self::same($value['base'], $named)) {
                    return [];
                }
            }
        }

        foreach ($own as $value) {
            foreach ($text as $named) {
                foreach ([1e3, 1e6] as $factor) {
                    if (self::same($value['base'], $named * $factor) || self::same($value['base'] * $factor, $named)) {
                        return [['kind' => self::TEXT_FACTOR, 'symbol' => $symbol, 'value' => $value['base'], 'text' => $named]];
                    }
                }
            }
        }

        return [];
    }

    /**
     * @param array<string, mixed> $fact
     * @return list<array<string, mixed>>
     */
    private static function pack(array $fact, int $min): array
    {
        $pieces = self::textPieces((string) ($fact['text'] ?? ''));

        $bought = (float) ($fact['quantity'] ?? 0.0);

        // «x 100 Stück» bought 100 times as one piece each is the case of «1 statt 1000»; bought as 100 pieces it is right.
        return $pieces >= $min && (int) ($fact['pack'] ?? 1) <= 1 && $bought > 0.0 && $bought < $pieces ? [['kind' => self::PACK, 'pieces' => $pieces, 'value' => $bought]] : [];
    }

    /**
     * @param array<string, mixed> $fact
     * @return list<array<string, mixed>>
     */
    private static function dates(array $fact, string $today): array
    {
        $ordered = self::day($fact['ordered'] ?? null);
        $arrived = self::day($fact['arrived'] ?? null);

        return match (true) {
            $arrived === null                       => [],
            $ordered !== null && $arrived < $ordered => [['kind' => self::DATES, 'ordered' => $ordered, 'arrived' => $arrived]],
            $today !== '' && $arrived > $today       => [['kind' => self::DATES, 'arrived' => $arrived, 'today' => $today]],
            default                                  => [],
        };
    }

    private static function day(mixed $date): ?string
    {
        return is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}/', $date) === 1 ? substr($date, 0, 10) : null;
    }

    /** A form word stands on its own in the form — «0805» in «SMD 0805», not in «08050». */
    private static function formHolds(string $form, string $word): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])' . preg_quote($word, '/') . '(?![\p{L}\p{N}])/u', $form) === 1;
    }

    private static function same(float $a, float $b): bool
    {
        return $a > 0.0 && $b > 0.0 && abs($a - $b) <= self::SAME * max($a, $b);
    }
}
