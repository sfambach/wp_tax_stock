<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stefan 07.12.2026 «Inventur-Flag an Platz»: a place whose content is not counted yet carries «Inventur offen»; everything
 * inside it is open with it. The list «Inventur offen» names every such place, so the count can be done later.
 *
 * ```mermaid
 * flowchart TD
 *   N["Neuer Platz, Inhalt ungezählt"] -->|Merker setzen| O["Inventur offen (Platz + Unterplätze)"]
 *   O -->|Inventur abgeschlossen| Z["gezählt"]
 *   Z -->|Inventur wieder öffnen (D-1611)| O
 * ```
 */
final class InventoryOpen
{
    /** @param array<int, true> $flagged the places carrying the mark themselves */
    public function __construct(private readonly LocationTree $tree, private readonly array $flagged)
    {
    }

    public static function from(Structure $s, Table $places, LocationTree $tree): self
    {
        $flagged = [];

        if ($s->hasField('location_inventory_open')) {
            foreach ($places->ids() as $id) {
                if ($places->first($id, $s->field('location_inventory_open')) === '1') {
                    $flagged[$id] = true;
                }
            }
        }

        return new self($tree, $flagged);
    }

    public function isFlagged(int $place): bool
    {
        return isset($this->flagged[$place]);
    }

    /** The nearest place from `$place` upwards that carries the mark; null where the count is not open. */
    public function holderOf(int $place): ?int
    {
        if ($place <= 0 || $this->flagged === []) {
            return null;
        }

        foreach (array_reverse($this->tree->lineOf($place)) as $id) {
            if (isset($this->flagged[$id])) {
                return $id;
            }
        }

        return null;
    }

    /**
     * Every place whose count is open — the marked ones and everything inside them — in the order of the tree.
     *
     * @return list<array{place: int, holder: int, depth: int}> depth below the top of its open branch
     */
    public function places(): array
    {
        if ($this->flagged === []) {
            return [];
        }

        $out  = [];
        $seen = [];

        foreach ($this->tree->ordered() as [$id]) {
            if (! isset($this->flagged[$id]) || isset($seen[$id])) {
                continue;
            }

            $top = count($this->tree->lineOf($id));

            foreach ($this->tree->withAllBelow($id) as $place) {
                if (isset($seen[$place])) {
                    continue;
                }

                $seen[$place] = true;
                $out[]        = ['place' => $place, 'holder' => (int) $this->holderOf($place), 'depth' => count($this->tree->lineOf($place)) - $top];
            }
        }

        return $out;
    }
}
