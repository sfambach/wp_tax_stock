<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Screen;

/**
 * Logistik › Stammdaten › Gesamtbaum (D-1610, D-1666; Design-Crawl 09.12.2026, his words «Der Gesamtbaum … weiß gar nicht, wo der
 * verblieben ist»): the overview of every data branch — model, compositions, constants — in the big tree with the data view, one
 * tab per branch. Each record opens on its detail page (Datensatz); no link here leads to the modeller.
 *
 * ```mermaid
 * flowchart LR
 *   T["Reiter = Datenast"] --> B["großer Baum (D-1610)"]
 *   B --> D["Reiter Daten: Sätze des Knotens"]
 *   D -->|"Auge"| R["Datensatz (D-1666)"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1610, D-1666
 */
final class WholeTreePage
{
    public const PAGE = Pages::WHOLE_TREE;

    /** The page at one branch, opened at `$node` where it is given. */
    public static function url(int $branch = 0, int $node = 0): string
    {
        return add_query_arg(array_filter([
            'page'         => self::PAGE,
            'taxmod_scope' => $branch > 0 ? (string) $branch : '',
            'taxmod_node'  => $node > 0 && $node !== $branch ? (string) $node : '',
        ]), admin_url('admin.php'));
    }

    /** The page at the branch a node lies in, opened there; empty where the node lies in no data branch. */
    public static function nodeUrl(int $node): string
    {
        $branch = $node > 0 ? \Taxmod\WordPress\ModelDoor::shared()->branchOf($node) : 0;

        return $branch > 0 ? self::url($branch, $node) : '';
    }

    public function render(): string
    {
        // Only a notice is drawn here; the tree itself is the modeller's node page in this template (D-1610).
        $page = static fn (string $body): string => Screen::settings(__('Gesamtbaum', 'taxmod-stock'), '', '', $body, (string) TAXMOD_STOCK_VERSION, __('Logistik', 'taxmod-stock'));
        $door = \Taxmod\WordPress\ModelDoor::shared();

        if (! method_exists($door, 'dataBranches')) {
            return $page('<div class="notice notice-warning inline"><p>' . esc_html__('Der Taxonomy Modeller ist zu alt für den Gesamtbaum.', 'taxmod-stock') . '</p></div>');
        }

        $branches = $door->dataBranches();
        $asked    = absint(wp_unslash((string) ($_GET['taxmod_scope'] ?? $_GET['tab'] ?? '0')));
        $root     = isset($branches[$asked]) ? $asked : (int) array_key_first($branches);
        $html     = $root > 0 ? (string) apply_filters('taxmod_node_screen', '', $root, self::PAGE) : '';

        return $html !== ''
            ? $html
            : $page('<div class="notice notice-warning inline"><p>' . esc_html__('Der Gesamtbaum braucht das Recht «Modell» und einen Taxonomy Modeller ab 0.2.360.', 'taxmod-stock') . '</p></div>');
    }
}
