<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use TaxmodStock\Core\StockList;
use Taxmod\WordPress\Admin\ListPage;

/**
 * The material search of the stock (D-1385): on the page «Bestand» opens it jumps to a material's stock; as a building block
 * in another module's dialog (D-1387) it picks a material, then a place and a quantity, and hands them on as fields and as
 * an event. The matching is the server's (D-1378, D-1287), so the script holds no copy of its rules.
 *
 * ```mermaid
 * flowchart LR
 *   T["typing"] --> H["hits: preferred first, then the search, each with stock"]
 *   H -->|page| J["open the material's stock"]
 *   H -->|picker| P["places of the material with free pieces"] --> Q["place + quantity"] --> E["fields + event taxmod-stock-material-picked"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1385, D-1387
 */
final class MaterialPicker
{
    /** D-1387: `apply_filters('taxmod_stock_material_picker', '', ['key' => …, 'name' => …, 'term' => …, 'preferred' => [id, …], 'except' => box])` → the picker's HTML. */
    public const FILTER = 'taxmod_stock_material_picker';

    /** D-1387: admin-post action answering the free places of one material. */
    public const PLACES = 'taxmod_stock_picker_places';

    /** The event a picker sends on its root when a material, a place and a quantity are taken. */
    public const EVENT = 'taxmod-stock-material-picked';

    private static bool $assets = false;

    /** D-1385: the search on the page of «Bestand», below its tiles; a hit opens that material's stock. */
    public static function page(bool $stock = false): string
    {
        // His word 2026-11-20 20:23: «die Suche im Bestand soll im Bestand bleiben» — from «Bestand» the list keeps to what is in
        // stock and shows the lots ({@see StockPage::asksStock()}); from «Stammdaten» it stays the material list.
        return '<form class="taxmod-material-search is-page" role="search" method="get" action="' . esc_url(admin_url('admin.php')) . '" data-mode="jump"' . self::data([]) . '>'
            . '<input type="hidden" name="page" value="' . esc_attr(Pages::STOCK) . '"><input type="hidden" name="tab" value="material">'
            . ($stock ? '<input type="hidden" name="filter" value="' . esc_attr(StockList::IN_STOCK) . '"><input type="hidden" name="' . esc_attr(StockPage::ASKS_STOCK) . '" value="1">' : '')
            . self::field('taxmod-material-search', 's', '', __('Find material', 'taxmod-stock'), true)
            . self::hint() . '</form>' . self::assets();
    }

    /** D-1619: the picker opens the modeller's one tree dialog itself — a module draws no dialog of its own around it. */
    public const OPENS_TREE = true;

