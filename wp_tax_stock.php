<?php declare(strict_types=1);

/**
 * Plugin Name:       Taxmod Stock
 * Description:       Stock keeping for the Taxonomy Modeller: stock count, goods receipt, consumption, stock list.
 * Version: 1.0.1-beta1
 * Requires at least: 6.4
 * Requires PHP:      8.2
 * Author:            Stefan Fambach (SteFam), Claude (Anthropic AI)
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       taxmod-stock
 * GitHub Plugin URI: sfambach/wp_tax_stock
 * Primary Branch:    main
 */

if (! defined('ABSPATH')) {
    exit;
}

// F20 (D-1500): the source texts are English; the German comes from languages/. The path is known from the start, so a
// text asked for early is German too; WordPress loads the file on first use.
add_action('plugins_loaded', static fn () => load_plugin_textdomain('taxmod-stock', false, dirname(plugin_basename(__FILE__)) . '/languages'), 0);

define('TAXMOD_STOCK_VERSION', '1.0.1-beta1');

$taxmodStockAutoloader = __DIR__ . '/vendor/autoload.php';

if (! is_readable($taxmodStockAutoloader)) {
    add_action('admin_notices', static function (): void {
        echo '<div class="notice notice-error"><p>' . esc_html__('Taxmod Stock: vendor/autoload.php is missing — please install the release package.', 'taxmod-stock') . '</p></div>';
    });

    return;
}

require $taxmodStockAutoloader;

TaxmodStock\WordPress\Plugin::boot();
