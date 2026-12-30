<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use TaxmodStock\WordPress\InboundService;

/**
 * Stefan 30.12.2026 («oben intern und unten Lieferant, dann ist eindeutig, für was der Link ist»): an order item or an order in a
 * table names itself in two lines — «intern» opens our own page, «Lieferant» the supplier's page (a new tab, {@see Link::to()}).
 * The one cell of every table with order items: material › purchasing, the order's page, goods in.
 */
final class TwoWayCell
{
    /** An order item: our page of it (Einkauf `kauf=<id>`), below its article number linked to the product at the platform. */
    public static function purchase(InboundService $inbound, int $purchase, ?int $order, string $word, string $article): string
    {
        $supplier = $article === '' || $order === null ? null : $inbound->productLink($order, $article);

        return self::of($word === '' ? '#' . $purchase : $word, PurchasePage::url(['kauf' => (string) $purchase]), $article, $supplier);
    }

    /** An order: our page of it in goods in, below its number linked to the order at the platform. */
    public static function order(InboundService $inbound, int $order, string $word = ''): string
    {
        $facts = $inbound->orderFacts($order);
        $word  = $word !== '' ? $word : implode(' · ', array_filter(['#' . $order, $facts['platform']]));

        return self::of($word, InboundPage::url(['order' => $order]), $facts['number'], $facts['link']);
    }

    /**
     * The two lines; a line without words is left out, a line without address stands as text. Tag and word (a text run is a grid
     * item too) are the grid's two columns (logistics-shell.css), with no wrapper of their own: the cell stands in every goods-in row (inbound-check ceiling).
     */
    public static function of(string $internal, ?string $internalUrl, string $supplier, ?string $supplierUrl): string
    {
        $line = static fn (string $tag, string $word, ?string $url): string => $word === '' ? ''
            : '<i>' . esc_html($tag) . '</i>' . ($url === null || $url === '' ? esc_html($word) : \Taxmod\WordPress\Admin\Link::to($url, $word));
        $lines = $line(__('internal', 'taxmod-stock'), $internal, $internalUrl) . $line(__('Supplier', 'taxmod-stock'), $supplier, $supplierUrl);

        return $lines === '' ? '' : '<span class="taxmod-stock-two-way">' . $lines . '</span>';
    }
}
