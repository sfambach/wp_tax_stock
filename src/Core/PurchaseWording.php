<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Whether a purchase's name only repeats the material it is shown under (D-1282).
 *
 * Stefan 09.12. (Design-Crawl): «warum nochmal auflisten?» — on a material's page its purchases are named by their article
 * number instead. Old imports word the purchase by the material's group, not its label («Buchsenleiste · 40 polig …» under
 * «1×40 polig · 2,54 mm» in «Buchsenleiste»); that counts as a repetition too. A name of its own («LM2930T-5.0 ×5») stays.
 */
final class PurchaseWording
{
    public static function repeatsMaterial(string $purchase, string $material, string $group): bool
    {
        $purchase = self::plain($purchase);

        if ($purchase === '') {
            return false;
        }

        if ($purchase === self::plain($material)) {
            return true;
        }

        $group = self::plain($group);

        return $group !== '' && preg_match('/^' . preg_quote($group, '/') . '(?![\p{L}\p{N}])/u', $purchase) === 1;
    }

    private static function plain(string $words): string
    {
        return mb_strtolower(trim($words));
    }
}
