<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * The letter in front of the id of a stock object — on its label, on the screen and in the scan (D-1032, D-1223, D-1703). Moved
 * here from the modeller (D-1632); the module registers the letters through the filter `taxmod_label_kinds`, and this enum is
 * the one place that names them in this module.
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
    /** D-1703: an order in the goods receipt (Wareneingang) — the number shown and scanned, no label is printed for it. */
    case Order = 'W';
    /** D-1703: a purchase, one line of an order. */
    case Purchase = 'B';
    /** Plan 2.0 B9 (provisional): one stored place stock row — material at one place, of one lot; the place stays out of the text. */
    case PlaceStock = 'S';

    public function code(int $id): string
    {
        return $this->value . '-' . $id;
    }
}
