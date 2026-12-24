<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The one reader and writer of the quantities the Lager calculates with, once «Menge» holds a unit value (D-1656).
 *
 * ```mermaid
 * flowchart LR
 *   T["table read: quantity = part id"] --> P["parts: number · prefix · unit"]
 *   P --> N["number in the material's Lager unit"]
 *   N --> C["every sum, ledger, storno"]
 *   B["booking: number"] --> W["part: number + Lager unit of the material, else Stück"]
 * ```
 *
 * ⚠️ *The Lager counts each material in its Lager unit with its prefix (D-1019): 500 for 500 ml. A part the Lager wrote carries
 * that same prefix, so its number is read as it stands. A part with another prefix (typed in a form) is folded into the material's
 * prefix by the two factors. The unit itself is not converted: the material decides it.*
 *
 * ⚠️ *Before the model act a field still holds plain numbers; they are read as before, so the release can go first.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1656 (wp-taxonomy-modeler)
 */
final class QuantityParts
{
    /** The fields that hold a quantity the Lager calculates with. */
    public const KEYS = ['line_quantity', 'set_content_quantity', 'calc_scrap_quantity', 'purchase_quantity', 'position_count', 'source_price_quantity', 'sub_line_count'];

    /**
     * @param array<int, true>                                                          $amountFields the quantity fields that hold unit values
     * @param \Closure(int): array{unit: int, prefix: int}                              $unitOfThing  the Lager unit of a material, 0 where none
     * @param (\Closure(int): ?int)|null                                                $thingOfLot   the material of a stored lot
     */
    public function __construct(
        private readonly array $amountFields,
        private readonly int $numberField,
        private readonly int $unitField,
        private readonly int $prefixField,
        private readonly int $piece,
        private readonly \Closure $unitOfThing,
        private readonly ?\Closure $thingOfLot = null,
    ) {
    }

    /** Plain numbers throughout: a modeller before D-1656, or the act not yet run. */
    public static function plain(): self
    {
        return new self([], 0, 0, 0, 0, static fn (int $thing): array => ['unit' => 0, 'prefix' => 0]);
    }

    public function isAmount(int $field): bool
    {
        return isset($this->amountFields[$field]);
    }

    /**
     * What a booking writes into a quantity field: the number itself into a plain field, the field's one part into a unit-value field —
     * the same number with the material's Lager unit and prefix, «Stück» where the material names none (Stefan 02.12.).
     *
     * @return string|array<string, array<string, string>>
     */
    public function written(int $field, string $number, ?int $thing, ?int $lot = null): string|array
    {
        if (! $this->isAmount($field)) {
            return $number;
        }

        if ($thing === null && $lot !== null && $this->thingOfLot !== null) {
            $thing = ($this->thingOfLot)($lot);
        }

        $unit = $thing === null ? ['unit' => 0, 'prefix' => 0] : ($this->unitOfThing)($thing);
        $part = [(string) $this->numberField => $number, (string) $this->unitField => (string) ($unit['unit'] > 0 ? $unit['unit'] : $this->piece)];

        // A default prefix of the unit value is cleared where the material names none, so the number is read as written.
        if ($this->prefixField > 0) {
            $part[(string) $this->prefixField] = $unit['unit'] > 0 && $unit['prefix'] > 0 ? (string) $unit['prefix'] : '';
        }

        // Live 04.12.: a new record already holds its one quantity part, filled with the unit value's default (D-541) — «0» writes
        // into that part, and into a new one where none is held; a named key is refused beside a held part with values.
        return ['0' => $part];
    }

    /**
     * D-1667: what a change writes into a quantity a record already holds — the number itself into a plain field; into a unit-value
     * field the part the record holds (key «0») gets the new number and keeps its unit and prefix, as a price does (D-964).
     *
     * @return string|array<string, array<string, string>>
     */
    public function rewritten(int $field, string $number): string|array
    {
        return $this->isAmount($field) ? ['0' => [(string) $this->numberField => $number]] : $number;
    }

    /**
     * The number typed into a quantity control: as typed in a plain field; the number of the part in a unit-value control
     * (part key → inner field → characters). The unit stays the material's (D-1019) — what the control offers beside it is shown,
     * not booked.
     *
     * @param mixed $typed as the modeller reads a control back; `mixed`: a string or a part
     */
    public function typedNumber(mixed $typed): string
    {
        if (! is_array($typed)) {
            return is_scalar($typed) ? (string) $typed : '';
        }

        foreach ($typed as $part) {
            if (is_array($part) && isset($part[$this->numberField]) && is_scalar($part[$this->numberField])) {
                return (string) $part[$this->numberField];
            }
        }

        return '';
    }

    /**
     * The part ids a table holds in its quantity fields.
     *
     * @param list<int> $fields
     * @return list<int>
     */
    public function partsIn(Table $table, array $fields): array
    {
        $parts = [];

        foreach ($table->ids() as $record) {
            foreach ($fields as $field) {
                if ($this->isAmount($field)) {
                    foreach ($table->all($record, $field) as $value) {
                        $parts[(int) $value] = true;
                    }
                }
            }
        }

        return array_keys($parts);
    }

    /**
     * The table with each quantity part replaced by its number in the material's Lager unit.
     *
     * @param list<int>                                                                $fields
     * @param array<int, array{number: string, prefix: int, unit: int}>                 $parts      part → what it holds
     * @param \Closure(int, int): ?int                                                 $thingOf    record, field → its material, asked only for a part with a prefix
     * @param \Closure(list<int>): array<int, float>                                   $factorsOf  prefix → factor
     */
    public function folded(Table $table, array $fields, array $parts, \Closure $thingOf, \Closure $factorsOf): Table
    {
        $rows = [];

        foreach ($table->ids() as $record) {
            $values = $table->valuesOf($record);

            foreach ($fields as $field) {
                if (! $this->isAmount($field) || ! isset($values[$field])) {
                    continue;
                }

                $values[$field] = array_map(function (string $value) use ($parts, $record, $field, $thingOf, $factorsOf): string {
                    $part = $parts[(int) $value] ?? null;

                    if ($part === null) {
                        // A part without one number: nothing counted, never its id as a count.
                        return '';
                    }

                    if ($part['prefix'] === 0) {
                        return $part['number'];
                    }

                    $thing = $thingOf($record, $field);
                    $lager = $thing === null ? 0 : ($this->unitOfThing)($thing)['prefix'];

                    if ($lager === $part['prefix']) {
                        return $part['number'];
                    }

                    $factors = $factorsOf(array_values(array_filter([$part['prefix'], $lager])));

                    return self::text((float) $part['number'] * ($factors[$part['prefix']] ?? 1.0) / ($lager === 0 ? 1.0 : ($factors[$lager] ?? 1.0)));
                }, $values[$field]);
            }

            $rows[$record] = $values;
        }

        return new Table($rows);
    }

    /** A number as the model stores it: no exponent, no trailing zeros. */
    public static function text(float $number): string
    {
        $text = number_format($number, 10, '.', '');

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }
}
