<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * A purchase received as a set (D-1381): what the set holds, one row per material with its quantity, each row an existing
 * material or a new one. The purchase's thing is the set head; the rows become its sub-lots.
 *
 * `$sets` is how many sets came (Stefan 22.12.: a purchase of «55 Stück» booked 55 sets — the purchase counts pieces, the set
 * form says how many sets they are); null takes the purchase's count.
 *
 * `$writeWanted` keeps the rows as the head's «Set-Inhalt» (per set), replacing `$oldWanted`, the parts it held so far, on
 * `$lagerRecord`, the head's Lager record (null: none yet, created with it).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1381, D-1681
 */
final class SetReceipt
{
    /**
     * @param list<SplitRow> $rows
     * @param list<int>      $oldWanted
     */
    public function __construct(
        public readonly array $rows,
        public readonly bool $writeWanted,
        public readonly ?int $lagerRecord = null,
        public readonly array $oldWanted = [],
        public readonly ?string $sets = null,
    ) {
        if ($rows === []) {
            throw StockError::setWithoutContent();
        }
    }

    /** The same set, said to be `$sets` sets (a positive number as text). */
    public function sets(string $sets): self
    {
        return new self($this->rows, $this->writeWanted, $this->lagerRecord, $this->oldWanted, Quantity::positive($sets));
    }

    /** The same set, told where its head keeps its content. */
    public function on(?int $lagerRecord, array $oldWanted): self
    {
        return new self($this->rows, $this->writeWanted, $lagerRecord, $oldWanted, $this->sets);
    }

    /** Stefan 03.12.: «Anzahl Teile durch Gesamtpreis» — every piece of the set is worth the same share. */
    public static function piecePrice(float $total, float $pieces): float
    {
        return $pieces > 0.0 ? $total / $pieces : 0.0;
    }
}
