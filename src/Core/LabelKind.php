<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The letter in front of the id on a stock label: what the scanned code opens (D-1032, D-1223). Moved here from the
 * modeller (D-1632); the module registers the letters through the filter `taxmod_label_kinds`.
 *
 * @see wp-taxonomy-modeler docs/pakete/etikettenarten/umzug.md
 */
enum LabelKind: string
{
    case Place = 'O';
    case Material = 'M';
    case Copy = 'E';
    case Box = 'K';
    /** D-1223: a stock lot — one batch of one material. */
    case Lot = 'P';

    public function code(int $id): string
    {
        return $this->value . '-' . $id;
    }
}
