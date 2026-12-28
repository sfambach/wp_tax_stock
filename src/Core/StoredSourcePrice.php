<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 16.12. («für das erste Überschlagen würde ja auch ein gespeicherter Preis reichen … bei Käufen … oder auch bei neuen
 * Anfragen», his card «Jetzt mitbauen»): a «Bezugsquelle» keeps its latest price — price each, from which quantity, of which
 * day. A shop's answer and a goods receipt write it; a demand shows it as an offer of that shop without asking anyone. This
 * changes D-1314, which kept no price at the source; the prices derived from purchases stay as they are.
 *
 * ```mermaid
 * flowchart LR
 *   A["Shop-API antwortet"] --> Q["Bezugsquelle: Preis, Ab Menge, Preis vom"]
 *   W["Wareneingang"] --> Q
 *   Q -->|"ohne neue Abfrage"| B["Bedarf: Spalte des Shops"]
 * ```
 */
final class StoredSourcePrice
{
    /** The roles of the three fields at the source; without the price field nothing is stored or shown. */
    public const ROLES = ['source_price', 'source_price_quantity', 'source_price_date'];

    /** Marks a stored price among the offers, so a new question to the shop is not taken as answered by it. */
    public const MARK = 'stored';

    /**
     * The change writing a price at one source part: the money part it holds overwritten («0»), a new one otherwise; the
     * quantity as the caller made it for the field; the day as Y-m-d.
     *
     * @param string|array<string, array<string, string>> $quantity
     * @return array<string, mixed>
     */
    public static function change(Structure $s, int $part, string $amount, bool $held, string|array $quantity, string $date): array
    {
        $money = [(string) $s->field('money_amount') => $amount];

        if ($s->hasValue('currency_default')) {
            $money[(string) $s->field('money_unit')] = (string) $s->value('currency_default');
        }

        $values = [(string) $s->field('source_price') => [$held ? '0' : 'neu' => $money]];

        if ($s->hasField('source_price_quantity') && $quantity !== '' && $quantity !== []) {
            $values[(string) $s->field('source_price_quantity')] = $quantity;
        }

        if ($s->hasField('source_price_date')) {
            $values[(string) $s->field('source_price_date')] = $date;
        }

        return ['op' => 'set_values', 'record' => (string) $part, 'values' => $values];
    }

    /**
     * Whether a new price is worth writing: always where none is held; never over a newer one (a late receipt of an old order
     * does not hide today's answer); on the same or a later day where the day, the price or the quantity differs.
     *
     * @param array{price: ?float, quantity: ?float, date: string}|null $held
     */
    public static function changes(?array $held, float $price, float $quantity, string $date): bool
    {
        if ($held === null || $held['price'] === null || $held['date'] === '') {
            return true;
        }

        return $date >= $held['date'] && ($date > $held['date'] || abs($held['price'] - $price) > 1e-9 || abs((float) ($held['quantity'] ?? 0.0) - $quantity) > 1e-9);
    }

    /**
     * A demand line's offers with the stored prices of its sources added — one per shop that has no offer of its own in the
     * line yet; an asked shop's answer stands before what was stored.
     *
     * @param list<array<string, mixed>>                                                                      $offers
     * @param list<array{merchant: string, number: string, price: float, quantity: ?float, date: string}> $stored
     * @return list<array<string, mixed>>
     */
    public static function offers(array $offers, array $stored): array
    {
        $have = [];

        foreach ($offers as $offer) {
            $have[mb_strtolower(trim((string) ($offer['merchant'] ?? '')))] = true;
        }

        usort($stored, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']));

        foreach ($stored as $price) {
            $key = mb_strtolower(trim($price['merchant']));

            if ($key === '' || isset($have[$key])) {
                continue;
            }

            $have[$key] = true;
            $offers[]   = array_filter([
                'merchant'    => trim($price['merchant']),
                'number'      => $price['number'],
                'price'       => (string) $price['price'],
                'currency'    => 'EUR',
                'min'         => $price['quantity'] !== null && $price['quantity'] > 1.0 ? (int) ceil($price['quantity']) : null,
                'description' => trim('Gespeichert ' . self::day($price['date'])),
                // Stefan 28.12.: the day of the price, so a fresh one is not asked again.
                'date'        => $price['date'],
                self::MARK    => true,
            ], static fn (mixed $v): bool => $v !== null && $v !== '');
        }

        return $offers;
    }

    /** Whether an offer is a stored price, not a shop's answer. */
    public static function isStored(array $offer): bool
    {
        return ! empty($offer[self::MARK]);
    }

    private static function day(string $date): string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $m) === 1 ? $m[3] . '.' . $m[2] . '.' . $m[1] : '';
    }
}
