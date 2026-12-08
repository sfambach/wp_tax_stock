<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * e2e 08.12. (Händlerwechsel): a supplier's draft is named «Händler · Titel»; once the supplier changes in its head, the name
 * follows — the supplier part is read from the order's supplier, the title stays. Only shown, nothing is written.
 */
final class OrderTitle
{
    private const SEPARATOR = ' · ';

    /** @param list<string> $firms the names of all firms, to know a supplier part at the front of a name */
    public static function of(string $label, string $merchant, array $firms): string
    {
        $label    = trim($label);
        $merchant = trim($merchant);
        $at       = mb_strpos($label, self::SEPARATOR);

        if ($merchant === '' || $at === false) {
            return $label;
        }

        $front = mb_strtolower(trim(mb_substr($label, 0, $at)));
        $known = array_map(static fn (string $f): string => mb_strtolower(trim($f)), [...$firms, $merchant]);

        return in_array($front, $known, true) ? $merchant . self::SEPARATOR . trim(mb_substr($label, $at + mb_strlen(self::SEPARATOR))) : $label;
    }
}
