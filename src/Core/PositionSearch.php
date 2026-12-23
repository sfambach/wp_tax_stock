<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Which order item (Bestellposition) a delivery belongs to — the first question of every goods receipt, as one answer.
 *
 * ```mermaid
 * flowchart LR
 *   C["words · material · order number"] --> M["order items matching every criterion given"]
 *   M --> O["open ones first, then newest order"]
 *   O --> P["one page, with total"]
 * ```
 *
 * ⚠️ *Words match the item's own text (name, description, article number) and the order number, each word somewhere, case and
 * umlauts folded; a material matches the item's material; an order number matches part of it. Every criterion given must
 * hold. The status is the one rule of D-1411, read by the caller; this class only filters and orders.*
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1411
 */
final class PositionSearch
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 100;

    /** Statuses still waiting for a goods receipt; they come first, since a delivery usually belongs to one of them. */
    private const OPEN = ['ordered', 'shipped', 'arrived'];

    /**
     * @param array<int, array{text: string, material: int, order: int, order_number: string, ordered_on: string}> $items purchase → facts
     * @return list<int> matching purchases, open first, then newest order, then id
     */
    public static function matching(array $items, string $words, int $material, string $orderNumber): array
    {
        $words = self::words($words);
        $order = self::fold($orderNumber);

        if ($words === [] && $material <= 0 && $order === '') {
            throw new \InvalidArgumentException('Give search words, a material or an order number.');
        }

        $found = [];

        foreach ($items as $id => $item) {
            if ($material > 0 && $item['material'] !== $material) {
                continue;
            }

            if ($order !== '' && ! str_contains(self::fold($item['order_number']), $order)) {
                continue;
            }

            $haystack = self::fold($item['text'] . ' ' . $item['order_number']);

            foreach ($words as $word) {
                if (! str_contains($haystack, $word)) {
                    continue 2;
                }
            }

            $found[] = (int) $id;
        }

        return $found;
    }

    /**
     * @param list<int>             $found
     * @param array<int, string>    $status    purchase → status value of D-1411
     * @param array<int, string>    $orderedOn purchase → Y-m-d of its order, '' unknown
     * @return list<int>
     */
    public static function ordered(array $found, array $status, array $orderedOn): array
    {
        usort($found, static function (int $a, int $b) use ($status, $orderedOn): int {
            $openA = in_array($status[$a] ?? '', self::OPEN, true) ? 0 : 1;
            $openB = in_array($status[$b] ?? '', self::OPEN, true) ? 0 : 1;

            return [$openA, $orderedOn[$b] ?? '', $b] <=> [$openB, $orderedOn[$a] ?? '', $a];
        });

        return $found;
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return array_values(array_filter(preg_split('/\s+/u', self::fold($text)) ?: [], static fn (string $w): bool => $w !== ''));
    }

    private static function fold(string $text): string
    {
        return strtr(mb_strtolower(trim($text)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
    }
}
