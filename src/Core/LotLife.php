<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * N6 (2.0, Idealbild «Lebenslauf je Einzelstück»): what happened to a lot, in the order it happened — every booking that moved
 * it (came in, built, moved, used, sold, scrapped) and every test with its result and measured values. Pure: the service hands
 * the bookings and protocols of the lots concerned; nothing is stored twice (the ledger and the protocols are the facts).
 *
 * ```mermaid
 * flowchart LR
 *   B["bookings of the lot (Vorgänge)"] --> L["Lebenslauf"]
 *   P["test protocols of the lot"] --> L
 * ```
 */
final class LotLife
{
    /**
     * @param list<array{lot: int, deal: int, date: string, kind: string, reference: int, quantity: float, place: int}> $moves
     * @param array<int, list<array{id: int, date: string, result: ?TestResult, note: string, order: int, steps: list<array<string, mixed>>}>> $protocols lot → protocols
     * @param list<int> $lots
     * @return array<int, list<array{date: string, what: string, kind: string, reference: int, quantity: float, place: int, deal: int, result: ?TestResult, note: string, steps: list<array<string, mixed>>, first: bool}>>
     */
    public static function of(array $moves, array $protocols, array $lots, ?int $firstArticle = null): array
    {
        $out = array_fill_keys($lots, []);

        foreach ($moves as $move) {
            if (! isset($out[$move['lot']])) {
                continue;
            }

            $out[$move['lot']][] = [
                'date' => $move['date'], 'what' => 'booking', 'kind' => $move['kind'], 'reference' => $move['reference'], 'quantity' => $move['quantity'],
                'place' => $move['place'], 'deal' => $move['deal'], 'result' => null, 'note' => '', 'steps' => [], 'first' => false, 'sort' => $move['deal'],
            ];
        }

        foreach ($protocols as $lot => $rows) {
            if (! isset($out[$lot])) {
                continue;
            }

            foreach ($rows as $n => $row) {
                $out[$lot][] = [
                    'date' => $row['date'], 'what' => 'test', 'kind' => '', 'reference' => $row['order'], 'quantity' => 0.0, 'place' => 0, 'deal' => 0,
                    'result' => $row['result'], 'note' => $row['note'], 'steps' => $row['steps'], 'first' => $firstArticle === $lot && $n === 0, 'sort' => $row['id'],
                ];
            }
        }

        foreach ($out as $lot => $events) {
            // Same day: bookings and tests in the order they were written (record ids grow).
            usort($events, static fn (array $a, array $b): int => [$a['date'], $a['sort']] <=> [$b['date'], $b['sort']]);
            $out[$lot] = array_map(static function (array $e): array {
                unset($e['sort']);

                return $e;
            }, $events);
        }

        return $out;
    }
}
