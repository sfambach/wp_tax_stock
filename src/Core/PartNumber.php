<?php declare(strict_types=1);

namespace TaxmodStock\Core;

/**
 * Stage 2.0 item 75 (provisional): the part number in what was typed for «Neues Material aus Teilenummer» — a bare number, or a
 * shop link whose path or query names it (LCSC C-number, Mouser ProductDetail, DigiKey detail, Reichelt/TME/Farnell last segment).
 * Reads only the text, asks no shop.
 */
final class PartNumber
{
    public static function of(string $typed): string
    {
        $typed = trim($typed);

        if ($typed === '' || ! preg_match('~^https?://~i', $typed)) {
            return $typed;
        }

        $url   = (string) parse_url($typed, PHP_URL_PATH);
        $query = [];
        parse_str((string) parse_url($typed, PHP_URL_QUERY), $query);

        // LCSC/JLCPCB: the C-number anywhere in the link.
        if (preg_match('~(?:^|[^A-Za-z0-9])(C\d{3,})(?![0-9])~', $url, $m)) {
            return $m[1];
        }

        // Zwischenlauf 4: Reichelt names the article as ?ARTICLE=<id> (its path ends in «index.html») — keys read case-blind.
        $query = array_change_key_case($query, CASE_LOWER);

        foreach (['pn', 'partnumber', 'q', 'keyword', 'searchterm', 'article'] as $key) {
            if (is_string($query[$key] ?? null) && trim($query[$key]) !== '') {
                return trim($query[$key]);
            }
        }

        $segments = array_values(array_filter(array_map('rawurldecode', explode('/', $url)), static fn (string $s): bool => $s !== ''));

        // DigiKey: /products/detail/<maker>/<number>/<digikey id>.
        $detail = array_search('detail', $segments, true);

        if ($detail !== false && isset($segments[$detail + 2])) {
            return $segments[$detail + 2];
        }

        // Mouser: /ProductDetail/<maker>/<number>, others: the last segment without .html and a trailing shop id.
        $last = (string) end($segments);
        $last = (string) preg_replace('~\.(html?|php)$~i', '', $last);

        return trim((string) preg_replace('~-p\d+$~i', '', $last));
    }
}
