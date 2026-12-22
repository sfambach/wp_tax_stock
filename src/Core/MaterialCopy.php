<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * «Kopieren» of a material as one change list: the thing with all its data, and a Lager record of its own (D-1130).
 *
 * No lot is copied — the stock of the copy starts at nothing. A source keeps its firm and pack content but not its number:
 * an order number belongs to exactly one material (D-1013).
 */
final class MaterialCopy
{
    public function __construct(private readonly Structure $structure)
    {
    }

    /**
     * @param int|null        $lager   the original's Lager record, null when it has none
     * @param list<SourceRow> $sources the original's sources
     * @param string|null     $label   the copy's own label; null when the thing has no label of its own (it is derived, D-888)
     * @param list<SourceRow>|null $own the copy's sources as they are, numbers kept — a copy made for an order item takes that
     *                                  item's shop and number instead of the original's (Stefan 22.12., copy while assigning)
     * @param string $ref the ref the copy answers; several copies in one write each take their own (Prüftor 22.12., one act)
     * @return list<array<string, mixed>> the copy answers the ref `$ref` («kopie»), its Lager record `$ref` . «lager»
     */
    public function copy(int $thing, ?int $lager, Table $lagerRecords, array $sources, ?string $label, ?array $own = null, string $ref = 'kopie'): array
    {
        $s       = $this->structure;
        $changes = [['op' => 'duplicate_record', 'ref' => $ref, 'record' => (string) $thing]];

        if ($label !== null && trim($label) !== '') {
            $changes[] = ['op' => 'set_values', 'record' => '@' . $ref, 'values' => [(string) $s->field('label') => trim($label)]];
        }

        // F27: a copy is a material the stock knows, like its original — with a Lager record even where the original had none.
        if ($lager === null || ! $lagerRecords->has($lager)) {
            $input = $own === null || $own === [] ? LagerInput::none() : new LagerInput(false, null, null, null, $own);

            return [...$changes, ...(new LagerChanges($s))->save('@' . $ref, null, $input, $ref . 'lager')];
        }

        $id    = static fn (string $key): ?int => $s->hasField($key) && ($v = $lagerRecords->first($lager, $s->field($key))) !== null && (int) $v > 0 ? (int) $v : null;
        $min   = $lagerRecords->first($lager, $s->field('lager_min'));
        $input = new LagerInput(
            $lagerRecords->first($lager, $s->field('lager_single')) === '1',
            $id('lager_use'),
            $id('lager_location'),
            $min === null || $min === '' ? null : (int) $min,
            $own ?? array_map(static fn (SourceRow $row): SourceRow => new SourceRow(null, $row->firm, '', $row->content), $sources),
            $id('lager_unit'),
            $id('lager_prefix'),
            // D-1360: the copy keeps every Standard-Lagerort, in order.
            $s->hasField('lager_location') ? array_values(array_slice(array_filter(array_map('intval', $lagerRecords->all($lager, $s->field('lager_location')))), 1)) : [],
        );

        return [...$changes, ...(new LagerChanges($s))->save('@' . $ref, null, $input, $ref . 'lager')];
    }
}
