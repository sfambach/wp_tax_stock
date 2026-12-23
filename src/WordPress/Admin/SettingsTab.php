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

        $html .= $this->aiSection() . $this->notifySection();

        // D-1085: the business settings live in Logistik › Einstellungen; this tab keeps only the technical structure.
        return $html . '<p>' . esc_html__('Branches without material, put-away by type, test after goods in and the tab view are now under Logistics › Settings › Basic settings.', 'taxmod-stock')
            . ' ' . \Taxmod\WordPress\Admin\Link::to(SettingsPage::url(), __('To the basic settings', 'taxmod-stock')) . '</p>';
    }

    /** Stage 1.6: the AI's key (sealed, never shown again), model and monthly limit; a limit of 0 keeps it off. */
    private function aiSection(): string
    {
        $ai     = \TaxmodStock\WordPress\Ai\Assistant::settings();
        $budget = \TaxmodStock\WordPress\Ai\Assistant::budget();
        $field  = static fn (string $label, string $control): string => '<p><label><strong>' . esc_html($label) . '</strong><br>' . $control . '</label></p>';

        return Screen::title(__('AI help', 'taxmod-stock'))
            . '<p>' . esc_html__('Suggestions only; nothing is written without your confirmation. Off while there is no key or the monthly limit is 0.', 'taxmod-stock') . ' '
            . esc_html(sprintf(/* translators: 1: spent, 2: limit */ __('This month: %1$s of %2$s €.', 'taxmod-stock'), ListPage::number($budget->spent()), ListPage::number($ai['limit']))) . '</p>'
            . $field(__('Key', 'taxmod-stock'), ListPage::field(InputKind::Secret, 'taxmod_stock_ai_key', '', ['autocomplete' => 'off', 'placeholder' => \TaxmodStock\WordPress\Ai\Assistant::hasKey() ? __('stored — enter a new one to replace it', 'taxmod-stock') : '']))
            . '<p><label>' . ListPage::field(InputKind::Tick, 'taxmod_stock_ai_forget', '1') . ' ' . esc_html__('Forget the stored key', 'taxmod-stock') . '</label></p>'
            . $field(__('Model', 'taxmod-stock'), ListPage::field(InputKind::Line, 'taxmod_stock_ai[model]', $ai['model']))
            // Plan 2.0 72/B4: the queue for a service on Earth — only a fallback unless chosen alone.
            . '<fieldset><legend><strong>' . esc_html__('Way of asking', 'taxmod-stock') . '</strong></legend>'
            . ListPage::field(InputKind::Choice, 'taxmod_stock_ai[route]', $ai['route'], ['lines' => true, 'choices' => [
                'api'      => __('API only', 'taxmod-stock'),
                'fallback' => __('API; when it is off or fails, the queue for the service on Earth', 'taxmod-stock'),
                'queue'    => __('Only the queue for the service on Earth', 'taxmod-stock'),
            ]]) . '</fieldset>'
            . ($ai['route'] === 'api' ? '' : '<p class="description">' . esc_html(vsprintf(/* translators: 1: open questions, 2: claimed ones */ __('Queue: %1$d waiting, %2$d being answered. Setup of the Earth service: docs/ai-queue-earth.md in the stock plugin.', 'taxmod-stock'), array_values(array_slice(\TaxmodStock\WordPress\Ai\Assistant::queueCounts(), 0, 2)))) . '</p>')
            . $field(__('Monthly limit (€)', 'taxmod-stock'), ListPage::field(InputKind::Line, 'taxmod_stock_ai[limit]', ListPage::number($ai['limit']), ['size' => 6]))
            . $field(__('Price per million tokens in / out (€)', 'taxmod-stock'), ListPage::field(InputKind::Line, 'taxmod_stock_ai[price_in]', ListPage::number($ai['price_in']), ['size' => 6])
                . ' / ' . ListPage::field(InputKind::Line, 'taxmod_stock_ai[price_out]', ListPage::number($ai['price_out']), ['size' => 6]));
    }

    /** Stage 1.7: the Home Assistant webhook (sealed, never shown again) and which events go there. */
    private function notifySection(): string
    {
        $on    = \TaxmodStock\WordPress\Notify\HomeAssistant::events();
        $ticks = '';

        foreach (\TaxmodStock\WordPress\Notify\HomeAssistant::EVENTS as $key => $name) {
            $ticks .= '<p><label>' . ListPage::field(InputKind::Tick, 'taxmod_stock_notify[events][]', $key, ['checked' => in_array($key, $on, true)]) . ' ' . esc_html(__($name, 'taxmod-stock')) . '</label></p>';
        }

        return Screen::title(__('Home Assistant messages', 'taxmod-stock'))
            . '<p>' . esc_html__('Each ticked event is sent as JSON (event, title, message, url) to one Home Assistant webhook; an automation there decides what happens. Off while no webhook is stored.', 'taxmod-stock') . '</p>'
            . '<p><label><strong>' . esc_html__('Webhook address', 'taxmod-stock') . '</strong><br>' . ListPage::field(InputKind::Secret, 'taxmod_stock_notify_url', '', ['autocomplete' => 'off', 'placeholder' => \TaxmodStock\WordPress\Notify\HomeAssistant::hasUrl() ? __('stored — enter a new one to replace it', 'taxmod-stock') : 'https://…/api/webhook/…']) . '</label></p>'
            . '<p><label>' . ListPage::field(InputKind::Tick, 'taxmod_stock_notify_forget', '1') . ' ' . esc_html__('Forget the stored webhook', 'taxmod-stock') . '</label></p>'
            . $ticks;
    }

    /** @param array<string, mixed> $post already unslashed by the modeller */
    public function save(array $post): void
    {
        if (is_array($post['taxmod_stock_ai'] ?? null)) {
            if (! empty($post['taxmod_stock_ai_forget'])) {
                \TaxmodStock\WordPress\Ai\Assistant::forgetKey();
            }

            \TaxmodStock\WordPress\Ai\Assistant::save($post['taxmod_stock_ai'], (string) ($post['taxmod_stock_ai_key'] ?? ''));
        }

        if (is_array($post['taxmod_stock_notify'] ?? null) || isset($post['taxmod_stock_notify_url'])) {
            if (! empty($post['taxmod_stock_notify_forget'])) {
                \TaxmodStock\WordPress\Notify\HomeAssistant::forget();
            }

            \TaxmodStock\WordPress\Notify\HomeAssistant::save(array_values((array) ($post['taxmod_stock_notify']['events'] ?? [])), (string) ($post['taxmod_stock_notify_url'] ?? ''));
        }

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
