<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * N8 (2.0, Idealbild «Monatsbericht»): what a month cost in losses and what lies without moving — the slow movers. Pure: the
 * service reads the bookings once and hands their lines here; the prices are each lot's price per piece.
 */
final class MonthReport
{
    /**
     * The losses of the month (loss and scrap bookings), per material: pieces and value; lines without a price count 0 € and are
     * counted as unpriced.
     *
     * @param list<array{date: string, kind: string, thing: int, lot: int, quantity: float}> $lines quantity < 0 is out
     * @param array<int, float> $prices lot → price per piece
     * @return array{rows: list<array{thing: int, pieces: float, value: float, unpriced: int}>, total: float}
     */
    public static function losses(array $lines, array $prices, string $month): array
    {
        $by = [];

        foreach ($lines as $line) {
            if (! in_array($line['kind'], ['loss', 'scrap'], true) || substr($line['date'], 0, 7) !== $month || $line['quantity'] >= 0.0) {
                continue;
            }

            $pieces = -$line['quantity'];
            $price  = $prices[$line['lot']] ?? null;
            $by[$line['thing']] ??= ['thing' => $line['thing'], 'pieces' => 0.0, 'value' => 0.0, 'unpriced' => 0];
            $by[$line['thing']]['pieces']   += $pieces;
            $by[$line['thing']]['value']    += $price === null ? 0.0 : $pieces * $price;
            $by[$line['thing']]['unpriced'] += $price === null ? 1 : 0;
        }

        $rows = array_values($by);
        usort($rows, static fn (array $a, array $b): int => [$b['value'], $a['thing']] <=> [$a['value'], $b['thing']]);

        return ['rows' => $rows, 'total' => array_sum(array_column($rows, 'value'))];
    }

    /**
     * The slow movers: materials in stock that nothing took out of the stock for `$days` days (or never), most value first.
     *
     * @param array<int, array{pieces: float, value: float}> $stock thing → in stock now
     * @param array<int, string> $lastOut thing → date of the last booking that took some out
     * @return list<array{thing: int, pieces: float, value: float, last: string}>
     */
    public static function slowMovers(array $stock, array $lastOut, string $today, int $days = 365): array
    {
        $since = (new \DateTimeImmutable(substr($today, 0, 10)))->modify('-' . max(1, $days) . ' days')->format('Y-m-d');
        $out   = [];

        foreach ($stock as $thing => $held) {
            $last = $lastOut[$thing] ?? '';

            if ($held['pieces'] > 0.0 && ($last === '' || substr($last, 0, 10) < $since)) {
                $out[] = ['thing' => (int) $thing, 'pieces' => $held['pieces'], 'value' => $held['value'], 'last' => $last];
            }
        }

        usort($out, static fn (array $a, array $b): int => [$b['value'], $a['thing']] <=> [$a['value'], $b['thing']]);

        return $out;
    }
}