    /**
     * D-1387, D-1619: «Aus Bestand wählen» — a button that opens the modeller's one tree dialog with this use's options: the chips
     * on top (D-1590 (3), each removable), the round search, the tree; each hit shows where it lies free and a place is chosen
     * (Stefan 30.11. 19:34 «ein Bestand besteht ja aus Material, Ort»). The chosen values travel as `{name}[thing]` and
     * `{name}[place]`; the event {@see self::EVENT} carries them with the words shown. The amount is the module's (D-1602).
     *
     * D-1582: `within` (the project of an order) also offers that project's boxes. `ok`: the word of a confirming button in the
     * dialog (a use that books); without it a chosen stock is taken at once. `label`, `title`: the button's and the dialog's words.
     *
     * Stefan 30.12. «Wie viel Stück würde er hier denn ins Gebinde buchen? … Da sollten wir eine Zahl angeben»: `quantity` (with
     * `unit`) — a use that books an amount has it shown prefilled in the dialog beside its button; what stands there travels as
     * `{name}[quantity]` (from Modeller {@see \TaxmodStock\WordPress\Plugin::BROWSE_QUANTITY_MODELLER}).
     *
     * @param array{key?: string, name?: string, term?: string, chips?: list<string>, preferred?: list<int>, except?: int, within?: int, for?: int, ok?: string, label?: string, title?: string, quantity?: float, unit?: string} $args
     */
    public static function picker(array $args): string
    {
        if (! method_exists(\Taxmod\WordPress\Admin\RecordPick::class, 'browseButton')) {
            return '';
        }

        $key       = sanitize_key((string) ($args['key'] ?? '')) ?: 'p' . wp_rand(1000, 999999);
        $name      = preg_replace('/[^A-Za-z0-9_\[\]-]/', '', (string) ($args['name'] ?? 'taxmod_pick_' . $key)) ?: 'taxmod_pick_' . $key;
        $preferred = array_values(array_filter(array_map('absint', is_array($args['preferred'] ?? null) ? $args['preferred'] : [])));
        $id        = 'taxmod-material-pick-' . $key;
        $term      = sanitize_text_field((string) ($args['term'] ?? ''));
        $chips     = is_array($args['chips'] ?? null) ? array_values(array_filter(array_map(static fn (mixed $chip): string => sanitize_text_field((string) $chip), $args['chips']) /* mixed: a caller's list, made strings here */, static fn (string $chip): bool => $chip !== ''))
            : \TaxmodStock\WordPress\StockService::searchChips()->of($term);
        // E45: `for` names the order that asks — its own reservations count as free for it.
        $where     = ['where' => 1, 'except' => absint($args['except'] ?? 0), 'within' => absint($args['within'] ?? 0), 'for' => absint($args['for'] ?? 0)];
        $address   = static fn (string $action, array $more): string => add_query_arg(array_filter(['action' => $action, '_ajax_nonce' => wp_create_nonce($action)] + $more), admin_url('admin-post.php'));
        $amount    = isset($args['quantity']) && self::takesQuantity((string) \Taxmod\WordPress\Plugin::VERSION) ? \Taxmod\Core\Renderer\DecimalText::stored(max(0.0, (float) $args['quantity'])) : null;

        return '<div class="taxmod-material-search is-picker" id="' . esc_attr($id) . '" data-key="' . esc_attr($key) . '">'
            . \Taxmod\WordPress\Admin\RecordPick::browseButton((string) ($args['label'] ?? __('Choose from stock', 'taxmod-stock')), $chips, array_filter([
                'search' => $address(StockPage::THING_SEARCH, ['stock' => 1, 'preferred' => implode(',', $preferred)] + $where),
                'branch' => $address(StockPage::THING_BRANCH, $where),
                'choose' => 'stock',
                'ok'     => sanitize_text_field((string) ($args['ok'] ?? '')),
                // D-1387: a plain name is no chip — it stays the dialog's search text.
                'term'   => $chips === [] ? $term : '',
                'title'  => sanitize_text_field((string) ($args['title'] ?? __('Choose stock', 'taxmod-stock'))),
            ] + ($amount === null ? [] : ['quantity' => $amount, 'quantity-word' => __('Quantity', 'taxmod-stock'), 'unit' => sanitize_text_field((string) ($args['unit'] ?? ''))])), __('Find and choose stock in the tree', 'taxmod-stock'))
            . self::words()
            . '<p class="taxmod-material-search-chosen" hidden></p>'
            . '<input type="hidden" class="taxmod-material-search-out" data-part="thing" name="' . esc_attr($name . '[thing]') . '">'
            . '<input type="hidden" class="taxmod-material-search-out" data-part="place" name="' . esc_attr($name . '[place]') . '">'
            . ($amount === null ? '' : '<input type="hidden" class="taxmod-material-search-out" data-part="quantity" name="' . esc_attr($name . '[quantity]') . '" value="' . esc_attr($amount) . '">')
            . '</div>' . self::assets();
    }

