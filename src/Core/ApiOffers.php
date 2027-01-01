<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * D-1749, Stefan 12.12. «wir haben ja 'ne API-Anbindung bei Mouser … warum guckt er nicht selbst»: a shop with an API fills its
 * column of the demand's comparison itself — the same place a cart read back fills (D-1743), only without the file.
 * Of what the shop answers for a number, only parts with exactly that number (its own or the maker's) count, never a
 * look-alike: the one it can deliver in the quantity bought first, then the cheapest total ({@see OfferComparison}).
 */
final class ApiOffers
{
    /**
     * The row for {@see CartOffers::remember()} of the best fitting offer of `$merchant` for `$query`, null when none fits.
     *
     * @param list<array<string, mixed>>  $offers   as the filter `taxmod_supplier_offers` brings them, all shops
     * @param \Closure(string): ?float   $rate     as for {@see OfferComparison::rank()}
     * Stefan 28.12. (TME sells 100s, cheaper than 50 at Mouser): the minimum and the steps go along, so the demand prices what is
     * really bought; `better` names a higher break whose total is lower than the quantity's — a hint, never bought by itself.
     *
     * @return array{number: string, quantity: string, maker: string, price: float, stock: ?int, min: int, mult: int, net?: bool, better?: array{amount: int, total: float}}|null
     */
    public static function best(array $offers, string $merchant, string $query, int $quantity, \Closure $rate): ?array
    {
        $key  = SourcePack::key($query);
        $fit  = array_values(array_filter($offers, static fn (mixed $offer): bool => is_array($offer)
            && $key !== ''
            && self::sameShop($merchant, (string) ($offer['merchant'] ?? ''))
            // A cart read back answers too (filter of Taxmod Stock); it has no breaks and is not the shop's answer.
            && isset($offer['breaks'])
            && (SourcePack::key((string) ($offer['number'] ?? '')) === $key || SourcePack::key((string) ($offer['maker_number'] ?? '')) === $key)));

        return self::pickBest($fit, $quantity, $rate);
    }

    /**
     * Of offers already found fitting, the row of the one delivered in the quantity bought first, then the cheapest total.
     * Stefan 30.12.: also for the resistors of the same value ({@see ValueOffers}); what an offer could not be compared in
     * (`open`) goes along.
     *
     * @param list<array<string, mixed>> $fit
     * @param \Closure(string): ?float  $rate
     * @return array<string, mixed>|null
     */
    public static function pickBest(array $fit, int $quantity, \Closure $rate): ?array
    {
        $ranked = array_values(array_filter(OfferComparison::rank($fit, max(1, $quantity), $rate), static fn (array $row): bool => $row['each_ref'] !== null));

        if ($ranked === []) {
            return null;
        }

        usort($ranked, static fn (array $a, array $b): int => [(int) self::short($a), $a['total_ref']] <=> [(int) self::short($b), $b['total_ref']]);
        $best = $ranked[0];

        return [
            'number'   => trim((string) ($best['number'] ?? '')),
            'description' => trim((string) ($best['description'] ?? '')),
            'quantity' => (string) $best['buy'],
            'maker'    => trim((string) ($best['maker_number'] ?? '')),
            'price'    => round((float) $best['each_ref'], 4),
            'stock'    => isset($best['stock']) && is_numeric($best['stock']) ? (int) $best['stock'] : null,
            'min'      => max(1, (int) ($best['min'] ?? 1)),
            'mult'     => max(1, (int) ($best['mult'] ?? 1)),
        ] + (is_bool($best['net'] ?? null) ? ['net' => $best['net']] : []) + (is_array($best['open'] ?? null) ? ['open' => array_values($best['open'])] : []) + self::better($best);
    }

    /**
     * A higher price break that costs less in all than the quantity bought, in the reference currency.
     *
     * @param array<string, mixed> $best a row of {@see OfferComparison::rank()}
     * @return array{better?: array{amount: int, total: float}}
     */
    public static function better(array $best): array
    {
        $price = (float) ($best['price'] ?? 0);
        $mult  = max(1, (int) ($best['mult'] ?? 1));

        if ($price <= 0.0 || ! is_numeric($best['each_ref'] ?? null)) {
            return [];
        }

        $factor = (float) $best['each_ref'] / $price;
        $found  = null;

        foreach ((array) ($best['breaks'] ?? []) as $break) {
            $break  = array_values((array) $break);
            $amount = (int) (ceil(max(1, (int) ($break[0] ?? 0)) / $mult) * $mult);
            $each   = $break[1] ?? null;

            if ($amount > (int) $best['buy'] && is_numeric($each) && ($total = round((float) $each * $factor * $amount, 2)) < round((float) $best['total_ref'], 2) && ($found === null || $total < $found['total'])) {
                $found = ['amount' => $amount, 'total' => $total];
            }
        }

        return $found === null ? [] : ['better' => $found];
    }

    /**
     * Whether a module's merchant is this firm: the same name, or the firm's name begins with it («Mouser Electronics» is
     * «Mouser», «Digi-Key Electronics» is «DigiKey»).
     */
    public static function sameShop(string $firm, string $merchant): bool
    {
        // Prüftor 30.12.: «Digi-Key Electronics» is «DigiKey», «Farnell (element14)» is «Farnell» — the firm's first words,
        // without spaces and signs, are the shop's name; «Mousertronic» is not «Mouser». The modules ask by the same rule.
        $merchant = (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($merchant));
        $joined   = '';

        foreach (preg_split('/[^a-z0-9]+/', mb_strtolower($firm), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $joined .= $word;

            if ($merchant !== '' && $joined === $merchant) {
                return true;
            }
        }

        return false;
    }

    /**
     * Zwischenlauf 5: the shops name themselves short («Mouser», «LCSC», «Reichelt»), the firms in the register long («Mouser
     * Electronics», «LCSC Electronics», «Reichelt Elektronik») — a fixed assignment, not a guess by similar names.
     */
    public const SHOP_FIRMS = ['mouser' => 'Mouser Electronics', 'lcsc' => 'LCSC Electronics', 'reichelt' => 'Reichelt Elektronik'];

    /**
     * The firm a shop's offer belongs to: the firm of exactly the shop's name, else the firm `$assigned` names for the shop; null
     * when neither is in the register.
     *
     * @param array<int, string>    $firms    firm id → name
     * @param array<string, string> $assigned shop name (lower case) → firm name, as {@see self::SHOP_FIRMS}
     */
    public static function firmOf(array $firms, string $merchant, array $assigned): ?int
    {
        $merchant = mb_strtolower(trim($merchant));

        if ($merchant === '') {
            return null;
        }

        $byName = array_flip(array_map(static fn (string $name): string => mb_strtolower(trim($name)), $firms));
        $named  = isset($assigned[$merchant]) ? mb_strtolower(trim($assigned[$merchant])) : '';

        return $byName[$merchant] ?? ($named !== '' ? ($byName[$named] ?? null) : null);
    }

    /** @param array<string, mixed> $row */
    private static function short(array $row): bool
    {
        return isset($row['stock']) && is_numeric($row['stock']) && (int) $row['stock'] < (int) $row['buy'];
    }

    /**
     * Stefan 01.01.2027: the offer for a typed part number — with `$shop` only that shop's; the one whose number or maker number
     * is it, else the first. A datasheet or picture it lacks comes from another offer of the same maker number, the `$preferred`
     * shops' first, in their order («das Datenblatt von Mouser holen … anstatt von den anderen»; which shops is a setting).
     *
     * @param list<array<string, mixed>> $offers
     * @param list<string>               $preferred firm names, best first
     * @return ?array<string, mixed>
     */
    public static function partOffer(array $offers, string $number, string $shop = '', array $preferred = []): ?array
    {
        $list   = $shop === '' ? $offers : array_values(array_filter($offers, static fn (array $o): bool => self::sameShop($shop, (string) ($o['merchant'] ?? ''))));
        $same   = static fn (mixed $a): bool => strcasecmp(trim((string) $a), $number) === 0;
        // Prüftor r124: the shop's own order number first, then the maker number, then the shop's first answer.
        $offer  = array_values(array_filter($list, static fn (array $o): bool => $same($o['number'] ?? '')))[0]
            ?? array_values(array_filter($list, static fn (array $o): bool => $same($o['maker_number'] ?? '')))[0] ?? ($list[0] ?? null);
        $maker  = trim((string) ($offer['maker_number'] ?? ''));

        if ($offer === null || $maker === '') {
            return $offer;
        }

        $others = array_values(array_filter($offers, static fn (array $o): bool => strcasecmp(trim((string) ($o['maker_number'] ?? '')), $maker) === 0));
        $rank   = static function (array $o) use ($preferred): int {
            foreach (array_values($preferred) as $i => $firm) {
                if (self::sameShop((string) $firm, (string) ($o['merchant'] ?? ''))) {
                    return $i;
                }
            }

            return PHP_INT_MAX;
        };
        usort($others, static fn (array $a, array $b): int => $rank($a) <=> $rank($b));

        foreach (['datasheet', 'image'] as $key) {
            foreach (trim((string) ($offer[$key] ?? '')) === '' ? $others : [] as $other) {
                if (trim((string) ($other[$key] ?? '')) !== '') {
                    $offer[$key] = trim((string) $other[$key]);
                    break;
                }
            }
        }

        return $offer;
    }
}
