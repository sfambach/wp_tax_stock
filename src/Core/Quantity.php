<?php declare(strict_types=1);

namespace TaxmodStock\Core;

use Taxmod\Core\Renderer\DecimalText;

/**
 * A quantity as typed in a form — «3», «2,5», «0.25» — turned into the decimal text the model stores. Reading the number is
 * the modeller's one place for it ({@see DecimalText::typed()}, D-1501); this class only adds what the Lager allows.
 */
final class Quantity
{
    /** A positive decimal; the sign of a movement is the booking's business, not the user's. */
    public static function positive(string $given): string
    {
        $text = DecimalText::typed($given);

        if ($text === null || (float) $text <= 0.0) {
            throw StockError::notAQuantity($given);
        }

        return $text;
    }

    /**
     * A money amount; zero is a valid price (a gift, a part from a donor). A price keeps the decimals the person wrote
     * («4,50» stays «4.50»), as it did before it was read by the modeller.
     */
    public static function amount(string $given): string
    {
        $text = DecimalText::typed($given);

        if ($text === null || (float) $text < 0.0) {
            throw StockError::notAQuantity($given);
        }

        $written = preg_match('/[.,](\d+)[\s\x{00A0}\x{202F}]*$/u', $given, $m) === 1 ? strlen($m[1]) : 0;
        $kept    = str_contains($text, '.') ? strlen($text) - strpos($text, '.') - 1 : 0;

        return $written > $kept ? number_format((float) $text, $written, '.', '') : $text;
    }
}
