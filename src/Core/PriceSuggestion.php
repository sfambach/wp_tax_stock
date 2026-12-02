<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The value per piece offered for a lot without one: the plain mean over this material's lots that have a value.
 *
 * His word 2026-12-02: «dass er guckt, was sind da noch für Positionen und errechnet einen Mittelwert». A lot with no value or
 * a value of 0 is no evidence and stays out; without any evidence there is no suggestion — nothing is invented (D-1250). D-1649: unweighted, in the reference currency.
 *
 * @see docs/NewConcept/90-decision-log.md D-1649 (modeller)
 */
final class PriceSuggestion
{
    private function __construct(
        public readonly float $amount,
        /** How many lots the mean was taken over. */
        public readonly int $lots,
    ) {
    }

    /** @param array<int, float|null> $values lot id → its value per piece in the reference currency, null where none */
    public static function of(array $values): ?self
    {
        $known = array_values(array_filter($values, static fn (?float $value): bool => $value !== null && $value > 0.0));

        return $known === [] ? null : new self(array_sum($known) / count($known), count($known));
    }

    /** The amount as the model stores it: dot, at most six places, trailing zeros cut — storage text, never display. */
    public function stored(): string
    {
        $text = rtrim(rtrim(number_format($this->amount, 6, '.', ''), '0'), '.');

        return $text === '' ? '0' : $text;
    }
}
