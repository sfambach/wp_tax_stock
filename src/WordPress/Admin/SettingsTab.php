<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Table;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Structure;
use TaxmodStock\WordPress\StockService;

/**
 * The module's tab on Taxonomy Modeller › Configuration (D-945): which nodes and fields hold the Stock tables. The business
 * settings moved into the stock interface ({@see SettingsPage}, D-1085).
 *
 * The modeller draws the tab, checks capability and nonce, and calls {@see save()}; the ids are pasted as JSON
 * (`structure-live.json` holds those of fambach.net) rather than guessed from node names.
 */
final class SettingsTab
{
    public const SLUG   = 'stock';
    private const ERROR = 'taxmod_stock_settings_error';

    /**
     * @param array<string, array<string, mixed>> $tabs
     * @return array<string, array<string, mixed>>
     */
    public static function register(array $tabs): array
    {
        $tab = new self();

        return $tabs + [self::SLUG => [
            'title'   => __('Warehouse', 'taxmod-stock'),
            'render'  => $tab->render(...),
            'save'    => $tab->save(...),
            // D-968: the modeller shows each module's version under the tab bar.
            'version' => defined('TAXMOD_STOCK_VERSION') ? (string) TAXMOD_STOCK_VERSION : '',
        ]];
    }

    public function render(): string
    {
        $html  = '';
        $error = get_transient(self::ERROR . get_current_user_id());

        if (is_string($error) && $error !== '') {
            delete_transient(self::ERROR . get_current_user_id());
            $html .= '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
        }

        $raw = get_option(StockService::OPTION, []);

        $html .= Screen::title(__('Stock structure ids', 'taxmod-stock'))
            . '<p>' . esc_html__('The ids of the nodes, fields and values in which the stock writes its records.', 'taxmod-stock') . '</p>'
            . '<p><label for="taxmod-stock-structure"><strong>' . esc_html__('Take structure as JSON', 'taxmod-stock') . '</strong></label><br>'
            . ListPage::field(InputKind::Code, 'taxmod_stock_structure', '', ['id' => 'taxmod-stock-structure', 'rows' => '12']) . '</p>';

        if (is_array($raw) && $raw !== [] && empty($raw['fields']['purchase_model'])) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html__('Goods in needs fields.purchase_model (the field «Model» of the order items). Please insert the structure from structure-live.json again.', 'taxmod-stock') . '</p></div>';
        }

        $rows = [];

        foreach (is_array($raw) ? $raw : [] as $group => $ids) {
            foreach (is_array($ids) ? $ids : [] as $key => $id) {
                $rows[] = ['<code>' . esc_html($group . '.' . $key) . '</code>', esc_html((string) $id)];
            }
        }

        $html .= Table::plain([[__('Key', 'taxmod-stock')], ['Id']], $rows);

        // D-1085: the business settings live in Logistik › Einstellungen; this tab keeps only the technical structure.
        return $html . '<p>' . esc_html__('Branches without material, put-away by type, test after goods in and the tab view are now under Logistics › Settings › Basic settings.', 'taxmod-stock')
            . ' ' . \Taxmod\WordPress\Admin\Link::to(SettingsPage::url(), __('To the basic settings', 'taxmod-stock')) . '</p>';
    }

    /** @param array<string, mixed> $post already unslashed by the modeller */
    public function save(array $post): void
    {
        $json = trim((string) ($post['taxmod_stock_structure'] ?? ''));

        if ($json === '') {
            return;
        }

        $decoded = json_decode($json, true);

        try {
            if (! is_array($decoded)) {
                throw StockError::notConfigured('JSON');
            }

            update_option(StockService::OPTION, Structure::fromArray($decoded)->toArray(), false);
        } catch (StockError $e) {
            set_transient(self::ERROR . get_current_user_id(), Messages::of($e), 60);
        }
    }
}
