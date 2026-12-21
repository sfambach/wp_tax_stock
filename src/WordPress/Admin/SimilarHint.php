<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use TaxmodStock\Core\StockError;
use TaxmodStock\WordPress\StockService;

/**
 * D-1695 in the stock (Idealbild W1-06, item 4): before a material or a contact is made, its dialog shows the ones that look like
 * it — the same «Teilenummer», or a similar name — each a link to look at it first. Only a hint: «Anlegen» stays possible.
 *
 * ```mermaid
 * flowchart LR
 *   D["Dialog «Neues Material» / «Neuer Kontakt»"] -- "Name, Teilenummer" --> A["admin-post: taxmod_stock_similar"]
 *   A --> R["Modeller: taxmod/similar-records"]
 *   R --> L["«Ähnlich vorhanden»: Links"]
 * ```
 */
final class SimilarHint
{
    public const ACTION = 'taxmod_stock_similar';

    /** The «area» a hit is seen from: none, so every hit opens in the tab of its own area and the dialog stays. */
    private const FROM_DIALOG = 'dialog';

    /** Whether this page carries the hint's script already. */
    private static bool $scripted = false;

    /**
     * The place of the hint in a dialog: it asks when the dialog opens and as the name is typed.
     *
     * @param 'material'|'contact' $kind
     * @param string $nameInput the name of the dialog's input holding the name; empty when the name is fixed
     */
    public static function element(string $kind, string $nameInput = '', string $name = '', string $number = ''): string
    {
        $html = '<div class="taxmod-stock-similar" aria-live="polite" data-kind="' . esc_attr($kind) . '"'
            . ($nameInput === '' ? ' data-name="' . esc_attr($name) . '"' : ' data-name-input="' . esc_attr($nameInput) . '"')
            . ($number === '' ? '' : ' data-number="' . esc_attr($number) . '"') . '></div>';

        if (self::$scripted) {
            return $html;
        }

        self::$scripted = true;
        $url  = add_query_arg(['action' => self::ACTION, '_ajax_nonce' => wp_create_nonce(self::ACTION)], admin_url('admin-post.php'));
        $said = ['identifier' => __('same part number', 'taxmod-stock'), 'name' => __('similar name', 'taxmod-stock'), 'head' => __('Something similar already exists, please check first:', 'taxmod-stock'),
            'tab' => __('opens in a new tab', 'taxmod-stock')];

        return $html . PageAssets::script('taxmod-stock-similarhint-script-1', '(function(){var url=' . wp_json_encode($url) . ',said=' . wp_json_encode($said) . ',wait;'
            . 'function nameOf(b){if(!b.dataset.nameInput){return b.dataset.name||"";}var d=b.closest(".taxmod-dialog-panel")||document,i=d.querySelector("[name=\"" + CSS.escape(b.dataset.nameInput) + "\"]");return i?i.value.trim():"";}'
            . 'function ask(b){var n=nameOf(b),m=b.dataset.number||"",k=n+"|"+m;if(b.dataset.asked===k){return;}b.dataset.asked=k;b.textContent="";b.classList.remove("notice","notice-warning","inline");if(n===""&&m===""){return;}'
            . 'fetch(url+"&kind="+encodeURIComponent(b.dataset.kind)+"&name="+encodeURIComponent(n)+"&number="+encodeURIComponent(m),{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(a){'
            . 'if(b.dataset.asked!==k||!a||!a.success||!a.data.length){return;}var p=document.createElement("p");p.textContent=said.head;var u=document.createElement("ul");'
            . 'a.data.forEach(function(h){var li=document.createElement("li"),l=document.createElement("a");l.href=h.url;l.textContent=h.title;if(h.target){l.target=h.target;l.rel="noopener";l.title=said.tab;l.textContent=h.title+" ↗";}li.appendChild(l);li.appendChild(document.createTextNode(" · "+(said[h.reason]||h.reason)));u.appendChild(li);});'
            . 'b.classList.add("notice","notice-warning","inline");b.appendChild(p);b.appendChild(u);}).catch(function(){});}'
            . 'document.addEventListener("change",function(e){var t=e.target;if(t.classList&&t.classList.contains("taxmod-dialog-switch")&&t.checked){var d=t.parentNode;(d?d.querySelectorAll(".taxmod-stock-similar"):[]).forEach(ask);}});'
            . 'document.addEventListener("input",function(e){var t=e.target;if(!t.name){return;}clearTimeout(wait);wait=setTimeout(function(){document.querySelectorAll(".taxmod-stock-similar[data-name-input]").forEach(function(b){if(b.dataset.nameInput===t.name){ask(b);}});},400);});'
            . '})();');
    }

    /** Capability, nonce, then the modeller's answer with the address of each hit; read only. */
    public function answer(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::ACTION);

        $kind   = sanitize_key((string) ($_GET['kind'] ?? '')) === 'contact' ? 'contact' : 'material';
        $name   = trim(sanitize_text_field(wp_unslash((string) ($_GET['name'] ?? ''))));
        $number = trim(str_replace("\u{00A0}", ' ', sanitize_text_field(wp_unslash((string) ($_GET['number'] ?? '')))));

        try {
            $hits = (new StockService())->similarRecords($kind, mb_substr($name, 0, 200), mb_substr($number, 0, 100));
        } catch (StockError $e) {
            wp_send_json_error(['message' => Messages::of($e)]);
        }

        // Links on material go to the Logistik module, never to page=taxmod.
        $urlOf = static fn (array $h): string => $kind === 'contact' ? ContactsPage::url(['tab' => (string) $h['node'], 'kontakt' => (string) $h['record']]) : StockPage::thingUrl($h['record'], 'bestand');

        wp_send_json_success(array_map(static fn (array $h): array => [
            'title'  => $h['title'],
            'reason' => $h['reason'],
            'url'    => $urlOf($h),
            // Nacht-Review 12.12. (lager-stockpage Nr. 9): a hit is opened out of an open dialog and never replaces its page —
            // seen from no area of its own, it lands in the tab of its area (the shared link's reckoning, D-1680).
            'target' => \Taxmod\WordPress\Admin\Link::target($urlOf($h), self::FROM_DIALOG),
        ], $hits));
    }
}
