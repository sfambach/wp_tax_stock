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
     * @param list<array{purchase: int, quantity: float, offers: list<array<string, mixed>>}> $lines
     * @return array{shops: list<string>, rows: array<int, array<string, array{number: string, price: float, total: float, stock: ?int, short: bool, stored?: bool, note?: string, url?: string}>>, pick: array<int, string>, sums: array<string, array{total: float, count: int}>}
     */
    public static function build(array $lines): array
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

        $shops = array_keys($shops);
        natcasesort($shops);

        return ['shops' => array_values($shops), 'rows' => $rows, 'pick' => $pick, 'sums' => $sums];
    }
}