    /** D-1422: whether this modeller's tree dialog shows and sends a quantity ({@see \TaxmodStock\WordPress\Plugin::BROWSE_QUANTITY_MODELLER}). */
    public static function takesQuantity(string $modeller): bool
    {
        return version_compare($modeller, \TaxmodStock\WordPress\Plugin::BROWSE_QUANTITY_MODELLER, '>=');
    }

    /** The stock's words for the tree dialog (its nodes, «Nichts gefunden», failures) — once per page. */
    private static function words(): string
    {
        static $drawn = false;

        if ($drawn) {
            return '';
        }

        $drawn = true;

        return (new StockPage())->browseWords();
    }

    /**
     * D-1387: the filter behind {@see self::FILTER} — an answer another callback gave stays.
     *
     * @param mixed $previous `mixed`: whatever another callback handed on
     * @param mixed $args     `mixed`: checked here
     */
    public static function filter(mixed $previous, mixed $args): string
    {
        if (is_string($previous) && $previous !== '') {
            return $previous;
        }

        return current_user_can(\Taxmod\WordPress\Rights::VIEW) ? self::picker(is_array($args) ? $args : []) : '';
    }

    /**
     * D-1387: admin-post handler — the free places of one material, most pieces first: capability → nonce → validate → act.
     */
    public static function placesAnswer(): void
    {
        if (! current_user_can(\Taxmod\WordPress\Rights::VIEW)) {
            wp_send_json_error([], 403);
        }

        Acts::ajaxNonce(self::PLACES);
        $thing = absint($_GET['thing'] ?? 0);

        if ($thing <= 0) {
            wp_send_json_error([], 400);
        }

        $stock  = new \TaxmodStock\WordPress\StockService();
        $free   = $stock->freeStockByPlace([$thing], absint($_GET['except'] ?? 0), absint($_GET['within'] ?? 0), absint($_GET['for'] ?? 0))[$thing] ?? [];
        $places = $stock->places();
        arsort($free);
        // D-1398: pieces of a strip counted in pins — per place the strips the cut opens; a place they do not fit says so.
        $pieces = absint($_GET['pieces'] ?? 0);
        $strips = $pieces > 0 ? $stock->stripsToOpen($thing, array_keys($free), $pieces, absint($_GET['piece'] ?? 0)) : [];
        $cut    = $pieces > 0 && $stock->packsOf([$thing]) !== [];
        // D-1500, Prüftor 20.11.: the unit is shown beside the quantity; the server books in the material's unit, never in this word.
        // ⚠️ *Stefan 21.11. 15:08 «Mengenfeld schon wieder ohne Einheit, dafür Übernehmen dahinter»: with nothing free there is no row to
        // carry the unit and nothing to take — the script hides «Menge … Übernehmen» then and only says where nothing lies.*
        $unit   = $stock->unitWords([$thing])[$thing] ?? '';

        wp_send_json_success(array_map(static fn (int $place, float $quantity): array => [
            'place'    => $place,
            'unit'     => $unit,
            'path'     => (string) ($places[$place] ?? '#' . $place),
            'quantity' => ListPage::number($quantity),
        ] + ($cut ? ['strips' => $strips[$place] ?? 0] : []), array_keys($free), array_values($free)));
    }

    /**
     * @param list<int>          $preferred
     * @param array<string, int> $where the picker's hits also say where they lie free, with the rules of its places
     */
    private static function data(array $preferred, array $where = []): string
    {
        $hits = add_query_arg(array_filter(['action' => StockPage::THING_SEARCH, '_ajax_nonce' => wp_create_nonce(StockPage::THING_SEARCH), 'stock' => '1',
            'preferred' => implode(',', $preferred)] + $where), admin_url('admin-post.php'));

        return ' data-hits="' . esc_url($hits) . '" data-unit="' . esc_attr__('pcs', 'taxmod-stock') . '" data-none="' . esc_attr__('No material found', 'taxmod-stock') . '"'
            . ' data-preferred-label="' . esc_attr__('Preferred', 'taxmod-stock') . '" data-no-place="' . esc_attr__('Lies free nowhere in stock', 'taxmod-stock') . '"'
            // Stefan 01.12. 08:29 «sollte eigentlich eine ganze Menge Suchergebnisse finden»: a search the server refused looked like an
            // empty one; it now says so and offers to ask again.
            . ' data-loading="' . esc_attr__('Searching …', 'taxmod-stock') . '" data-failed="' . esc_attr__('Search failed — the server did not answer.', 'taxmod-stock') . '"'
            . ' data-retry="' . esc_attr__('Try again', 'taxmod-stock') . '"';
    }

