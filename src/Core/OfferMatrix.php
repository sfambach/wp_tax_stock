<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 10.12. «am Schluss gehe ich durch die Liste und wähle aus, was wo gekauft wird»: the open positions of a demand
 * against the shops whose carts came back — one column per shop, the line's total there, and the pick each row starts
 * with: the cheapest offer that has the quantity in stock (or says nothing about stock), else the cheapest at all.
 * Nothing is stored; the pick goes with the form into «Bestellungen erzeugen».
 */
final class OfferMatrix
{
    /**
     * Stage 1.3 (Frage 3, provisional after the recommendation «Gesamtkosten je Shop»): with `$shipping` known per shop, the
     * picks are weighed with it — a shop whose few lines cost less elsewhere than its shipping gives them to the shops already
     * chosen. Lines only one shop has stay there. Nothing is ordered; the picks stay the user's to change.
     *
     * @param list<array{purchase: int, quantity: float, offers: list<array<string, mixed>>}> $lines
     * @param array<string, array{cost: float, free_from?: ?float}> $shipping shop → its shipping, free from a goods value
     * @return array{shops: list<string>, rows: array<int, array<string, array{number: string, price: float, total: float, stock: ?int, short: bool, stored?: bool, note?: string, url?: string}>>, pick: array<int, string>, sums: array<string, array{total: float, count: int}>}
     */
    public static function build(array $lines, array $shipping = []): array
    {
        $shops = [];
        $rows  = [];
        $pick  = [];
        $sums  = [];

        foreach ($lines as $line) {
            $quantity = max(1.0, $line['quantity']);
            $cells    = [];

            foreach ($line['offers'] as $offer) {
                $shop  = trim((string) ($offer['merchant'] ?? ''));
                $price = $offer['price'] ?? null;

                if ($shop === '' || ! is_numeric($price)) {
                    continue;
                }

                $stock = isset($offer['stock']) && is_numeric($offer['stock']) ? (int) $offer['stock'] : null;
                $cell  = ['number' => trim((string) ($offer['number'] ?? '')), 'price' => (float) $price, 'total' => (float) $price * $quantity, 'stock' => $stock, 'short' => $stock !== null && $stock < $quantity]
                    // Stefan 16.12.: a price stored at the source, not the shop's answer — shown with its day.
                    + (StoredSourcePrice::isStored($offer) ? ['stored' => true, 'note' => trim((string) ($offer['description'] ?? ''))] : [])
                    // Stefan 18.12. «kein Link zu AliExpress»: the shop's page of the offer goes along into the column.
                    + (preg_match('#^https?://#i', trim((string) ($offer['url'] ?? ''))) === 1 ? ['url' => trim((string) $offer['url'])] : []);

                if (! isset($cells[$shop]) || $cell['total'] < $cells[$shop]['total']) {
                    $cells[$shop] = $cell;
                }

                $shops[$shop] = true;
            }

            $rows[$line['purchase']] = $cells;
            $ready = array_filter($cells, static fn (array $c): bool => ! $c['short']);
            $from  = $ready !== [] ? $ready : $cells;

            if ($from !== []) {
                uasort($from, static fn (array $a, array $b): int => $a['total'] <=> $b['total']);
                $best = (string) array_key_first($from);
                $pick[$line['purchase']] = $best;
                $sums[$best] = ['total' => ($sums[$best]['total'] ?? 0.0) + $from[$best]['total'], 'count' => ($sums[$best]['count'] ?? 0) + 1];
            }
        }

        if ($shipping !== []) {
            [$pick, $sums] = self::consolidate($rows, $pick, $shipping);
        }

        $shops = array_keys($shops);
        natcasesort($shops);

        return ['shops' => array_values($shops), 'rows' => $rows, 'pick' => $pick, 'sums' => $sums];
    }

    /**
     * @param array<int, array<string, array{total: float, short: bool}>> $rows
     * @param array<int, string> $pick
     * @param array<string, array{cost: float, free_from?: ?float}> $shipping
     * @return array{0: array<int, string>, 1: array<string, array{total: float, count: int, shipping?: float}>}
     */
    private static function consolidate(array $rows, array $pick, array $shipping): array
    {
        $cost = static function (array $pick) use ($rows, $shipping): float {
            $goods = [];

            foreach ($pick as $line => $shop) {
                $goods[$shop] = ($goods[$shop] ?? 0.0) + $rows[$line][$shop]['total'];
            }

            $sum = array_sum($goods);

            foreach ($goods as $shop => $value) {
                $sum += self::shippingOf($shipping[$shop] ?? null, $value);
            }

            return $sum;
        };

        for ($round = 0; $round < 20; $round++) {
            $best  = null;
            $now   = $cost($pick);
            $used  = array_unique(array_values($pick));

            foreach ($used as $shop) {
                $moved = $pick;
                $other = array_diff($used, [$shop]);

                foreach (array_keys($pick, $shop, true) as $line) {
                    $alt = array_filter(array_intersect_key($rows[$line], array_flip($other)), static fn (array $c): bool => ! $c['short']);

                    if ($alt === []) {
                        continue 2;
                    }

                    uasort($alt, static fn (array $a, array $b): int => $a['total'] <=> $b['total']);
                    $moved[$line] = (string) array_key_first($alt);
                }

                $then = $cost($moved);

                if ($then < $now - 0.005 && ($best === null || $then < $best[0])) {
                    $best = [$then, $moved];
                }
            }

            if ($best === null) {
                break;
            }

            $pick = $best[1];
        }

        $sums = [];

        foreach ($pick as $line => $shop) {
            $sums[$shop] = ['total' => ($sums[$shop]['total'] ?? 0.0) + $rows[$line][$shop]['total'], 'count' => ($sums[$shop]['count'] ?? 0) + 1];
        }

        foreach ($sums as $shop => $sum) {
            if (isset($shipping[$shop])) {
                $sums[$shop]['shipping'] = self::shippingOf($shipping[$shop], $sum['total']);
            }
        }

        return [$pick, $sums];
    }

    /** @param ?array{cost: float, free_from?: ?float} $rule */
    public static function shippingOf(?array $rule, float $goods): float
    {
        if ($rule === null || $goods <= 0.0) {
            return 0.0;
        }

        $free = $rule['free_from'] ?? null;

        return $free !== null && $goods >= $free ? 0.0 : (float) $rule['cost'];
    }
}
