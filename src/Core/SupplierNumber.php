<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The article number a position has at the order's supplier, worked out from the material's «Bezugsquellen» instead of kept
 * in step by hand (Stefan 08.12. «warum baust du das so speziell und nicht gleich generisch?»): the supplier of a draft is
 * changed like any other field, and a number another firm sells the material under is no longer the position's number —
 * it is shown as stale, the supplier's own number (or none, then the maker's) takes its place. Changing the supplier back
 * makes the old number valid again; nothing is written or cleared.
 *
 * ```mermaid
 * flowchart LR
 *   P["Art.-Nr. der Position"] --> C{"Bezugsquelle einer anderen Firma?"}
 *   C -->|"nein"| K["bleibt"]
 *   C -->|"ja, nicht beim Händler"| V["veraltet → Nr. des Händlers oder leer"]
 *   L["leer"] --> H["Nr. des Händlers aus Bezugsquelle"]
 * ```
 */
final class SupplierNumber
{
    private function __construct(public readonly string $number, public readonly string $stale)
    {
    }

    /** @param list<SourceRow> $sources the material's «Bezugsquellen»; `$firm` the order's supplier, null when not in the register */
    public static function at(string $number, ?int $firm, array $sources): self
    {
        $number = trim($number);

        if ($firm === null || $firm <= 0) {
            return new self($number, '');
        }

        $own    = [];
        $others = [];

        foreach ($sources as $source) {
            $key = SourcePack::key($source->number);

            if ($key === '') {
                continue;
            }

            if ($source->firm === $firm) {
                $own[$key] = trim($source->number);
            } else {
                $others[$key] = true;
            }
        }

        $key = SourcePack::key($number);

        if ($key !== '' && (isset($own[$key]) || ! isset($others[$key]))) {
            return new self($number, '');
        }

        return new self((string) (array_values($own)[0] ?? ''), $number);
    }
}
