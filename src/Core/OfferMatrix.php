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
     * Stefan 28.12. (Karte «Alles in einer Stufe»): `whole` says what the demand costs when everything a shop has is bought
     * there alone — goods, shipping and the EU duty per kind of goods of a shop outside the EU — and `best` names the cheapest
     * shop that has every priced position; null while none has all.
     *
     * @param list<array{purchase: int, quantity: float, offers: list<array<string, mixed>>, kind?: string}> $lines `kind`: the material's group, one kind of goods for the duty
     * @param array<string, array{cost: ?float, free_from?: ?float, customs?: ?float, net?: bool}> $shipping shop → its shipping, free from a goods value, duty per kind of goods, «Nettopreise» ticked
     * @param float $vat the VAT put on a net price (0.19); an offer's own `net` wins over the shop's tick
     * @return array{shops: list<string>, rows: array<int, array<string, array{number: string, price: float, total: float, buy: float, more: bool, min?: int, mult?: int, better?: array{amount: int, total: float}, stock: ?int, short: bool, stored?: bool, note?: string, url?: string, value?: bool, open?: list<string>}>>, pick: array<int, string>, sums: array<string, array{total: float, count: int}>, whole: array<string, array{goods: float, count: int, shipping: float, customs: float, total: float}>, priced: int, best: ?string}
     */
    public static function build(array $lines, array $shipping = [], float $vat = 0.0): array
    {
        $shops = [];
        $rows  = [];
        $pick  = [];
        $sums  = [];
        $kinds = [];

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
                // Koordinator 28.12. (cost price with tax): a net price is compared with its VAT on top — as the offer says (shop
                // module), else as ticked at the shop; a stored price is one already (receipt, kept with tax).
                $net   = ! StoredSourcePrice::isStored($offer) && (is_bool($offer['net'] ?? null) ? $offer['net'] : ($shipping[$shop]['net'] ?? false) === true);
                $gross = $net ? 1.0 + max(0.0, $vat) : 1.0;
                $price = (float) $price * $gross;
                // Stefan 28.12. (50 wanted, TME sells 100s — and 100 there cost less than 50 at Mouser): the total is that of what
                // the shop really sells, its minimum and steps; the quantity bought goes along into «Bestellungen erzeugen».
                $mult  = max(1, (int) ($offer['mult'] ?? 1));
                $buy   = ceil(max((float) max(1, (int) ($offer['min'] ?? 1)), ceil($quantity)) / $mult) * $mult;
                $cell  = ['number' => trim((string) ($offer['number'] ?? '')), 'price' => (float) $price, 'total' => (float) $price * $buy, 'buy' => $buy, 'more' => $buy > ceil($quantity), 'stock' => $stock, 'short' => $stock !== null && $stock < $buy]
                    + array_filter(['min' => max(1, (int) ($offer['min'] ?? 1)), 'mult' => $mult], static fn (int $v): bool => $v > 1)
                    + (isset($offer['better']['amount'], $offer['better']['total']) ? ['better' => ['amount' => (int) $offer['better']['amount'], 'total' => (float) $offer['better']['total'] * $gross]] : [])
                    // Stefan 16.12.: a price stored at the source, not the shop's answer — shown with its day.
                    + (StoredSourcePrice::isStored($offer) ? ['stored' => true, 'note' => trim((string) ($offer['description'] ?? ''))] : [])
                    // Stefan 18.12. «kein Link zu AliExpress»: the shop's page of the offer goes along into the column.
                    + (preg_match('#^https?://#i', trim((string) ($offer['url'] ?? ''))) === 1 ? ['url' => trim((string) $offer['url'])] : [])
                    // Stefan 30.12.: a resistor of the same value (ValueOffers) — a proposal, shown marked, with what is open.
                    + (! empty($offer['value']) ? ['value' => true, 'open' => array_values(array_map('strval', (array) ($offer['open'] ?? [])))] : []);

                if (! isset($cells[$shop]) || $cell['total'] < $cells[$shop]['total']) {
                    $cells[$shop] = $cell;
                }

                $shops[$shop] = true;
            }

            $rows[$line['purchase']]  = $cells;
            $kinds[$line['purchase']] = trim((string) ($line['kind'] ?? '')) ?: 'p' . $line['purchase'];
            // Koordinator 30.12.: a proposal of the same value is never preselected — choosing it stays his click.
            $own   = array_filter($cells, static fn (array $c): bool => empty($c['value']));
            $ready = array_filter($own, static fn (array $c): bool => ! $c['short']);
            $from  = $ready !== [] ? $ready : $own;

            if ($from !== []) {
                uasort($from, static fn (array $a, array $b): int => $a['total'] <=> $b['total']);
                $best = (string) array_key_first($from);
                $pick[$line['purchase']] = $best;
                $sums[$best] = ['total' => ($sums[$best]['total'] ?? 0.0) + $from[$best]['total'], 'count' => ($sums[$best]['count'] ?? 0) + 1];
            }
        }

        if ($shipping !== []) {
            [$pick, $sums] = self::consolidate($rows, $pick, $shipping, $kinds);
        }

        $shops = array_keys($shops);
        natcasesort($shops);
        [$whole, $priced, $best] = self::whole($rows, $kinds, $shipping);

        return ['shops' => array_values($shops), 'rows' => $rows, 'pick' => $pick, 'sums' => $sums, 'whole' => $whole, 'priced' => $priced, 'best' => $best];
    }

    /**
     * Everything a shop has bought there alone: its cells of every row, with its shipping and duty.
     *
     * @param array<int, array<string, array{total: float}>> $rows
     * @param array<int, string> $kinds
     * @param array<string, array{cost: ?float, free_from?: ?float, customs?: ?float}> $shipping
     * @return array{0: array<string, array{goods: float, count: int, shipping: float, customs: float, total: float}>, 1: int, 2: ?string}
     */
    private static function whole(array $rows, array $kinds, array $shipping): array
    {
        $whole  = [];
        $of     = [];
        $priced = count(array_filter($rows, static fn (array $cells): bool => $cells !== []));

        foreach ($rows as $line => $cells) {
            foreach ($cells as $shop => $cell) {
                $whole[$shop]       = ['goods' => ($whole[$shop]['goods'] ?? 0.0) + $cell['total'], 'count' => ($whole[$shop]['count'] ?? 0) + 1];
                $of[$shop][$kinds[$line] ?? ('p' . $line)] = true;
            }
        }

        $best = null;

        foreach ($whole as $shop => $sum) {
            $rule         = $shipping[$shop] ?? null;
            $carry        = self::shippingOf($rule, $sum['goods']);
            $duty         = self::customsOf($rule, $sum['goods'], count($of[$shop] ?? []));
            $whole[$shop] = $sum + ['shipping' => $carry, 'customs' => $duty, 'total' => $sum['goods'] + $carry + $duty];

            if ($sum['count'] === $priced && ($best === null || $whole[$shop]['total'] < $whole[$best]['total'])) {
                $best = (string) $shop;
            }
        }

        return [$whole, $priced, $best];
    }

    /**
     * EU duty on low-value distance sales from outside the EU (1.7.2026–1.7.2028): a fixed amount per kind of goods (tariff
     * heading, not quantity) of a consignment up to {@see self::CUSTOMS_LIMIT} euro. The material's group stands in for the
     * heading — an estimate. Above the limit the normal tariff applies, which this estimate leaves out.
     *
     * @param ?array{customs?: ?float} $rule
     */
    public static function customsOf(?array $rule, float $goods, int $kinds): float
    {
        $per = $rule['customs'] ?? null;

        if ($per === null || $per <= 0.0 || $goods <= 0.0 || $goods > self::CUSTOMS_LIMIT) {
            return 0.0;
        }

        return $per * max(1, $kinds);
    }

    /** The goods value up to which the fixed EU duty applies, in euro. */
    public const CUSTOMS_LIMIT = 150.0;

    /**
     * @param array<int, array<string, array{total: float, short: bool}>> $rows
     * @param array<int, string> $pick
     * @param array<string, array{cost: ?float, free_from?: ?float, customs?: ?float}> $shipping
     * @param array<int, string> $kinds
     * @return array{0: array<int, string>, 1: array<string, array{total: float, count: int, shipping?: float, customs?: float}>}
     */
    private static function consolidate(array $rows, array $pick, array $shipping, array $kinds = []): array
    {
        $cost = static function (array $pick) use ($rows, $shipping, $kinds): float {
            $goods = [];
            $of    = [];

            foreach ($pick as $line => $shop) {
                $goods[$shop]                              = ($goods[$shop] ?? 0.0) + $rows[$line][$shop]['total'];
                $of[$shop][$kinds[$line] ?? ('p' . $line)] = true;
            }

            $sum = array_sum($goods);

            foreach ($goods as $shop => $value) {
                $sum += self::shippingOf($shipping[$shop] ?? null, $value) + self::customsOf($shipping[$shop] ?? null, $value, count($of[$shop]));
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
                    $alt = array_filter(array_intersect_key($rows[$line], array_flip($other)), static fn (array $c): bool => ! $c['short'] && empty($c['value']));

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

        $picked = [];

        foreach ($pick as $line => $shop) {
            $picked[$shop][$kinds[$line] ?? ('p' . $line)] = true;
        }

        foreach ($sums as $shop => $sum) {
            if (isset($shipping[$shop])) {
                if (($shipping[$shop]['cost'] ?? null) !== null) {
                    $sums[$shop]['shipping'] = self::shippingOf($shipping[$shop], $sum['total']);
                }

                $duty = self::customsOf($shipping[$shop], $sum['total'], count($picked[$shop] ?? []));

                if ($duty > 0.0) {
                    $sums[$shop]['customs'] = $duty;
                }
            }
        }

        return [$pick, $sums];
    }

    /** @param ?array{cost?: ?float, free_from?: ?float} $rule */
    public static function shippingOf(?array $rule, float $goods): float
    {
        if ($rule === null || $goods <= 0.0) {
            return 0.0;
        }

        $free = $rule['free_from'] ?? null;

        // Live 28.12.: a rule with only a duty knows no shipping — none is counted.
        return $free !== null && $goods >= $free ? 0.0 : (float) ($rule['cost'] ?? 0.0);
    }
}
