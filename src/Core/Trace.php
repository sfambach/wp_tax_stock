<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * N3 (2.0, Idealbild «Rückverfolgung»): for lots, what they went into and what they contain. A lot «went into» the reference
 * (order, sale) of every booking that took pieces of it out; a lot that came in for a reference (the receipt of a build order,
 * D-1303) «contains» the lots the bookings of the same reference took out for it. Pure: the service hands the lines of the bookings concerned.
 */
final class Trace
{
    /**
     * @param list<array{kind: string, reference: int, date: string, lot: int, thing: int, quantity: float}> $lines
     * @param list<int> $lots
     * @return array{used: array<int, list<array{reference: int, kind: string, date: string, quantity: float}>>, contains: array<int, list<array{lot: int, thing: int, quantity: float, reference: int}>>}
     */
    public static function of(array $lines, array $lots): array
    {
        $mine     = array_flip($lots);
        $used     = [];
        $madeBy   = [];
        $takenFor = [];

        foreach ($lines as $line) {
            if ($line['reference'] <= 0) {
                continue;
            }

            if ($line['quantity'] < 0.0) {
                $takenFor[$line['reference']][$line['lot']] ??= ['lot' => $line['lot'], 'thing' => $line['thing'], 'quantity' => 0.0, 'reference' => $line['reference']];
                $takenFor[$line['reference']][$line['lot']]['quantity'] += -$line['quantity'];

                if (isset($mine[$line['lot']])) {
                    $key = $line['reference'] . ':' . $line['kind'];
                    $used[$line['lot']][$key] ??= ['reference' => $line['reference'], 'kind' => $line['kind'], 'date' => $line['date'], 'quantity' => 0.0];
                    $used[$line['lot']][$key]['quantity'] += -$line['quantity'];
                    $used[$line['lot']][$key]['date']      = max($used[$line['lot']][$key]['date'], $line['date']);
                }
            } elseif (in_array($line['kind'], ['build', 'receipt'], true) && isset($mine[$line['lot']])) {
                $madeBy[$line['lot']][$line['reference']] = true;
            }
        }

        $contains = [];

        foreach ($madeBy as $lot => $references) {
            foreach (array_keys($references) as $reference) {
                foreach ($takenFor[$reference] ?? [] as $part) {
                    if ($part['lot'] !== $lot) {
                        $contains[$lot][] = $part;
                    }
                }
            }
        }

        return ['used' => array_map('array_values', $used), 'contains' => $contains];
    }
}
