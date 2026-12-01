<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\ListPage;
use TaxmodStock\WordPress\StockService;

/**
 * Logistik › Einstellungen › Feldkatalog (D-1555): the modeller's branch «Data Types» as the modeller's node page, scoped to that
 * branch and drawn in this template (D-1574) — the tree over the whole page, a node's data view beside it, no move (D-1610).
 *
 * ```mermaid
 * flowchart LR
 *   K["ModelDoor::catalogue"] -->|"Ast der Grundtypen"| F["taxmod_node_screen (Gastgeber Feldkatalog)"]
 *   F --> B["großer Baum"] -->|"Klick"| D["Reiter «Daten»"]
 * ```
 *
 * ⚠️ *Creating an element happens in the tree, where similar ones are shown first (D-1555, U3); which acts the tree offers here
 * says the Lager's `taxmod_node_screen_options` (D-1610).*
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1553, D-1555, D-1610
 */
final class FieldCataloguePage
{
    public const PAGE = Pages::FIELD_CATALOGUE;

    public function __construct(private readonly StockService $stock = new StockService())
    {
    }

    public function render(): string
    {
        $page    = static fn (string $body): string => ListPage::page(__('Feldkatalog', 'taxmod-stock'), [], [['html' => $body]], (string) TAXMOD_STOCK_VERSION);
        $entries = $this->stock->fieldCatalogue();
        // The branch the base types stand in — the modeller's «Data Types»; its id is the modeller's, never written here.
        $base    = array_values(array_filter($entries, static fn (array $entry): bool => $entry['role'] === 'base_type'));
        $root    = $base === [] ? 0 : (int) $base[0]['parent'];

        if ($root <= 0) {
            return $page('<div class="notice notice-warning inline"><p>' . esc_html__('Der Modeller kennt noch keinen Feldkatalog.', 'taxmod-stock') . '</p></div>');
        }

        $html = (string) apply_filters('taxmod_node_screen', '', $root, self::PAGE);

        return $html !== ''
            ? $html
            : $page('<div class="notice notice-warning inline"><p>' . esc_html__('Der Feldkatalog braucht das Recht, das Modell zu gestalten.', 'taxmod-stock') . '</p></div>');
    }
}