    private static function field(string $id, string $name, string $value, string $title, bool $big): string
    {
        return '<label class="taxmod-material-search-title' . ($big ? '' : ' is-small') . '" for="' . esc_attr($id) . '">' . esc_html($title) . '</label>'
            . '<span class="taxmod-material-search-field"><span class="dashicons dashicons-search" aria-hidden="true"></span>'
            . '<input type="search" id="' . esc_attr($id) . '" class="taxmod-material-search-input"' . ($name === '' ? '' : ' name="' . esc_attr($name) . '"') . ' value="' . esc_attr($value) . '" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="' . esc_attr($id . '-hits') . '" aria-autocomplete="list" placeholder="' // G20: the Lager's one material search (D-1385), a combobox with hits below; no modeller field draws one.
            . esc_attr__('Find material …', 'taxmod-stock') . '">'
            . '<ul id="' . esc_attr($id . '-hits') . '" class="taxmod-material-search-hits" role="listbox" hidden></ul></span>';
    }

    private static function hint(): string
    {
        return '<p class="taxmod-material-search-hint">' . esc_html__('u = µ · ohm = Ω · * = any · number from the label (M-…)', 'taxmod-stock') . '</p>';
    }

    /** Style and script once per page, for every search and picker on it. */
    private static function assets(): string
    {
        if (self::$assets) {
            return '';
        }

        self::$assets = true;

        return PageAssets::style('taxmod-stock-materialpicker-style-1', ''
            . '.taxmod-material-search{position:relative;box-sizing:border-box}.taxmod-material-search.is-picker{display:flex;flex-direction:column}.taxmod-material-search.is-picker>.taxmod-material-search-chips{order:-1}'
            . '.taxmod-material-search.is-page{max-width:640px;margin:20px 0 8px;padding:16px 18px;background:#fff;border:1px solid #c3c4c7;border-radius:6px}'
            . '.taxmod-material-search-title{display:block;margin:0 0 10px;font-size:15px;font-weight:600}.taxmod-material-search-title.is-small{font-size:13px;margin-bottom:6px}'
            . '.taxmod-material-search-field{position:relative;display:block}'
            . '.taxmod-material-search-field .dashicons{position:absolute;left:12px;top:20px;transform:translateY(-50%);color:#8c8f94;pointer-events:none}'
            . '.taxmod-material-search input[type=search]{width:100%;box-sizing:border-box;padding:6px 12px 6px 38px;min-height:40px;font-size:15px;border-radius:20px}'
            . '.taxmod-material-search-hits{position:absolute;z-index:100;left:0;right:0;top:calc(100% + 4px);margin:0;max-height:22em;overflow-y:auto;background:#fff;border:1px solid #c3c4c7;border-radius:4px;box-shadow:0 4px 12px rgba(0,0,0,.15)}'
            . '.taxmod-material-search.is-picker .taxmod-material-search-hits{position:static;max-height:18em;box-shadow:none}'
            . '.taxmod-material-search-hits li{margin:0;border-bottom:1px solid #f0f0f1}.taxmod-material-search-hits li:last-child{border-bottom:0}'
            . '.taxmod-material-search-hits li.is-group{padding:4px 10px;font-size:11px;font-weight:600;text-transform:uppercase;color:#646970;background:#f6f7f7}'
            . '.taxmod-material-search-hits a{display:grid;grid-template-columns:1fr auto;gap:0 8px;padding:6px 10px;color:#1d2327;text-decoration:none}'
            . '.taxmod-material-search-hits .w{font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.taxmod-material-search-hits .q{color:#007017;white-space:nowrap}'
            . '.taxmod-material-search-hits .q.is-zero{color:#8c8f94}.taxmod-material-search-hits .m{grid-column:1/-1;font-size:12px;color:#646970}'
            . '.taxmod-material-search-hits li.is-active a,.taxmod-material-search-hits a:hover{background:#f0f6fc}.taxmod-material-search-hits li.is-node{padding:5px 10px;font-weight:600;color:#1d2327;background:#f6f7f7;cursor:pointer;user-select:none}.taxmod-material-search-hits li.is-node .t{color:#646970}.taxmod-material-search-hits li.is-chosen a{background:#f0f6fc;box-shadow:inset 3px 0 0 #2271b1}.taxmod-material-search-hits .m.is-where{display:flex;flex-wrap:wrap;gap:4px;padding:0 10px 6px;color:#646970}.taxmod-material-search-stock{border:1px solid #c3c4c7!important;border-radius:12px;padding:1px 8px!important;background:#fff!important;text-decoration:none!important;cursor:pointer}.taxmod-material-search-stock.is-taken{border-color:#2271b1!important;background:#f0f6fc!important;box-shadow:inset 0 0 0 1px #2271b1}.taxmod-material-search-stocks{display:flex;flex-wrap:wrap;gap:4px;margin:0}.taxmod-material-search-hits .is-empty{padding:8px 10px;color:#646970}'
            . '.taxmod-material-search-tree .taxmod-record-quick{display:none}'
            . '.taxmod-material-search-chips{display:flex;flex-wrap:wrap;gap:4px;margin:6px 0 0}.taxmod-material-search-chips .button{min-height:26px;line-height:24px;padding:0 8px;border-radius:13px}'
            . '.taxmod-material-search-hint{margin:6px 4px 0;font-size:12px;color:#646970}'
            . '.taxmod-material-search-pick{margin-top:10px;padding:10px 12px;background:#f6f7f7;border-radius:4px}.taxmod-material-search-chosen{margin:0 0 8px;font-weight:600}'
            . '.taxmod-material-search-places{margin:0 0 8px}.taxmod-material-search-places legend{font-weight:600;margin-bottom:4px}.taxmod-material-search-places ul{margin:0}'
            . '.taxmod-material-search-msg{margin:4px 0 0;color:#b32d2e}.taxmod-material-search-hits li.is-empty{padding:6px 10px;color:#646970}.taxmod-material-search-hits li.is-failed{color:#b32d2e}.taxmod-material-search-msg:empty{display:none}'
            . '.taxmod-material-search-places li{margin:0 0 2px}.taxmod-material-search-places .n{color:#646970;margin-left:6px}'
            . '') . PageAssets::script('taxmod-stock-materialpicker-script-2', '(function(){if(window.taxmodMaterialSearch){return;}window.taxmodMaterialSearch=1;var ready=new WeakSet();'
            . 'function el(t,c,x){var e=document.createElement(t);if(c){e.className=c;}if(x!==undefined){e.textContent=x;}return e;}'
            . 'function num(v){return parseFloat(String(v).replace(",","."))||0;}'
            . 'function setup(root){if(ready.has(root)){return;}ready.add(root);var d=root.dataset,f=root.querySelector(".taxmod-material-search-input"),list=root.querySelector(".taxmod-material-search-hits"),'
            . 'pick=root.querySelector(".taxmod-material-search-pick"),bar=root.querySelector(".taxmod-material-search-chips"),chips=[],timer=null,ask=0,at=-1,rows=[],chosen=null,busy=false;try{chips=JSON.parse(d.chips||"[]")||[];}catch(e){chips=[];}'
            . 'function show(o){list.hidden=!o;f.setAttribute("aria-expanded",o?"true":"false");}'
            . 'function opts(){return Array.prototype.filter.call(list.children,function(li){return li.getAttribute("role")==="option";});}'
            . 'function mark(i){var o=opts();at=i;o.forEach(function(li,n){li.setAttribute("aria-selected",n===i?"true":"false");li.classList.toggle("is-active",n===i);});'
            . 'if(i>=0&&o[i]){f.setAttribute("aria-activedescendant",o[i].id);o[i].scrollIntoView({block:"nearest"});}else{f.removeAttribute("aria-activedescendant");}}'
            . 'function choose(h){if(d.mode!=="pick"){window.location.href=h.url;return;}chosen=h;opts().forEach(function(li,n){li.classList.toggle("is-chosen",rows[n]===h);});if(h.places&&h.places.length===1){take(h,h.places[0]);return;}places(h);}function take(h,p){chosen=h;var v={thing:h.id,place:p.place};root.querySelectorAll(".taxmod-material-search-out").forEach(function(o){if(o.dataset.part in v){o.value=v[o.dataset.part];}});root.querySelectorAll(".taxmod-material-search-stock").forEach(function(b){b.classList.toggle("is-taken",+b.dataset.thing===h.id&&+b.dataset.place===p.place);});pick.hidden=false;pick.querySelector(".taxmod-material-search-chosen").textContent=h.word+" \u00b7 "+p.path;root.dispatchEvent(new CustomEvent("' . self::EVENT . '",{bubbles:true,detail:{key:d.key,thing:h.id,word:h.word,place:p.place,path:p.path}}));}function stock(h,p){var b=el("button","button-link taxmod-material-search-stock",p.path+" \u00b7 "+p.quantity+" "+(p.unit||d.unit));b.type="button";b.dataset.thing=h.id;b.dataset.place=p.place;b.addEventListener("mousedown",function(e){e.preventDefault();});b.addEventListener("click",function(e){e.preventDefault();e.stopPropagation();take(h,p);});return b;}'
            // Stefan 30.11. «hier brauchen wir den Baum in der Bestandsübersicht»: in a picker the hits stand under their groups, each group
            // folds with a click; the preferred stay first. Without groups (the page's search) the list stays flat.
            . 'function item(h,n,depth){var li=el("li"),a=el("a"),q=el("span","q"+(num(h.quantity)>0?"":" is-zero"),h.quantity+" "+(h.unit||d.unit));li.id=f.id+"-hit-"+n;li.setAttribute("role","option");a.href=h.url||"#";if(depth){li.style.paddingLeft=depth*14+"px";}'
            . 'a.appendChild(el("span","w",h.word));a.appendChild(q);a.appendChild(el("span","m",h.node));if(chosen&&chosen.id===h.id){li.classList.add("is-chosen");}a.addEventListener("click",function(e){if(d.mode==="pick"){e.preventDefault();choose(h);}});'
            . 'li.appendChild(a);if(d.mode==="pick"&&h.places){var at2=el("span","m is-where");if(!h.places.length){at2.textContent=d.noPlace;}h.places.forEach(function(p){at2.appendChild(stock(h,p));});li.appendChild(at2);}li.addEventListener("mouseenter",function(){mark(n);});return li;}'
            . 'var closed={};function fold(){Array.prototype.forEach.call(list.children,function(li){var k=li.dataset.key;if(k===undefined){return;}var head=li.classList.contains("is-node");li.hidden=Object.keys(closed).some(function(c){return closed[c]&&(k.indexOf(c+"\u0001")===0||(!head&&k===c));});if(head){li.firstChild.textContent=closed[k]?"▸ ":"▾ ";}});}'
            . 'function draw(hits){list.innerHTML="";at=-1;if(!hits.length){rows=hits;list.appendChild(el("li","is-empty",d.none));show(true);return;}'
            . 'var pre=hits.filter(function(h){return h.preferred;}),rest=hits.filter(function(h){return !h.preferred;}),tree=d.mode==="pick"&&rest.some(function(h){return h.group&&h.group.length;});'
            . 'if(!tree){rows=hits;var group=null;hits.forEach(function(h,n){if(h.preferred&&group===null){group=1;list.appendChild(el("li","is-group",d.preferredLabel));}else if(!h.preferred&&group===1){group=2;list.appendChild(el("li","is-group",""));}list.appendChild(item(h,n,0));});show(true);return;}'
            . 'var paths=rest.map(function(h){return h.group||[];}),c=0;while(paths.every(function(p){return p.length>c+1&&p[c]===paths[0][c];})){c++;}c=Math.max(0,c-1);'
            . 'var order=rest.map(function(h,i){return {h:h,p:paths[i].slice(c),i:i};}).sort(function(x,y){var a=x.p.join("\u0001"),b=y.p.join("\u0001");return a<b?-1:a>b?1:x.i-y.i;});'
            . 'rows=pre.concat(order.map(function(o){return o.h;}));var n=0;if(pre.length){list.appendChild(el("li","is-group",d.preferredLabel));pre.forEach(function(h){list.appendChild(item(h,n++,0));});}'
            . 'var last=[];order.forEach(function(o){var k=0;while(k<last.length&&k<o.p.length&&last[k]===o.p[k]){k++;}for(var i=k;i<o.p.length;i++){var key=o.p.slice(0,i+1).join("\u0001"),head=el("li","is-node");head.dataset.key=key;head.style.paddingLeft=(10+i*14)+"px";head.appendChild(el("span","t","▾ "));head.appendChild(document.createTextNode(o.p[i]));'
            . '(function(key){head.addEventListener("mousedown",function(e){e.preventDefault();});head.addEventListener("click",function(){closed[key]=!closed[key];fold();});})(key);list.appendChild(head);}last=o.p;var li=item(o.h,n++,o.p.length+1);li.dataset.key=o.p.join("\u0001");list.appendChild(li);});fold();show(true);}'
            . 'function drawChips(){if(!bar){return;}bar.innerHTML="";bar.hidden=!chips.length;chips.forEach(function(c,i){var b=el("button","button",c+" \u00d7");b.type="button";b.setAttribute("aria-label",(d.chipRemove||"%s").replace("%s",c));'
            . 'b.addEventListener("click",function(){chips.splice(i,1);drawChips();rows=[];search();f.focus();});bar.appendChild(b);});}drawChips();'
            . 'function search(){var t=f.value.trim();if(!chips.length&&t.length<2&&!/^\d/.test(t)&&d.mode!=="pick"){show(false);return;}var me=++ask;busy=true;'
            . 'if(!rows.length){list.innerHTML="";list.appendChild(el("li","is-empty",d.loading));show(true);}'
            . 'fetch(d.hits+"&term="+encodeURIComponent(t)+chips.map(function(c){return "&chips[]="+encodeURIComponent(c);}).join(""),{credentials:"same-origin"}).then(function(r){if(!r.ok){throw r;}return r.json();}).then(function(r){if(me===ask){busy=false;}if(me!==ask){return;}if(r&&r.success){draw(r.data||[]);}else{failed();}}).catch(function(){if(me===ask){busy=false;failed();}});}'
            . 'function failed(){rows=[];list.innerHTML="";var li=el("li","is-empty is-failed",d.failed+" "),b=el("button","button-link",d.retry);b.type="button";b.addEventListener("mousedown",function(e){e.preventDefault();});b.addEventListener("click",function(){search();});li.appendChild(b);list.appendChild(li);show(true);}'
            . 'function places(h){var ul=pick.querySelector(".taxmod-material-search-stocks");pick.hidden=false;pick.querySelector(".taxmod-material-search-chosen").textContent=h.word;ul.innerHTML="";'
            . 'fetch(d.places+"&thing="+encodeURIComponent(h.id),{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(r){var all=r&&r.success?r.data:[];if(!all.length){ul.appendChild(el("li","",d.noPlace));return;}'
            . 'all.forEach(function(p){var li=el("li");li.appendChild(stock(h,p));ul.appendChild(li);});}).catch(function(){});}'
            . 'function fromTree(e){var t=e.target;if(!t||t.type!=="radio"||!t.value||!t.closest(".taxmod-material-search-tree")||!t.closest(".taxmod-record-choice")){return;}'
            . 'setTimeout(function(){var w=root.querySelector(".taxmod-material-search-tree .taxmod-chooser-shows, .taxmod-material-search-tree .taxmod-dialog-open");var h={id:+t.value,word:w?w.textContent.trim():"#"+t.value};if(d.mode!=="pick"){return;}chosen=h;places(h);},0);}'
            . 'root.addEventListener("change",fromTree);root.addEventListener("taxmod-record-picked",fromTree);'
            . 'f.addEventListener("input",function(){clearTimeout(timer);timer=setTimeout(search,250);});'
            . 'f.addEventListener("keydown",function(e){var o=opts();if(e.key==="Enter"&&at<0&&rows.length===1){e.preventDefault();choose(rows[0]);return;}if(e.key==="Enter"&&d.mode==="pick"){e.preventDefault();}if(list.hidden||!o.length){return;}'
            . 'if(e.key==="ArrowDown"){e.preventDefault();mark((at+1)%o.length);}else if(e.key==="ArrowUp"){e.preventDefault();mark(at<=0?o.length-1:at-1);}'
            . 'else if(e.key==="Enter"&&at>=0){e.preventDefault();choose(rows[at]);}else if(e.key==="Escape"){show(false);}});'
            . 'f.addEventListener("blur",function(){if(d.mode!=="pick"){setTimeout(function(){show(false);},200);}});'
            . 'f.addEventListener("focus",function(){if(rows.length&&(d.mode==="pick"||f.value.trim()!==""||chips.length)){show(true);}else if(d.mode==="pick"&&!ask){search();}});if(d.mode==="pick"&&window.IntersectionObserver){var seen=new IntersectionObserver(function(es){if(es.some(function(x){return x.isIntersecting;})){seen.disconnect();if(!ask){search();}}});seen.observe(root);}}'
            // Live-Check 68: one picker per position searched as the page loaded (16 requests); it searches when it is first seen.
            // D-1619: a picker is a button of the one tree dialog; a stock chosen there fills its fields and says so as before.
            . 'document.addEventListener("taxmod-record-stock",function(e){var root=e.target.closest&&e.target.closest(".taxmod-material-search.is-picker");if(!root||root.dataset.mode){return;}var v={thing:e.detail.thing,place:e.detail.place,quantity:e.detail.quantity};'
            . 'root.querySelectorAll(".taxmod-material-search-out").forEach(function(o){if(v[o.dataset.part]!==undefined&&v[o.dataset.part]!==null){o.value=v[o.dataset.part];}});var c=root.querySelector(".taxmod-material-search-chosen");if(c){c.hidden=false;c.textContent=e.detail.word+" \u00b7 "+e.detail.path;}'
            . 'root.dispatchEvent(new CustomEvent("' . self::EVENT . '",{bubbles:true,detail:{key:root.dataset.key,thing:e.detail.thing,word:e.detail.word,place:e.detail.place,path:e.detail.path}}));});'
            . 'function all(){document.querySelectorAll(".taxmod-material-search[data-mode]").forEach(setup);}'
            . 'var wait=null;all();document.addEventListener("DOMContentLoaded",all);new MutationObserver(function(){if(!wait){wait=setTimeout(function(){wait=null;all();},100);}}).observe(document.documentElement,{childList:true,subtree:true});})();');
    }
}
