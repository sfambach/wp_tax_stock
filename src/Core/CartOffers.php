<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 10.12. «Bedarf → BOMs der Shops → Warenkörbe zurückladen → je Position entscheiden»: a shop's cart read back is one
 * more source of offers (D-1027 E6, D-1711) — beside the API modules, under the same filter. Its prices are only shown,
 * never stored in the model (D-1314): they stay as a short-lived cache, keyed by the shop's number and the maker's.
 *
 * ```mermaid
 * flowchart LR
 *   B["Bedarf"] -->|"Warenkorb-Datei je Shop"| S["Shop"]
 *   S -->|"Warenkorb zurückladen"| C["Cache: Preis, Lager je Nr."]
 *   C -->|"taxmod_supplier_offers"| A["Angebote je Position"]
 *   A -->|"Bestellen bei …"| O["Bestellung je Händler"]
 * ```
 */
final class CartOffers
{
    /** How long a read cart stands as an offer. */
    public const DAYS = 14;

    /**
     * The kept offers with this read cart's lines added; a line of the same shop and number replaces the older one.
     *
     * @param array<string, array<string, mixed>>                                                                     $kept
     * @param list<array{number: string, quantity: string, maker?: string, price?: ?float, stock?: ?int, thing?: ?int, url?: string}> $rows
     * @return array<string, array<string, mixed>>
     */
    public static function remember(array $kept, string $merchant, array $rows, string $date, int $now, string $source = 'Warenkorb-Datei'): array
    {
        $kept = array_filter($kept, static fn (array $offer): bool => (int) ($offer['until'] ?? 0) > $now);

        foreach ($rows as $row) {
            $number = trim($row['number']);

            if ($number === '' || ! isset($row['price']) || ! is_numeric($row['price'])) {
                continue;
            }

            $kept[mb_strtolower(trim($merchant)) . '|' . SourcePack::key($number)] = array_filter([
                'merchant'     => trim($merchant),
                'number'       => $number,
                'maker_number' => trim((string) ($row['maker'] ?? '')),
                'price'        => (string) $row['price'],
                'currency'     => 'EUR',
                'stock'        => isset($row['stock']) && is_int($row['stock']) ? $row['stock'] : null,
                'description'  => sprintf('%s %s', $source, $date),
                'url'          => preg_match('#^https?://#i', trim((string) ($row['url'] ?? ''))) === 1 ? trim((string) $row['url']) : null,
                // Stefan 28.12.: what the shop sells at least and in which steps, and a cheaper higher break (API answers).
                'min'          => isset($row['min']) && (int) $row['min'] > 1 ? (int) $row['min'] : null,
                'mult'         => isset($row['mult']) && (int) $row['mult'] > 1 ? (int) $row['mult'] : null,
                'better'       => isset($row['better']) && is_array($row['better']) ? $row['better'] : null,
                // Koordinator 28.12.: the price comes without VAT (shop module or «Nettopreise»), false: a final price.
                'net'          => isset($row['net']) && is_bool($row['net']) ? $row['net'] : null,
                // Stefan 30.12.: a resistor of the same value, not the material's own number — kept for that material only,
                // with what could not be compared ({@see ValueOffers}).
                'thing'        => ! empty($row['value']) && isset($row['thing']) && (int) $row['thing'] > 0 ? (int) $row['thing'] : null,
                'value'        => ! empty($row['value']) && isset($row['thing']) && (int) $row['thing'] > 0 ? true : null,
                'open'         => ! empty($row['value']) && isset($row['open']) && is_array($row['open']) && $row['open'] !== [] ? array_values(array_map('strval', $row['open'])) : null,
                'until'        => $now + self::DAYS * 86400,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');
        }

        return $kept;
    }

    /**
     * The kept offers a search term finds: by the shop's number or the maker's.
     *
     * @param array<string, array<string, mixed>> $kept
     * @return list<array<string, mixed>>
     */
    public static function find(array $kept, string $query, int $now): array
    {
        $key = SourcePack::key($query);
        $out = [];

        foreach ($kept as $offer) {
            if ($key !== '' && (int) ($offer['until'] ?? 0) > $now
                && (SourcePack::key((string) ($offer['number'] ?? '')) === $key || SourcePack::key((string) ($offer['maker_number'] ?? '')) === $key)) {
                // Found by its number it is that number's offer, no proposal of the same value any more.
                unset($offer['until'], $offer['thing'], $offer['value'], $offer['open']);
                $out[] = $offer;
            }
        }

        return $out;
    }

    /**
     * Stefan 30.12.: the kept resistors of the same value proposed for this material ({@see ValueOffers}), one per shop.
     *
     * @param array<string, array<string, mixed>> $kept
     * @return list<array<string, mixed>>
     */
    public static function ofThing(array $kept, int $thing, int $now): array
    {
        $out = [];

        foreach ($kept as $offer) {
            if ($thing > 0 && ! empty($offer['value']) && (int) ($offer['thing'] ?? 0) === $thing && (int) ($offer['until'] ?? 0) > $now) {
                unset($offer['until']);
                $out[] = $offer;
            }
        }

        return $out;
    }

    /**
     * D-1743 «Shop entfernen leert seine Preisspalte»: the kept offers without these numbers of this shop.
     *
     * @param array<string, array<string, mixed>> $kept
     * @param list<string>                        $numbers
     * @return array<string, array<string, mixed>>
     */
    public static function forget(array $kept, string $merchant, array $numbers): array
    {
        foreach ($numbers as $number) {
            unset($kept[mb_strtolower(trim($merchant)) . '|' . SourcePack::key($number)]);
        }

        return $kept;
    }
}
