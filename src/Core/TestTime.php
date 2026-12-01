<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * D-1624: what a recalculation does with a completion's test time — set it when the boards pass, clear it when they go
 * back into test (D-1611: the price as it was before the test).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1624
 */
final class TestTime
{
    private function __construct(public readonly ?float $seconds)
    {
    }

    /** The test time per board, in minutes as the production gives it. */
    public static function perBoard(float $minutes): self
    {
        if ($minutes < 0.0) {
            throw StockError::notAQuantity((string) $minutes);
        }

        return new self($minutes * 60.0);
    }

    public static function cleared(): self
    {
        return new self(null);
    }
}
