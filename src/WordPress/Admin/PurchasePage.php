<?php declare(strict_types=1);

namespace TaxmodStock\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Renderer\GridMarkup;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\StatusBar;
use Taxmod\WordPress\ModelDoor;
use Taxmod\WordPress\Draw\SelectMarkup;
use TaxmodStock\Core\CartFile;
use TaxmodStock\Core\SupplierNumber;
use TaxmodStock\Core\OfferComparison;
use TaxmodStock\Core\NotStocked;
use TaxmodStock\Core\Purchasing;
use TaxmodStock\Core\StockError;
use TaxmodStock\Core\Table;
use TaxmodStock\WordPress\InboundService;
use TaxmodStock\WordPress\StockService;

/**
 * The page «Einkauf» under the Taxmod menu (D-1027, D-1028): what to reorder, the demands without a supplier, the supplier's drafts to
 * order, and what is ordered. He orders at the shop himself; the page prepares the list and records what he did.
 *
 * ```mermaid
 * flowchart LR
 *   N["Nachbestellen"] -->|In Bedarf| B["Bedarf"] -->|Bezugsquelle| E["Bestellen (je Händler)"] -->|bestellt| O["Bestellt → Wareneingang"]
 * ```
 *
 * Drawn with the modeller's shared list page (D-989). Every button posts to one handler, in the order of CD-5, and writes
 * in one call; every step has its way back.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/lager/einkauf.md
 */
final class PurchasePage
{
    public const PAGE   = Pages::PURCHASE;
    public const ACTION = 'taxmod_stock_purchase';

    private const TABS      = ['nachbestellen', 'bedarf', 'bestellen', 'bestellt', 'beendet', 'archiviert', 'verworfen'];
    private const BULK_FORM = 'taxmod-stock-purchase-bulk';

    /** D-1147: the source name under which an order's row draws its positions when opened. */

    /**
     * D-1027 E6: supplier modules answer a search with offers — `['list' => [offer, …], 'errors' => [merchant => text]]`,
     * an offer being merchant, number, maker, maker_number, description, stock, price or breaks
     * (list of [from quantity, unit price], OfferComparison picks), currency, min, mult, url, net (true: price without VAT).
     */
    public const OFFERS = 'taxmod_supplier_offers';

    private readonly InboundService $inbound;

    /**
     * Stefan 08.12. «bestellungskopf könnte hier hin»: an order opened as the modeller's record page (D-1675) — kept by
     * {@see body()} for {@see render()}, which draws it instead of the list page.
     *
     * @var array<string, mixed>|null
     */
    private ?array $opened = null;

    /** Stefan 09.12.: the order's page draws its save form with the head; the positions use it and draw none. */
    private bool $drawnForm = false;

    public function __construct(private readonly StockService $stock = new StockService())
    {
        $this->inbound = new InboundService($this->stock);
    }

    /**
     * The way back of an act that names none of its own: the tab it was pressed in, at the order or demand it was pressed on.
     * Stefan 12.12. «wenn ich was aus'm Bedarf lösche, springt der raus»: a demand's page reads `bedarf`, not `order`.
     *
     * @return array<string, int|string>
     */
    private static function backTo(string $tab, int $order): array
    {
        return ['tab' => in_array($tab, self::TABS, true) ? $tab : '', ($tab === 'bedarf' ? 'bedarf' : 'order') => $order];
    }

    /** @param array<string, int|string> $query */
    public static function url(array $query = []): string
    {
        return add_query_arg(array_filter(['page' => self::PAGE] + $query), admin_url('admin.php'));
    }

    /** The address of the reorder dialog for these things — the button «Nachbestellen» of a material. */
    public static function reorderUrl(int ...$things): string
    {
        return self::url(['tab' => 'neu', 'things' => implode(',', $things)]);
    }

    public function render(): string
    {
        $html = Notice::take();

        try {
            $html .= $this->body();
        } catch (StockError $e) {
            $html .= '<div class="notice notice-error"><p>' . esc_html(Messages::of($e)) . '</p></div>';
        }

        if ($this->opened !== null) {
            $record            = $this->opened;
            $record['summary'] = $html . ($record['summary'] ?? '');

            return \Taxmod\WordPress\Admin\Screen::record(__('Purchasing', 'taxmod-stock'), $record, (string) TAXMOD_STOCK_VERSION);
        }

        // D-1373: the page in the modeller's template.
        return Screen::settings(__('Purchasing', 'taxmod-stock'), '', '', $html, (string) TAXMOD_STOCK_VERSION);
    }

    /** admin-post handler: capability → nonce → validate → sanitize → act → back to the tab with a notice. */
    public function handle(): void
    {
        if (! current_user_can(\TaxmodStock\WordPress\Admin\StockRights::PURCHASE)) {
            Acts::deny(__('No permission.', 'taxmod-stock'));
        }

        // Earth r134: a stale page sent by the dialog's script gets its refusal as JSON, said in the open dialog.
        if (($_POST[self::JSON] ?? '') === '1' && wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['_wpnonce'] ?? ''))), self::ACTION) === false) {
            wp_send_json_error(['note' => esc_html__('The page was open too long or the form is no longer valid. Reload it and try again.', 'taxmod-stock')], 403);
        }

        Acts::nonce(self::ACTION);

        // Stefan 09.12.: a button of the bar sends its own act («act») with a form whose «op» is its save.
        $op       = sanitize_key((string) ($_POST['act'] ?? '')) ?: sanitize_key((string) ($_POST['op'] ?? '')) ?: sanitize_key((string) ($_POST['bulk'] ?? ''));
        $tab      = sanitize_key((string) ($_POST['tab'] ?? ''));
        $order    = absint($_POST['order'] ?? 0);
        $purchase = absint($_POST['purchase'] ?? 0);
        $text     = static fn (string $key): string => sanitize_text_field(wp_unslash((string) ($_POST[$key] ?? '')));
        $back     = self::backTo($tab, $order);

        // The bulk action of «Nachbestellen» only chooses: the dialog asks for quantities and the demand.
        if ($op === 'pick') {
            $things = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
            // D-1377: after «Hinzufügen» back to the list the materials were chosen in.
            wp_safe_redirect($things === [] ? self::url(['tab' => 'nachbestellen']) : add_query_arg('return', rawurlencode(self::url(['tab' => 'nachbestellen'])), self::reorderUrl(...$things)));
            exit;
        }

        if ($op === 'cart') {
            $this->sendCart($order, absint($_POST['firm'] ?? 0));
        }

        // «Warenkorb einlesen»: read and look up first, write only after the check (D-1027 his word: he orders at the shop).
        if ($op === 'cartread') {
            $this->readCartFile(absint($_POST['firm'] ?? 0));
        }

        // Stefan 01.01.2027 («schließt er den Dialog, auch wenn es einen Fehler hat»): «Position hinzufügen» sent by the dialog's
        // script gets its answer as JSON — a refusal is said in the open dialog, the typed values stay.
        $json = $op === 'add' && ($_POST[self::JSON] ?? '') === '1';

        try {
            $result = match ($op) {
                'reorder'   => $this->stock->reorder($this->quantities(), $text('name') !== '' ? null : (absint($_POST['demand'] ?? 0) ?: null), $text('name')),
                // His word 2026-11-14 «noch eine Position hinzufügen … einfach ein Material wählen»: the same as «Nachbestellen», into this demand.
                // Stefan 01.01.2027 «anlegen von mat geht nicht»: or the material made from the dialog's «Neues Material».
                'add'       => $this->added($order, ($mask = new StockPage($this->stock))->postedNewThing('thing', 'add-' . $order) ?: throw StockError::nothingToBook(), $text('quantity')),
                'assign'    => $this->stock->assignOffer($order, $purchase, $text('merchant'), $text('number'), $text('maker'), $text('euro') === '' ? null : $text('euro'), $text('stock') === '' ? null : (int) $text('stock'), esc_url_raw($text('url')), $text('net') === '' ? null : $text('net') === '1', ! empty($_POST['confirmed'])),
                // Stefan 30.12. «einfach die Artikelnummer einfügen, ohne die große Suche»: the shop's number pasted, priced by one question to that shop.
                'assigndirect' => $this->stock->assignNumber($order, $purchase, absint($_POST['firm'] ?? 0), $text('number'), ! empty($_POST['confirmed'])),
                // Stefan 30.12.: one shop's choice for one position taken back, the position stays.
                'unassign'  => $this->stock->unassignOffer($order, $purchase, absint($_POST['firm'] ?? 0), $text('number')),
                // Stefan 28.12. «mehrfach auswahl … nur eins pro lieferant».
                'assignmany' => $this->stock->assignOffers($order, $purchase, array_values(array_intersect_key(
                    array_map(static fn (mixed $pick): array => array_map(static fn (mixed $v): string => sanitize_text_field(wp_unslash((string) $v)), is_array($pick) ? $pick : []), is_array($_POST['pick'] ?? null) ? $_POST['pick'] : []),
                    array_flip(array_map('absint', (array) ($_POST['picks'] ?? [])))))),
                'source'    => $this->stock->sourcePosition($order, $purchase, absint($_POST['firm'] ?? 0) ?: null, $text('merchant'), $text('number'), $text('price') === '' ? null : $text('price'), $text('take') === '' ? null : $text('take')),
                'unsource'  => $this->stock->unsourcePosition($order, $purchase),
                // Stage 2.0 item N4 (provisional): the complaint at the supplier, at its order item; empty closes it.
                'complain'  => $this->stock->setComplaint($purchase, $text('complaint')),
                // Stefan 08.12. «bestellung zurück nach bedarf geht nicht?»: the ticked positions, or all, back as one act (D-1611).
                'unsourcemany' => $this->stock->unsourcePositions($order, array_values(array_filter(array_map('absint', (array) ($_POST['positions'] ?? $_POST['selected'] ?? []))))
                    ?: throw StockError::nothingToBook()),
                'unsourceall' => $this->stock->unsourcePositions($order, []),
                'unsourceorders' => $this->stock->unsourceOrders(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))))),
                'quantity'  => $this->stock->setPositionQuantity($order, $purchase, $text('quantity')),
                // D-1308/D-1671: one «Speichern» in the bar for every quantity of the page.
                // Stefan 09.12.: the head of an order's page is saved with its quantities.
                'quantities' => $this->stock->saveOrderPage($order, array_map(static fn ($q): string => sanitize_text_field(wp_unslash((string) $q)), (array) ($_POST['quantity'] ?? [])), $this->postedHead()),
                'remove'    => $this->stock->removePosition($order, $purchase),
                // Stefan 08.12. «massen bearbeitung»: the ticked positions removed together.
                'removemany' => $this->stock->removePositions($order, array_values(array_filter(array_map('absint', (array) ($_POST['positions'] ?? $_POST['selected'] ?? []))))),
                'cartimport' => $this->importCartFile(array_map('absint', (array) ($_POST['thing'] ?? []))),
                // Stefan 10.12.: the picks of the comparison into one draft per shop.
                'sourcepicked' => $this->stock->sourcePicked($order, $this->picks()),
                // D-1743: a shop as a column of the comparison, and the way back (column, bulk action, list row; D-1611).
                // Stefan 12.12. (D-1749): a shop already asked is no error — its column is there; a shop with an API fills it at once, asked again it asks again.
                'askadd'    => $this->askAdd($order, absint($_POST['firm'] ?? 0) ?: throw StockError::noMerchant()),
                // Stefan 16.12. (Karte «Jetzt bauen»): every shop of the demand asked in one go.
                'askall'    => $this->askAll($order),
                // Stefan 28.12. (Karte «Alles in einer Stufe»): numbers proposed for materials without any, taken over or back.
                'suggestnumbers' => $this->suggestNumbers($order),
                'takenumber'     => $this->takeNumbers($order, [absint($_POST['thing'] ?? 0)]),
                'takenumbers'    => $this->takeNumbers($order, $this->thingsOfPositions(array_values(array_filter(array_map('absint', (array) ($_POST['positions'] ?? $_POST['selected'] ?? [])))))),
                'untakenumber'   => $this->stock->untakeNumbers($order, [absint($_POST['thing'] ?? 0)]),
                'unask'     => $this->stock->setAsked($order, [absint($_POST['firm'] ?? 0)], false) ?: throw StockError::nothingToBook(),
                'unaskall'  => $this->stock->setAsked($order, $this->stock->askedFirms($order), false) ?: throw StockError::nothingToBook(),
                'unaskorders' => $this->stock->unaskDemands($this->selectedOrders()),
                // Stefan 10.12. «zurück laden … schon die Daten in die Materialien schreiben»: the shop's numbers only, no draft.
                'cartsources' => $this->importCartFile(array_map('absint', (array) ($_POST['thing'] ?? [])), true),
                // Stefan 12.12. «Order API Key … nutzen»: the purchase list into a new cart at the shop; he orders there.
                'apicart'     => $this->apiCart($order),
                // Stefan 18.12. «automatisch bestellen aus Einkaufsliste»: placed over the shop's API on his click, after its preview.
                'apiorder'    => $this->apiOrder($order),
                // D-1611 (review 10.12.): its way back — one take (row, demand column) or the ticked ones.
                'cartundo'    => $this->stock->undoSourceTakes(array_values(array_filter([sanitize_key((string) ($_POST['take'] ?? ''))]))),
                'cartundomany' => $this->stock->undoSourceTakes(array_values(array_filter(array_map('sanitize_key', (array) ($_POST['selected'] ?? []))))),
                'ordered'   => $this->stock->markOrdered($order, $text('number'), $this->postedHead()),
                // Plan 1.1 P2 (Aktionen-Matrix Nr. 7): the step for the ticked drafts; «Zurück in Entwurf» under «Bestellt» takes it back.
                'orderedorders' => $this->stock->markOrderedMany($this->selectedOrders() ?: throw StockError::nothingToBook()),
                'back'      => $this->stock->orderBackToDraft($order, $this->inbound->orderDates()[$order]['received'] ?? ''),
                'discard'   => $this->stock->discardOrder($order),
                'private'   => $this->stock->closeOrdersWithoutStock([$order], __('private', 'taxmod-stock')),
                'unprivate' => $this->stock->reopenOrdersForStock([$order]),
                'restore'   => $this->stock->restoreOrder($order),
                // D-1611 (Stefan 08.12. «Architekt hat versagt»): each step and its way back for the ticked orders of a list.
                'discardorders' => $this->stock->discardOrders($this->selectedOrders()),
                'backorders'    => $this->stock->ordersBackToDraft(array_map(fn (int $one): string => (string) ($this->inbound->orderDates()[$one]['received'] ?? ''), array_combine($this->selectedOrders(), $this->selectedOrders()))),
                'restoreorders' => $this->stock->restoreOrders($this->selectedOrders()),
                // Nacht-Review 12.12. (lager-rest Nr. 21): «privat» and its way back for the ticked orders, as the goods receipt has them.
                'privateorders'   => $this->stock->closeOrdersWithoutStock($this->selectedOrders() ?: throw StockError::nothingToBook(), __('private', 'taxmod-stock')),
                'unprivateorders' => $this->stock->reopenOrdersForStock($this->selectedOrders() ?: throw StockError::nothingToBook()),
                // D-1130: a copy of the order as a new demand.
                'again'     => $this->stock->reorderOrder($order),
                // C5 (D-1320): ticked positions of the demand into another demand or a new one.
                // Stefan 08.12./11.12.: ticked demands, or drafts of one supplier, into the oldest of them.
                'merge'     => $this->stock->mergeOrders($this->selectedOrders()),
                'move'      => $this->stock->moveDemandLines($order, array_values(array_filter(array_map('absint', (array) ($_POST['positions'] ?? $_POST['selected'] ?? [])))), absint($_POST['demand'] ?? 0) ?: null, $text('name')),
                default     => throw StockError::nothingToBook(),
            };
            /* translators: %d: number of changes the modeller applied */
            // Review 10.12.: prices alone are no change of the model — no «Gespeichert: 0 Änderungen».
            if (! in_array($op, ['askadd', 'askall', 'apicart', 'apiorder', 'complain', 'suggestnumbers', 'takenumber', 'takenumbers', 'remove', 'removemany'], true) && (! in_array($op, ['cartsources', 'assign'], true) || ($result['applied'] ?? []) !== [])) {
                Notice::remember('success', sprintf(__('Saved: %d changes in one step.', 'taxmod-stock'), count((array) ($result['applied'] ?? []))));
            }
            // Earth r110: «✓» on a number the material already carries as its source changes no record — only the price is kept.
            if ($op === 'assign' && ($result['applied'] ?? []) === []) {
                Notice::remember('success', __('Offer taken: the source of supply was there already, its price is kept for this position.', 'taxmod-stock'));
            }
            // Earth r110 (CD-10): what the part number could not bring into the new material is said.
            if ($op === 'add' && isset($mask) && $mask->partNote() !== '') {
                Notice::append('warning', $mask->partNote());
            }
            // Stefan 30.12. («löschen löscht dann die Position … wie kann man das rückgängig machen?»): the way back stands in the notice.
            if ($op === 'remove' || $op === 'removemany') {
                Notice::remember('success', $op === 'remove' ? __('Position removed.', 'taxmod-stock') : __('Ticked positions removed.', 'taxmod-stock'), undo: (int) ($result['act'] ?? 0));
            }
            // Zwischenlauf 4 (#761): the complaint says what became of it, not «1 change».
            if ($op === 'complain') {
                Notice::remember('success', $text('complaint') === ''
                    ? __('Complaint closed. Back: «Undo» under Logistics › Changes.', 'taxmod-stock')
                    : __('Complaint saved: the button now reads «Complaint open». Empty text closes it.', 'taxmod-stock'));
            }
            if ($op === 'cartsources' && (int) ($result['offers'] ?? 0) > 0) {
                /* translators: %d: lines with a price */
                Notice::remember('success', sprintf(__('%d prices are now at the positions as quotes (quotes per position).', 'taxmod-stock'), (int) $result['offers']));
            }
            // D-1377, Stefan 04.12. «check mal den rücksprung nach bedarf hinzufügen»: «Nachbestellen» goes back where it was pressed.
            if ($op === 'reorder' && ($return = StockPage::returnUrl((string) ($_POST['return'] ?? ''))) !== '') {
                wp_safe_redirect($return);
                exit;
            }

            $back = match ($op) {
                // Stefan 01.01.2027 «dass ich dann in den Bedarf lande»: «Nachbestellen» ends in the demand it filled.
                'reorder' => (int) ($result['demand'] ?? 0) > 0 ? ['tab' => 'bedarf', 'bedarf' => (int) $result['demand']] : ['tab' => 'bedarf'],
                'again' => ['tab' => 'bedarf'],
                'ordered' => ['tab' => 'bestellt'],
                'apiorder' => ($result['applied'] ?? []) !== [] ? ['tab' => 'bestellt'] : ['tab' => 'bestellen', 'order' => $order],
                'orderedorders' => ['tab' => 'bestellt'],
                'cartimport' => ['tab' => 'bestellen'],
                'apicart'    => ['tab' => 'bestellen', 'order' => $order],
                'sourcepicked' => ['tab' => 'bestellen'],
                'askadd', 'askall', 'unask', 'assign', 'assigndirect', 'unassign', 'assignmany', 'suggestnumbers', 'takenumber', 'takenumbers', 'untakenumber' => ['tab' => 'bedarf', 'bedarf' => $order],
                'unaskall', 'unaskorders' => ['tab' => 'bedarf'],
                'cartsources' => ($result['demand'] ?? 0) > 0 ? ['tab' => 'bedarf', 'bedarf' => (int) $result['demand']] : ['tab' => 'einlesen'],
                'cartundo', 'cartundomany' => $tab === 'bedarf' && $order > 0 ? ['tab' => 'bedarf', 'bedarf' => $order] : ['tab' => 'einlesen'],
                // D-1611: an emptied draft is discarded — back to the list; «Verworfen» holds the way back.
                'removemany', 'remove' => ($result['discarded'] ?? false) ? ['tab' => $tab] : ($op === 'removemany' ? ($tab === 'bedarf' ? ['tab' => 'bedarf', 'bedarf' => $order] : ['tab' => $tab, 'order' => $order]) : $back),
                'source', 'quantities' => in_array($tab, ['bestellen', 'bestellt'], true) ? ['tab' => $tab, 'order' => $order] : ['tab' => 'bedarf', 'bedarf' => $order],
                'unsource', 'unsourcemany', 'unsourceall', 'unsourceorders', 'restore', 'restoreorders' => ['tab' => 'bedarf'],
                'discardorders' => ['tab' => 'verworfen'],
                'privateorders', 'unprivateorders' => ['tab' => $back['tab']],
                'backorders'    => ['tab' => 'bestellen'],
                'back'    => ['tab' => 'bestellen', 'order' => $order],
                // Nacht-Review 12.12., A11: «Verwerfen» goes back to the list it was pressed in — never into the discarded order as a
                // live draft; «Verworfen» holds the way back. «privat» and its way back stay where they were pressed: the list, or
                // the page of the order or demand (`detail`).
                'discard' => ['tab' => $back['tab']],
                'private', 'unprivate' => empty($_POST['detail']) ? ['tab' => $back['tab']]
                    : (in_array($tab, ['bedarf', 'beendet', 'archiviert'], true) ? ['tab' => $tab, 'bedarf' => $order] : $back),
                'move'    => $tab === 'bestellen' ? ['tab' => 'bestellen', 'order' => $order] : ['tab' => 'bedarf', 'bedarf' => $order],
                // Stefan 11.12.: one merge for demands and drafts; back to the list it was ticked in, at the oldest.
                'merge'   => $tab === 'bedarf' ? ['tab' => 'bedarf', 'bedarf' => min([PHP_INT_MAX, ...$this->selectedOrders()])] : ['tab' => 'bestellen', 'order' => min([PHP_INT_MAX, ...$this->selectedOrders()])],
                // Stefan 01.01.2027 («material gibts aber nicht … suchfeld und dann material aus daten erstellen»): a material made
                // from a part number in the demand opens the quotes of its new position, searched by that number in the usual shops.
                'add'     => $tab !== 'bestellen' && $this->addedLine > 0 && absint($_POST['thing'] ?? 0) === 0 && has_filter(self::OFFERS) && StockPage::postedNewPart() !== ''
                    ? $this->quotesOf($order, $this->addedLine, StockPage::postedNewPart())
                    : ($tab === 'bestellen' ? ['tab' => 'bestellen', 'order' => $order] : ['tab' => 'bedarf', 'bedarf' => $order]),
                'complain' => ['kauf' => (string) $purchase],
                default   => $back,
            };
        } catch (StockError $e) {
            if ($json) {
                $this->dialogRefused(Messages::of($e), isset($mask) ? $mask->madeThing() : 0);
            }

            Notice::remember('error', Messages::of($e));

            if ($op === 'cartimport' || $op === 'cartsources') {
                // E7 (e2e 11.12.): the read stays bound to its demand and firm when a step is refused.
                $read = get_transient(self::CART_READ . get_current_user_id());
                $back = ['tab' => 'einlesen', 'lesen' => 1] + (is_array($read) ? array_filter(['bedarf' => (int) ($read['demand'] ?? 0), 'firm' => (int) ($read['firm_id'] ?? 0)]) : []);
            }

            if ($op === 'cartundo' || $op === 'cartundomany') {
                $back = $tab === 'bedarf' && $order > 0 ? ['tab' => 'bedarf', 'bedarf' => $order] : ['tab' => 'einlesen'];
            }

            if ($op === 'reorder') {
                $back = ['tab' => 'neu', 'things' => implode(',', array_keys($this->quantities())), 'return' => rawurlencode(StockPage::returnUrl((string) ($_POST['return'] ?? '')))];
            }

            if ($op === 'move' || ($op === 'add' && $tab !== 'bestellen')) {
                $back = $tab === 'bestellen' ? ['tab' => 'bestellen', 'order' => $order] : ['tab' => 'bedarf', 'bedarf' => $order];
            }

            if ($op === 'merge') {
                $back = ['tab' => $tab === 'bedarf' ? 'bedarf' : 'bestellen'];
            }

            // Stefan 12.12. «dann ist die Bestellung auf einmal wieder im Bedarf»: a refused «Shop hinzufügen» (no shop chosen,
            // or one already asked) stays on the demand's page with its notice, not the demand list.
            if (in_array($op, ['askadd', 'askall', 'unask', 'unaskall', 'suggestnumbers', 'takenumber', 'takenumbers', 'untakenumber'], true) && $order > 0) {
                $back = ['tab' => 'bedarf', 'bedarf' => $order];
            }
        }

        if ($json) {
            wp_send_json_success(['url' => self::url($back)]);
        }

        wp_safe_redirect(self::url($back));
        exit;
    }

    /** The field the dialog's script sends with «Position hinzufügen» to be answered as JSON ({@see self::addScript()}). */
    private const JSON = 'taxmod_json';

    /**
     * The refusal of «Position hinzufügen» for the open dialog; a material already made is named, so it is chosen, not made twice.
     */
    private function dialogRefused(string $why, int $made): never
    {
        $made = $made > 0 ? ' ' . sprintf(/* translators: %s: material link */ __('The material %s was made already — choose it in the field instead of making it again.', 'taxmod-stock'),
            \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($made, 'daten'), '#' . $made)) : '';

        // An error status gives the form's one-time mark back (OnceMark::atEnd), so the same dialog may send again.
        wp_send_json_error(['note' => esc_html($why) . $made], 409);
    }

    /**
     * Stefan 01.01.2027 («schließt er den Dialog, auch wenn es einen Fehler hat … rödelt er Ewigkeiten»): the dialog «Position
     * hinzufügen» sends itself and stays open while the server works; a refusal, or no answer, is said inside the dialog and the
     * typed values stay. Without the script the form is sent as before.
     */
    private static function addScript(): string
    {
        // Earth r134: `f.action` is the form's hidden field «action», not its address — read the attribute.
        return PageAssets::script('taxmod-stock-add-position', '(function(){var busy=' . wp_json_encode(__('Saving … asking the shop can take a few seconds.', 'taxmod-stock'))
            . ',lost=' . wp_json_encode(__('The server gave no answer. Reload the demand and check whether the material or the position stands before trying again.', 'taxmod-stock')) . ';'
            . 'document.addEventListener("submit",function(e){var f=e.target;if(!f.classList||!f.classList.contains("taxmod-stock-add-form")||!window.fetch||!window.FormData){return;}'
            . 'e.preventDefault();var p=f.querySelector(".taxmod-stock-add-note");if(f.dataset.sending){return;}f.dataset.sending="1";'
            . 'var d=new FormData(f);if(e.submitter&&e.submitter.name){d.set(e.submitter.name,e.submitter.value);}d.set(' . wp_json_encode(self::JSON) . ',"1");'
            . 'var btn=[].slice.call(f.querySelectorAll("button[type=submit],input[type=submit]"));btn.forEach(function(b){b.disabled=true;});'
            . 'function say(h,err){if(!p){return;}p.hidden=false;p.className="taxmod-stock-add-note"+(err?" taxmod-error":"");p.setAttribute("role",err?"alert":"status");if(err){p.innerHTML=h;}else{p.textContent=h;}}'
            . 'function done(){delete f.dataset.sending;btn.forEach(function(b){b.disabled=false;});}say(busy,false);'
            . 'fetch(f.getAttribute("action"),{method:"POST",body:d,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(j){'
            . 'if(j&&j.success&&j.data&&j.data.url){window.location.assign(j.data.url);return;}done();say((j&&j.data&&j.data.note)||lost,true);})'
            . '.catch(function(){done();say(lost,true);});},true);})();');
    }

    /**
     * One purchase in the modeller's record editor as the modeller's record page (D-1665, D-1675), the way back to «Einkauf» first
     * in its bar (D-1316).
     *
     * @return array<string, mixed>
     */
    private function purchaseView(int $purchase): array
    {
        $table = $this->stock->recordsOf('purchase', [$purchase]);
        $word  = (string) ($table->first($purchase, $this->stock->structure()->field('label')) ?? '#' . $purchase);
        // His choice 2026-12-18: an order item has no pictures of its own — its head shows the material's.
        $thing = (int) ($table->first($purchase, $this->stock->structure()->field('purchase_model')) ?? 0);
        // Stefan 30.12.2026 («geht nicht wirklich dahin zurück, woher ich gekommen bin»): without `return` the page it was opened
        // from (e.g. an order's details under «Angekommen») is the way back; saving here keeps it in the address.
        $return = self::cameFrom($purchase);
        $here   = self::url(array_filter(['kauf' => (string) $purchase, 'return' => $return === '' ? '' : rawurlencode($return)]));
        $form = (string) apply_filters('taxmod_record_editor', '', $purchase, $here, []);
        $row  = current_user_can(StockRights::INBOUND) ? (new InboundPage($this->inbound))->purchaseRow($purchase, $here) : '';

        return [
            'kind'      => __('Order item', 'taxmod-stock'),
            'name'      => $word,
            // Nacht-Review 12.12. (lager-rest Nr. 17): back to where it was opened (`return`, e.g. Material › Einkauf), else the purchasing page.
            'back'      => $return !== '' ? $return : self::url(),
            'backLabel' => $return !== '' ? __('Back', 'taxmod-stock') : __('To purchasing', 'taxmod-stock'),
            'head'      => ['record' => $purchase, 'pictures' => $thing > 0 ? [$thing] : []],
            // Stefan 30.12.: arrived or booked, the item's goods-in row with the overview's acts stands above its data; the jump to
            // goods in stays for the stages before.
            'bar'       => Bar::buttons([[$row === '' ? $this->bookInGoodsIn($purchase) : '', $this->complaintDialog($purchase)]]),
            'details'   => $row . ($form === '' ? StockPage::editorMissing() : $form),
        ];
    }

    /**
     * Where an order item's page was opened from: `return`, else the page the browser came from — a page of this admin, not this
     * item's own page (a save comes back to it) and not admin-post. '' for none.
     */
    private static function cameFrom(int $purchase): string
    {
        $return = StockPage::returnUrl((string) ($_GET['return'] ?? ''));

        if ($return !== '') {
            return $return;
        }

        $from = StockPage::returnUrl(rawurlencode((string) wp_get_referer()));
        parse_str((string) wp_parse_url($from, PHP_URL_QUERY), $query);

        return $from === '' || str_contains($from, 'admin-post.php') || absint($query['kauf'] ?? 0) === $purchase ? '' : $from;
    }

    /**
     * Stage 2.0 item N4 (provisional): «Reklamieren» at the order item — what went wrong and how the supplier answers, one text
     * at the item («Reklamation», act 895512); the button names it while open. Empty closes it; the way back is the list of changes.
     */
    private function complaintDialog(int $purchase): string
    {
        if (! $this->stock->structure()->hasField('purchase_complaint') || ! current_user_can(StockRights::PURCHASE)) {
            return '';
        }

        $complaint = $this->stock->complaintOf($purchase);
        $label     = $complaint === '' ? __('Complain', 'taxmod-stock') : __('Complaint open', 'taxmod-stock');
        $body      = '<input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
            . '<p>' . ListPage::field(InputKind::Line, 'complaint', $complaint, ['maxlength' => 250, 'label' => __('Complaint', 'taxmod-stock')]) . '</p>'
            . '<p class="description">' . esc_html__('What went wrong and what the supplier answered. Empty closes the complaint. Goods to send back go to «Zu klären» first.', 'taxmod-stock') . '</p>';

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . ListPage::dialogAction('taxmod-stock-complaint-' . $purchase, $label, __('Complaint at the supplier', 'taxmod-stock'), $body, 'op', 'complain', __('Apply', 'taxmod-stock'))
            . '</form>';
    }

    /**
     * Stefan 22.12. «bestell einzelposition detail kein button für einbuchen»: the way to book an order item in is the goods-in
     * row of its order, so the item's page jumps there (`#taxmod-stock-purchase-<id>`, the row's own id) — no second booking
     * path. Grey with the reason once its goods are booked (a lot a Storno took back does not count, W1-01).
     */
    private function bookInGoodsIn(int $purchase): string
    {
        $label = __('Book in at goods in', 'taxmod-stock');

        if ($this->inbound->lotsOf($purchase) !== []) {
            return ListPage::button($label, '', false, attributes: ['type' => 'button', 'disabled' => 'disabled', 'title' => __('Already booked in.', 'taxmod-stock')], icon: 'download');
        }

        $order = $this->inbound->orderOfPurchase()[$purchase] ?? null;

        if ($order === null) {
            return ListPage::button($label, '', false, attributes: ['type' => 'button', 'disabled' => 'disabled', 'title' => __('This order item belongs to no order yet.', 'taxmod-stock')], icon: 'download');
        }

        // The tab the order stands in now (InboundPage::orderUrl keeps an asked tab only while the order is in it).
        $url = InboundPage::orderUrl($order, 'now');
        $url = str_contains($url, 'tab=now') ? InboundPage::orderUrl($order, '') : $url;

        return ListPage::button($label, $url . '#taxmod-stock-purchase-' . $purchase, false, icon: 'download');
    }

    /**
     * C5 (D-1320): one demand on its own page — its head, the way back and «Verschieben nach …» in the toolbar (D-1308,
     * D-1316), its positions below with a tick each; the ticked ones go together into another demand or a new one. Drawn as
     * the modeller's record page (D-1665, D-1675).
     *
     * @return array<string, mixed>
     */
    private function demandView(int $demand, Table $orders, Table $purchases): array
    {
        $s       = $this->stock->structure();
        $p       = $this->stock->purchasing();
        $form    = 'taxmod-stock-demand-move';
        $label   = (string) $orders->first($demand, $s->field('label'));
        $move    = $this->moveDialog($demand, 'bedarf', $form, $orders);
        // Nacht-Review 12.12. (lager-rest Nr. 23): the ticked positions removed together, as on a draft's page; the button sends
        // its own act, the form's «op» stays «Verschieben».
        $confirm = __('Remove ticked positions? «Reorder» creates them again.', 'taxmod-stock');
        ListPage::confirm($confirm);
        $move   .= ' ' . ListPage::button(__('Remove ticked', 'taxmod-stock'), '', false, 'act', 'removemany', $form, icon: 'trash', attributes: ['data-taxmod-confirm' => $confirm]);
        // Stefan 28.12.: the proposed numbers of the ticked positions taken over together.
        $move   .= ' ' . ListPage::button(__('Take over proposed numbers', 'taxmod-stock'), '', false, 'act', 'takenumbers', $form, icon: 'yes-alt');
        $lines = array_map('intval', $orders->all($demand, $s->field('order_lines')));
        // Stefan 10.12. «sieht noch nicht so aus wie besprochen»: one bar, the shops are columns of the position list itself.
        $matrix = $lines === [] ? null : $this->offerMatrix($demand);

        // Stefan 30.12. (Bild «Vorschlag A»): every position in exactly one stage; a click on a stage shows only its positions.
        $sourced = $this->sourcedFrom($demand, $orders, $purchases);
        $stages  = $this->demandStages($lines, $sourced, $matrix, $orders);
        $filter  = sanitize_key((string) ($_GET['stufe'] ?? ''));
        $filter  = isset($stages['counts'][$filter]) ? $filter : '';
        $shown   = $filter === '' ? $lines : array_values(array_filter($lines, static fn (int $line): bool => ($stages['of'][$line] ?? '') === $filter));
        $went    = $filter === '' ? $sourced : array_values(array_filter($sourced, static fn (int $line): bool => ($stages['of'][$line] ?? '') === $filter));
        // Stefan 30.12. (Bild «Vorschlag B»): the demand's changes as a tab beside its positions, each with «Undo».
        $view    = sanitize_key((string) ($_GET['ansicht'] ?? '')) === 'aenderungen' ? 'aenderungen' : 'positionen';

        // D-1320 ergänzt: a demand that passed on names the orders it went into and offers its copy.
        $into   = $p->passedInto($orders, $purchases)[$demand] ?? [];
        $ended  = $lines === [] && $into !== [];
        $from   = in_array($from = sanitize_key((string) ($_GET['tab'] ?? '')), ['beendet', 'archiviert'], true) && $ended ? $from : 'bedarf';
        // Stefan 01.01.2027 «würde den Bedarf gerne umbenennen, geht aber nicht»: the demand's name (and description) editable in its
        // head, as an order's head is (Stefan 09.12.); «Speichern» in the bar saves it with the quantities.
        $save    = self::quantitiesForm($demand);
        $this->drawnForm = true;
        $named   = array_flip(array_filter([$s->field('label'), $s->hasField('description') ? $s->field('description') : 0]));
        $names   = $view === 'aenderungen' ? [] : array_intersect_key($this->stock->orderHeadControls($demand, $save), $named);
        $rename  = ($names === [] ? '' : ListPage::form(array_values(array_map(static fn (array $f): array => ['label' => $f['name'], 'control' => $f['control']], $names))))
            . '<form method="post" id="' . esc_attr($save) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . $this->hidden('quantities', 'bedarf')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"></form>';
        $passed = $into === [] ? '' : '<p>' . esc_html__('Gone into:', 'taxmod-stock') . ' ' . implode(', ', array_map(fn (int $o): string => \Taxmod\WordPress\Admin\Link::to($this->orderLink($o, $orders), (string) $orders->first($o, $s->field('label')) ?: '#' . $o), $into)) . '</p>';

        return [
            'kind'      => __('Demand', 'taxmod-stock'),
            'name'      => $label === '' ? '#' . $demand : $label,
            // Nacht-Review 12.12. (lager-rest Nr. 16): back into the list it was opened from.
            'back'      => self::url(['tab' => $from]),
            'backLabel' => ['beendet' => __('To «Finished»', 'taxmod-stock'), 'archiviert' => __('To «Archived»', 'taxmod-stock')][$from] ?? __('To the demand', 'taxmod-stock'),
            // Stefan 2026-12-18: the head every record page has; a demand has no pictures of its own, so its materials' stand in.
            // Stefan 30.12.: «Status: Entwurf» (the stored field) gives way to the stage the demand stands in — the earliest with positions.
            'head'      => ['record' => $demand, 'facts' => [[__('Positions', 'taxmod-stock'), esc_html((string) count($lines))],
                ...($s->hasField('order_status') ? [[__('Status', 'taxmod-stock'), esc_html(self::stageLabels()[$stages['overall']]), (int) $s->field('order_status')]] : [])],
                'pictures' => $this->linePictures($lines, $purchases)],
            'summary'   => $rename . '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '"' . \TaxmodStock\WordPress\Plugin::leaves() . '>' . $this->hidden('move', 'bedarf')
                . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"></form>',
            'status'    => $this->demandSteps($demand, $from, $stages, $filter),
            'views'     => \Taxmod\WordPress\Admin\StatusBar::views([['positionen', __('Positions', 'taxmod-stock'), count($lines) + count($sourced)], ['aenderungen', __('Changes', 'taxmod-stock')]], $view,
                static fn (string $tab): string => self::url(['tab' => $from, 'bedarf' => $demand, 'ansicht' => $tab === 'aenderungen' ? $tab : ''])),
            // D-1743 (Stefan 10.12. «Spalte hinzufügen, Shop wählen, Spalte bietet BOM-Download»): «＋ Shop» adds a column.
            'bar'       => $view === 'aenderungen' ? '' : \Taxmod\WordPress\Admin\Bar::buttons([[$this->saveQuantities($demand), ...($ended ? [$this->button('again', $demand, 0, __('Copy as new demand', 'taxmod-stock'), 'beendet', false)] : []), $this->addDialog($demand, 'bedarf'),
                ...($lines === [] ? [] : [$this->addShop($demand)]),
                ...($lines === [] || $this->stock->askedFirms($demand) === [] ? [] : [$this->button('askall', $demand, 0, __('Query all shops', 'taxmod-stock'), 'bedarf', false)]),
                ...(array_filter($matrix['numbers'] ?? [], static fn (?array $p): bool => $p === null) === [] || ! \TaxmodStock\WordPress\Ai\Assistant::usable() ? [] : [$this->button('suggestnumbers', $demand, 0, __('Propose numbers', 'taxmod-stock'), 'bedarf', false)]),
                ...($matrix === null || $matrix['shops'] === [] ? [] : [ListPage::button(__('Create orders', 'taxmod-stock'), '', false, '', '', self::pickFormId($demand), icon: 'cart',
                    attributes: ['title' => __('One draft per chosen shop; way back: order → demand', 'taxmod-stock')])]),
                $this->privateButtons($ended ? 'beendet' : 'bedarf', $demand)]]),
            'details'   => $view === 'aenderungen' ? $this->demandChanges($demand, [...$lines, ...$sourced], $purchases) : $passed . ($matrix === null ? '' : '<form method="post" id="' . esc_attr(self::pickFormId($demand)) . '" action="' . esc_url(admin_url('admin-post.php')) . '"' . \TaxmodStock\WordPress\Plugin::leaves() . '>' . $this->hidden('sourcepicked', 'bedarf')
                . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"></form>')
            . $this->details('bedarf', $demand, $shown, $went, $orders, $purchases, $form, $matrix, $move),
        ];
    }

    /**
     * The materials of these positions, each once and in their order — whose pictures a head shows for an order or a demand.
     *
     * @param list<int> $lines
     * @return list<int>
     */
    private function linePictures(array $lines, Table $purchases): array
    {
        $field = $this->stock->structure()->field('purchase_model');

        return array_values(array_unique(array_filter(array_map(static fn (int $line): int => (int) ($purchases->first($line, $field) ?? 0), $lines))));
    }

    private function body(): string
    {
        $s         = $this->stock->structure();
        $p         = $this->stock->purchasing();
        $orders    = $this->stock->table('order');
        $purchases = $this->stock->table('purchase');
        $tab       = sanitize_key((string) ($_GET['tab'] ?? self::TABS[0]));
        $open      = absint($_GET['order'] ?? 0);
        $single    = absint($_GET['kauf'] ?? 0);

        $demand = absint($_GET['bedarf'] ?? 0);

        // C5 (D-1320): a demand on a page of its own.
        if ($demand > 0 && $tab !== 'einlesen' && $orders->has($demand) && $p->isDemand($demand, $orders)) {
            $this->opened = $this->demandView($demand, $orders, $purchases);

            return '';
        }

        // His wish 2026-11-11: a purchase without an order opens here, not in the modeller.
        if ($single > 0 && $this->stock->recordsOf('purchase', [$single])->has($single)) {
            $this->opened = $this->purchaseView($single);

            return '';
        }

        if (! $s->hasValue('status_draft') || ! $s->hasValue('status_ordered') || ! $s->hasField('purchase_demand') || ! $s->hasField('order_merchant')) {
            throw StockError::notConfigured(! $s->hasField('purchase_demand') ? 'fields.purchase_demand' : 'values.status_ordered');
        }

        // D-1183 for Einkauf, his word 2026-11-14 «ausserdem ist hier wieder die aufklapp logik»: no row opens; a draft,
        // an order or a dropped one is a page of its own with the way back into its tab.
        if ($open > 0 && $orders->has($open) && in_array($tab, ['bestellen', 'bestellt', 'verworfen'], true)) {
            // Nacht-Review 12.12., A11: an order opens as what it is now — a discarded one never as a draft with «Als bestellt
            // markieren», whatever tab an old address names.
            $tab = match (true) {
                $p->isSupplierDraft($open, $orders) => 'bestellen',
                $p->isOrdered($open, $orders)       => 'bestellt',
                $p->isCancelled($open, $orders)     => 'verworfen',
                default                             => $tab,
            };
            $this->opened = $this->orderView($tab, $open, $orders, $purchases);

            return '';
        }

        $groups = $this->groups($orders, $purchases);

        // D-1692: the list below minimum reads the whole book; only its own tab draws it and counts it. Measured 05.12. live: a kept
        // count (D-1198) was forgotten by any booking in between, so «Bedarf» still read lots, lines and Lager whole (1.2 s, 86 MB).
        $reorder = $tab === 'nachbestellen' || ! in_array($tab, [...self::TABS, 'angebote', 'neu', 'einlesen'], true) ? $this->reorderRows($orders, $purchases) : null;

        if ($reorder !== null) {
            self::keepReorderCount(count($reorder));
        }
        // Stefan 28.12.2026 (card «Ja, wie im Bild»): one bar for purchasing and goods in; «Bestellt» is the goods in's list.
        // Stefan 30.12.2026: «Mindestbestand» stands before the arrows, «Verworfen» with its count beside «Eingebucht».
        $bar     = PurchaseProcess::bar($tab, ['bedarf' => count($groups['bedarf']), 'bestellen' => count($groups['bestellen']), 'verworfen' => count($groups['verworfen'])]
            + ($reorder === null ? [] : ['nachbestellen' => count($reorder)]));

        if ($tab === 'angebote') {
            return $bar . $this->offersView(absint($_GET['order'] ?? 0), absint($_GET['purchase'] ?? 0), $orders, $purchases);
        }

        if ($tab === 'neu') {
            return $bar . $this->reorderDialog($groups['bedarf'], $orders, $purchases);
        }

        if ($tab === 'einlesen') {
            return $bar . $this->cartReadView();
        }

        if ($tab === 'nachbestellen' || ! in_array($tab, self::TABS, true)) {
            return $bar . $this->reorderList($reorder);
        }

        $rows = '';

        foreach ($groups[$tab] as $id) {
            $rows .= $this->orderRow($tab, $id, $orders, $purchases, $id === $open);
        }

        $columns = [[__('Designation', 'taxmod-stock'), ''], [__('Supplier', 'taxmod-stock'), '14em'], [__('Positions', 'taxmod-stock'), '16em']];
        $rows    = $rows !== '' ? $rows : '<tr class="no-items"><td colspan="5">' . esc_html__('Nothing there.', 'taxmod-stock') . '</td></tr>';
        $hint    = match ($tab) {
            'bedarf'    => __('What is needed, still without supplier. Choose a source per position: it moves into the supplier\'s draft, the demand stays as a bracket.', 'taxmod-stock'),
            'bestellen' => __('One draft per supplier. Order at the supplier yourself (view or download the cart file), then «Mark as ordered».', 'taxmod-stock'),
            'bestellt'  => __('Ordered and not arrived yet. It continues in goods in.', 'taxmod-stock'),
            'beendet'   => __('Demands that have gone entirely into orders. «Copy as new demand» creates the same materials as a new demand.', 'taxmod-stock'),
            'archiviert' => __('Finished demands whose last order is longer ago than set in the settings.', 'taxmod-stock'),
            default     => __('Discarded demands and drafts; «Restore» makes them drafts again.', 'taxmod-stock'),
        };

        $count = count($groups[$tab]);
        // Nacht-Review 12.12. (lager-rest Nr. 21): what a row offers as «privat» and back, for the ticked orders too (D-1611).
        $private = ['privateorders' => __('Whole order private (do not put away)', 'taxmod-stock'), 'unprivateorders' => __('Undo do-not-put-away', 'taxmod-stock')];

        // «Warenkorb einlesen»: a cart the shop gave out becomes this firm's draft.
        // Stefan 27.12.: the firm stands pre-filled where every draft here is of the same supplier.
        $firms = $tab === 'bestellen' ? array_values(array_unique(array_filter(array_map(fn (int $id): ?int => $this->stock->firmOfOrder($id), $groups['bestellen'])))) : [];
        $read  = $tab === 'bestellen' ? '<p>' . ListPage::button(__('Read cart', 'taxmod-stock'), self::url(['tab' => 'einlesen'] + (count($firms) === 1 ? ['firm' => $firms[0]] : [])), icon: 'upload', attributes: ['target' => '_self']) . '</p>' : '';

        return $bar . '<p class="description">' . esc_html($hint) . '</p>' . $read
            // D-1500: the one bar over every list.
            // Stefan 08.12.: drafts of one supplier merged («2 LCSC-Listen … mergen») or sent back into their demands
            // («mehfachaktion oder alles zurück gibts nicht», D-1611).
            // D-1611 (Stefan 08.12.): every list with ticks has its step and the way back as bulk actions.
            . (($bulk = match ($tab) {
                'bedarf'    => ['merge' => __('Merge', 'taxmod-stock'), 'discardorders' => __('Discard', 'taxmod-stock'), 'unaskorders' => __('Remove queried shops', 'taxmod-stock')] + $private,
                'bestellen' => ['orderedorders' => __('Mark as ordered', 'taxmod-stock'), 'merge' => __('Merge', 'taxmod-stock'), 'unsourceorders' => __('Back into the demand', 'taxmod-stock'), 'discardorders' => __('Discard', 'taxmod-stock')] + $private,
                'bestellt'  => ['backorders' => __('Back to draft', 'taxmod-stock')] + $private,
                'verworfen' => ['restoreorders' => __('Restore', 'taxmod-stock')],
                default     => [],
            }) !== [] ? $this->bulkBar($tab, $bulk, $count)
                : \Taxmod\WordPress\Admin\Bar::list(sprintf(/* translators: %d: entries */ _n('%d entry', '%d entries', $count, 'taxmod-stock'), $count), '', '', true))
            . \Taxmod\WordPress\Admin\Table::list($columns, $rows);
    }


    /**
     * The lists of the purchasing page by tab — Bedarf and Einkaufsliste for the process bar, finished and archived demands for
     * «Abgeschlossen › Archiv» — kept until an order, a purchase or a lot changes, like the goods in's
     * stages (D-1738); the day is part of it, because a finished demand moves into the archive with it.
     *
     * @return array<string, int>
     */
    public static function stageCounts(): array
    {
        $build = static function (): array {
            $page      = new self();
            $groups    = $page->groups($page->stock->table('order'), $page->stock->table('purchase'));

            return array_map('count', $groups);
        };

        try {
            $s     = (new StockService())->structure();
            $nodes = array_map(static fn (string $key): int => $s->hasNode($key) ? $s->node($key) : 0, ['order', 'purchase', 'lot', 'line']);

            return method_exists(\Taxmod\WordPress\Admin\Tiles::class, 'cachedCountsOf')
                ? \Taxmod\WordPress\Admin\Tiles::cachedCountsOf($nodes, 'stock.purchase.stages.' . TAXMOD_STOCK_VERSION . '.' . current_time('Y-m-d'), $build)
                : $build();
        } catch (StockError) {
            return [];
        }
    }

    /** Stefan 30.12.2026 («beim Mindestbestand hätte ich eine 0 erwartet»): the last count of the list below minimum, with its time. */
    public const REORDER_KEPT = 'taxmod_stock_reorder_kept';
    /** The background run that counts it anew (WP cron, once, when the kept count is older than {@see self::REORDER_FRESH}). */
    public const REORDER_HOOK = 'taxmod_stock_reorder_count';
    private const REORDER_FRESH = 600;

    /**
     * The count «Mindestbestand» shows outside its own page. D-1692: counting reads the whole book (1.2 s, 86 MB live), so the
     * other pages show the kept count and ask the background for a new one once it is older than ten minutes; null before the first.
     */
    public static function keptReorderCount(): ?int
    {
        $kept = get_option(self::REORDER_KEPT);
        $kept = is_array($kept) && isset($kept['n'], $kept['at']) ? $kept : null;

        if (($kept === null || (int) $kept['at'] < time() - self::REORDER_FRESH) && ! wp_next_scheduled(self::REORDER_HOOK)) {
            wp_schedule_single_event(time(), self::REORDER_HOOK);
        }

        return $kept === null ? null : (int) $kept['n'];
    }

    private static function keepReorderCount(int $count): void
    {
        update_option(self::REORDER_KEPT, ['n' => $count, 'at' => time()], false);
    }

    /** The background run: the list below minimum counted as its page counts it. */
    public static function refreshReorderCount(): void
    {
        try {
            $page = new self();
            self::keepReorderCount(count($page->reorderRows($page->stock->table('order'), $page->stock->table('purchase'))));
        } catch (StockError) {
            // Without the stock model there is nothing to count; the bar shows the box without a number.
        }
    }

    /**
     * The orders of each purchasing list: demand, shopping list, ordered, finished, archived, discarded.
     *
     * @return array{bedarf: list<int>, bestellen: list<int>, bestellt: list<int>, beendet: list<int>, archiviert: list<int>, verworfen: list<int>}
     */
    private function groups(Table $orders, Table $purchases): array
    {
        $p      = $this->stock->purchasing();
        $groups = ['bedarf' => [], 'bestellen' => [], 'bestellt' => [], 'beendet' => [], 'archiviert' => [], 'verworfen' => []];

        $brackets = $p->brackets($purchases);
        $into     = $p->passedInto($orders, $purchases);
        // D-1692: the two dates from the orders' own fields, not every order's goods receipt.
        $dates    = $this->inbound->orderDates();
        $placed   = array_filter(array_map(static fn (array $d): string => $d['ordered'], $dates));
        $days     = $this->stock->demandArchiveDays();
        $today    = current_time('Y-m-d');

        // Stefan 08.12. «sind die nicht alle schon we gebucht?»: 731 old imports stood «zugestellt» without «Eingegangen am»,
        // though every purchase has its lot. An order all of whose purchases are booked or closed without stock is no longer
        // «Bestellt» — read once from the lots' «Kauf» alone, not the whole book (D-1692).
        $inStock = function (int $order) use ($orders): bool {
            static $booked = null;
            static $closed = null;

            if ($booked === null) {
                $s      = $this->stock->structure();
                $lots   = $this->stock->table('lot');
                $booked = [];

                foreach ($lots->ids() as $lot) {
                    $booked[(int) $lots->first($lot, $s->field('lot_purchase'))] = true;
                }

                $closed = NotStocked::purchases($s, $this->stock->table('purchase'));
            }

            return NotStocked::allIn($this->stock->structure(), $orders, $order, $booked, $closed);
        };

        foreach ($orders->ids() as $id) {
            $group = match (true) {
                ($end = $p->endState($id, $orders, $brackets, $into, $placed, $today, $days)) !== '' => $end,
                $p->isDemand($id, $orders)                                                           => 'bedarf',
                $p->isSupplierDraft($id, $orders)                                                    => 'bestellen',
                $p->isOrdered($id, $orders) && ($dates[$id]['received'] ?? '') === '' && ! $inStock($id)  => 'bestellt',
                $p->isCancelled($id, $orders) && $this->madeHere($id, $orders, $purchases)            => 'verworfen',
                default                                                                              => null,
            };

            if ($group !== null) {
                $groups[$group][] = $id;
            }
        }

        return $groups;
    }

    /**
     * The things under their minimum, counting what is already wanted or ordered. D-1088: «Nachbestellen» counts the
     * available stock — stock less what is reserved and, since W1-07, what is blocked (D-1342) — not the stock.
     *
     * @return array<int, array{name: string, stock: float, minimum: float, open: float, lead: int, proposed: int}>
     */
    private function reorderRows(Table $orders, Table $purchases): array
    {
        $s      = $this->stock->structure();
        $lager  = $this->stock->table('lager');
        $ledger = $this->stock->ledger();
        $things = $this->stock->things();
        $open   = $this->stock->purchasing()->openQuantities($orders, $purchases, $this->stock->receivedPurchases());
        $held   = $this->stock->unavailableByThing();
        $minima = [];
        $out    = [];

        foreach ($lager->ids() as $record) {
            $thing   = (int) $lager->first($record, $s->field('lager_thing'));
            $minimum = (float) ($lager->first($record, $s->field('lager_min')) ?? 0);

            if ($thing > 0 && $minimum > 0.0 && $things->lagerOf($thing) === $record) {
                $minima[$thing] = $minimum;
            }
        }

        // N1 (2.0, provisional): with a source's lead time the point rises by what is used meanwhile; its minimum order quantity
        // sets the least to order. Without either field this is the plain minimum, as before.
        $terms = $this->stock->reorderTerms(array_keys($minima));
        $use   = $terms === [] ? [] : $this->stock->usedPerDay(current_time('Y-m-d'));

        foreach ($minima as $thing => $minimum) {
            $lead  = $terms[$thing]['lead'] ?? 0;
            $point = \TaxmodStock\Core\ReorderPoint::point($minimum, $use[$thing] ?? 0.0, $lead);
            $stock = $ledger->stockOf($thing) - ($held[$thing] ?? 0.0);
            $come  = $open[$thing] ?? 0.0;

            if ($stock + $come < $point) {
                $out[$thing] = ['name' => $things->name($thing), 'stock' => $stock, 'minimum' => $point, 'open' => $come, 'lead' => $lead,
                    'proposed' => \TaxmodStock\Core\ReorderPoint::quantity($point, $stock, $come, $terms[$thing]['moq'] ?? 0.0)];
            }
        }

        uasort($out, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return $out;
    }

    /** @param array<int, array{name: string, stock: float, minimum: float, open: float, proposed: int}> $rows */
    private function reorderList(array $rows): string
    {
        $html = '<p class="description">' . esc_html__('Material below the minimum stock (available stock plus already wanted or ordered). Select and «Take into demand».', 'taxmod-stock') . '</p>'
            . $this->bulkBar('nachbestellen', ['pick' => __('Take into demand', 'taxmod-stock')], count($rows));
        $body = '';

        // B18: a discontinued material says so in the reorder list, with its successor to order instead.
        $gone = $this->stock->discontinued();
        $next = $this->stock->recordLabels(array_values(array_filter(array_intersect_key($gone, $rows))));

        foreach ($rows as $thing => $row) {
            $note  = ! isset($gone[$thing]) ? '' : '<br><em class="taxmod-warning">' . ($gone[$thing] > 0
                ? sprintf(/* translators: %s: the successor material, linked */ esc_html__('discontinued, successor: %s', 'taxmod-stock'), \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($gone[$thing], 'daten'), (string) ($next[$gone[$thing]] ?? '#' . $gone[$thing])))
                : esc_html__('discontinued', 'taxmod-stock')) . '</em>';
            $body .= ListPage::row(self::BULK_FORM, (string) $thing, [
                \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, 'bestand'), $row['name']) . $note,
                esc_html(ListPage::number($row['stock'])),
                esc_html(ListPage::number($row['minimum'])),
                esc_html(ListPage::number($row['open'])),
                esc_html($row['lead'] > 0 ? sprintf(/* translators: %d: days */ _n('%d day', '%d days', $row['lead'], 'taxmod-stock'), $row['lead']) : '—'),
            ], ListPage::iconButton('cart', __('Reorder', 'taxmod-stock'), self::reorderUrl($thing)), '');
        }

        $body = $body !== '' ? $body : '<tr class="no-items"><td colspan="7">' . esc_html__('Everything above the minimum stock.', 'taxmod-stock') . '</td></tr>';

        return $html . \Taxmod\WordPress\Admin\Table::list([[__('Material', 'taxmod-stock'), ''], [__('Available', 'taxmod-stock'), '7em'], [__('Reorder point', 'taxmod-stock'), '9em'], [__('In transit / wanted', 'taxmod-stock'), '11em'], [__('Lead time', 'taxmod-stock'), '7em']], $body);
    }

    /**
     * The dialog of «Nachbestellen»: quantity per thing, and the demand to add to — an open one or a new one.
     *
     * @param list<int> $demands
     */
    private function reorderDialog(array $demands, Table $orders, Table $purchases): string
    {
        $s       = $this->stock->structure();
        $things  = array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) ($_GET['things'] ?? '')))))));
        $labels  = $this->stock->recordLabels($things);
        $ledger  = $this->stock->ledger();
        $lager   = $this->stock->table('lager');
        $open    = $this->stock->purchasing()->openQuantities($orders, $purchases, $this->stock->receivedPurchases());
        $held    = $this->stock->unavailableByThing();
        $units   = $this->stock->unitWords($things);
        $choices = [];

        if ($things === []) {
            return '<p>' . esc_html__('No material chosen.', 'taxmod-stock') . '</p>';
        }

        foreach ($demands as $demand) {
            $choices[(string) $demand] = (string) $orders->first($demand, $s->field('label')) . ' (#' . $demand . ')';
        }

        // D-1377: «Abbrechen» goes back in this tab, as «Hinzufügen» does — never into the tab of the page it came from.
        $return = StockPage::returnUrl((string) ($_GET['return'] ?? ''));
        $html   = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-reorder-box">'
            . $this->hidden('reorder', 'neu')
            . ($return === '' ? '' : '<input type="hidden" name="return" value="' . esc_attr(rawurlencode($return)) . '">')
            . Screen::title(__('Reorder', 'taxmod-stock'), 'taxmod-flush-top')
            // D-1308: the acts in the toolbar above the form.
            . Bar::buttons([[ListPage::button(__('Add', 'taxmod-stock'))], [ListPage::button(__('Cancel', 'taxmod-stock'), $return === '' ? self::url(['tab' => 'nachbestellen']) : $return, attributes: ['target' => '_self'])]]);
        $rows  = [];
        // N1: the same point and least quantity as the list «Nachbestellen».
        $terms = $this->stock->reorderTerms($things);
        $use   = $terms === [] ? [] : $this->stock->usedPerDay(current_time('Y-m-d'));

        foreach ($things as $thing) {
            $record  = $this->stock->things()->lagerOf($thing);
            $minimum = $record === null ? null : $lager->first($record, $s->field('lager_min'));
            $stock   = $ledger->stockOf($thing) - ($held[$thing] ?? 0.0);
            $come    = $open[$thing] ?? 0.0;
            $point   = $minimum === null || $minimum === '' ? null : \TaxmodStock\Core\ReorderPoint::point((float) $minimum, $use[$thing] ?? 0.0, $terms[$thing]['lead'] ?? 0);
            $rows[]  = [esc_html(($labels[$thing] ?? '') . ' (' . \Taxmod\WordPress\Admin\ObjectNumber::text('M', $thing) . ')'), esc_html(ListPage::number($stock)), esc_html($minimum === null || $minimum === '' ? '—' : ListPage::number((float) $minimum)), esc_html(ListPage::number($come)),
                // D-1436/D-1500: the quantity with the unit the Lager counts this material in.
                ListPage::quantity('quantity[' . $thing . ']', $units[$thing] ?? '', (string) ($point === null ? Purchasing::proposedQuantity(null, $stock, $come) : \TaxmodStock\Core\ReorderPoint::quantity($point, $stock, $come, $terms[$thing]['moq'] ?? 0.0)))];
        }

        $html .= \Taxmod\WordPress\Admin\Table::plain([[__('Material', 'taxmod-stock')], [__('Available', 'taxmod-stock'), GridMarkup::NUMBER], [__('Minimum stock', 'taxmod-stock'), GridMarkup::NUMBER],
            [__('In transit / wanted', 'taxmod-stock'), GridMarkup::NUMBER], [__('Quantity', 'taxmod-stock')]], $rows);

        // Stefan 01.01.2027 «gebe ich einen neuen Namen an, aber … in den schon vorhandenen Bedarf»: the last open demand stood
        // preselected and won over the typed name. Now «Neuer Bedarf» stands first, and a typed name always makes a new one.
        return $html . '<p><label>' . esc_html__('Into demand', 'taxmod-stock') . ' ' . SelectMarkup::of('demand', $choices, null, nothingWord: __('— New demand —', 'taxmod-stock')) . '</label> '
            . '<label>' . esc_html__('Name of the new demand', 'taxmod-stock') . ' ' . ListPage::field(InputKind::Line, 'name', '', ['size' => 40, 'placeholder' => __('e.g. project or «refill stock»', 'taxmod-stock')]) . '</label></p></form>';
    }

    private function orderRow(string $tab, int $order, Table $orders, Table $purchases, bool $open): string
    {
        $s        = $this->stock->structure();
        $p        = $this->stock->purchasing();
        $lines    = array_map('intval', $orders->all($order, $s->field('order_lines')));
        $merchant = $p->merchantOf($order, $orders);
        $label    = $this->titleOf($order, $orders);
        $number   = $s->hasField('order_number') ? (string) $orders->first($order, $s->field('order_number')) : '';
        $sourced  = $tab === 'bedarf' ? $this->sourcedFrom($order, $orders, $purchases) : [];
        $count    = sprintf(/* translators: %d: positions */ _n('%d position', '%d positions', count($lines), 'taxmod-stock'), count($lines))
            . ($sourced === [] ? '' : ' · ' . sprintf(/* translators: %d: positions at a supplier */ __('%d at the supplier', 'taxmod-stock'), count($sourced)));
        // D-1320, his word 2026-11-14 «von bedarf muss man doch auf bestellen und nicht auf nochmal bestellen»: a copy only of
        // what was ordered or dropped; a demand's own step is «Bestellen», which opens its choice of merchant.
        $buttons  = $this->rowButtons($tab, $order);

        $page     = self::url(in_array($tab, ['bedarf', 'beendet', 'archiviert'], true) ? ['tab' => $tab, 'bedarf' => $order] : ['tab' => $tab, 'order' => $order]);
        // Stefan 08.12. «entspricht wieder nicht den vorgaben»: every reference linked — the supplier to its contact, the positions to the order.
        $firm     = $merchant === '' ? null : $this->stock->firmOf($merchant);

        return ListPage::row(self::BULK_FORM, (string) $order, [
            '<strong>' . \Taxmod\WordPress\Admin\Link::to($page, $label === '' ? '#' . $order : $label) . '</strong> <span class="description">#' . esc_html((string) $order) . ($number === '' ? '' : ' · ' . esc_html($number)) . '</span>',
            // D-1743: a demand names the shops of its comparison («Angefragt bei») where an order names its merchant.
            $tab === 'bedarf' && $merchant === '' ? $this->askedText($order)
                : ($firm === null ? esc_html($merchant === '' ? '—' : $merchant) : \Taxmod\WordPress\Admin\Link::to(ContactsPage::url(['tab' => (string) $firm['node'], 'kontakt' => (string) $firm['record']]), $merchant)),
            \Taxmod\WordPress\Admin\Link::to($page, $count),
        ], $buttons, '', false);
    }

    /**
     * Where a demand or a supplier's draft opens in «Einkauf»; null for any other order (it belongs to «Wareneingang»).
     * Stefan 12.12.: a link from the material page sent the demand 68480 to «Angekommen», without its ticks.
     */
    public static function draftUrl(int $order): ?string
    {
        $stock  = new StockService();
        $orders = $stock->table('order');

        if (! $orders->has($order)) {
            return null;
        }

        $p = $stock->purchasing();

        return match (true) {
            $p->isDemand($order, $orders)        => self::url(['tab' => 'bedarf', 'bedarf' => $order]),
            $p->isSupplierDraft($order, $orders) => self::url(['tab' => 'bestellen', 'order' => $order]),
            default                              => null,
        };
    }

    /** Where an order a demand went into opens: its draft or its placed order here, else its view in the goods receipt. */
    private function orderLink(int $order, Table $orders): string
    {
        $p = $this->stock->purchasing();

        return match (true) {
            $p->isSupplierDraft($order, $orders) => self::url(['tab' => 'bestellen', 'order' => $order]),
            $p->isOrdered($order, $orders)       => self::url(['tab' => 'bestellt', 'order' => $order]),
            default                              => InboundPage::orderUrl($order, ''),
        };
    }

    /**
     * His word 2026-11-14 «noch eine Position hinzufügen … einfach ein Material wählen»: a material and its quantity into this
     * demand or draft — the same way as «Nachbestellen». The dialog sits inside its form, so the chooser's choice goes along.
     */
    private function addDialog(int $order, string $tab): string
    {
        return self::addScript() . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline taxmod-stock-add-form">' . $this->hidden('add', $tab)
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '">'
            . ListPage::dialogAction('taxmod-stock-add-' . $order, __('Add position', 'taxmod-stock'), __('Add position', 'taxmod-stock'),
                '<span class="taxmod-block">' . esc_html__('Material', 'taxmod-stock') . '</span>' . (new StockPage($this->stock))->materialPickerWithMask('thing', 'add-' . $order)
                . '<label class="taxmod-block taxmod-space-above-half">' . esc_html__('Quantity', 'taxmod-stock') . '<br>' . ListPage::quantity('quantity', '') . '</label>'
                . '<p class="taxmod-stock-add-note" hidden></p>',
                'op', 'add', __('Add', 'taxmod-stock'))
            . (new StockPage($this->stock))->newThingMask('add-' . $order)
            . '</form>';
    }


    /** The position «add» wrote (0: none found) — the quotes after a material made from a part number open on it. */
    private int $addedLine = 0;

    /**
     * «Position hinzufügen»: `$thing` with its quantity into `$demand`, the written position kept in {@see self::$addedLine} — the
     * one record the write made, else (parts of a composition carry no ref) the demand's line of this material.
     *
     * @return array<string, mixed>
     */
    private function added(int $demand, int $thing, string $quantity): array
    {
        $answer = $this->stock->addToDemand([$thing => $quantity], $demand, '');
        $made   = array_values(array_filter((array) ($answer['refs'] ?? []), static fn (mixed $id, mixed $ref): bool => preg_match('/^k\d+$/', (string) $ref) === 1, ARRAY_FILTER_USE_BOTH));

        if (count($made) === 1) {
            $this->addedLine = (int) $made[0];

            return $answer;
        }

        $fresh = new StockService();
        $s     = $fresh->structure();
        $lines = $fresh->table('purchase');

        foreach ($fresh->table('order')->all($demand, $s->field('order_lines')) as $line) {
            if ((int) ($lines->first((int) $line, $s->field('purchase_model')) ?? 0) === $thing) {
                $this->addedLine = (int) $line;
            }
        }

        return $answer;
    }

    /**
     * Stefan 01.01.2027: the quotes page of `$line` in `$demand`, searched by `$part` in the shops the page would tick — the shops'
     * hits with «Zuordnen» (Art.-Nr., price).
     *
     * @return array<string, mixed>
     */
    private function quotesOf(int $demand, int $line, string $part): array
    {
        return ['tab' => 'angebote', 'order' => $demand, 'purchase' => $line, 'q' => \TaxmodStock\Core\PartNumber::of($part) ?: $part, 'suchen' => 1,
            'shops' => array_values(array_unique([...$this->stock->askedFirms($demand), ...$this->stock->standardShops()]))];
    }

    /** The buttons of an order in its tab — in its row and on its own page alike. */
    private function rowButtons(string $tab, int $order, bool $inRow = true): string
    {
        $again    = in_array($tab, ['beendet', 'archiviert'], true) ? $this->button('again', $order, 0, __('Copy as new demand', 'taxmod-stock'), $tab, $inRow, row: true)
            : (in_array($tab, ['bestellt', 'verworfen'], true) ? $this->button('again', $order, 0, __('Order again', 'taxmod-stock'), $tab, false, row: true)
            : ($tab === 'bedarf' ? ListPage::iconButton('cart', __('Place order', 'taxmod-stock'), self::url(['tab' => 'bedarf', 'bedarf' => $order]), primary: true) . ' '
            // Nacht-Review 12.12. (lager-rest Nr. 7, D-1683): filled only in a list row (`$inRow`), never in the bar of the order's page.
            // D-1683 (Stefan 08.12.): the draft's main function — order at the supplier on its page (cart file, «Als bestellt markieren»).
            // Stefan 09.12. «beim Händler bestellen passiert nichts … erwartet, dass zumindest ein Download kommt»: the cart file itself.
            : ($tab === 'bestellen' && $inRow ? $this->button('cart', $order, 0, __('Order at the supplier: download cart file', 'taxmod-stock'), $tab, true, row: true) : '')));
        // Earth 2026-12-03 (his word «privat nicht einlagern für den ganzen Kauf»): the whole order private wherever it still has an
        // open purchase, and its way back once one is closed (D-1611).
        return $again . $this->privateButtons($tab, $order, $inRow) . match ($tab) {
            // D-1743: the way back of «Angebot angefragt» in the list row too.
            'bedarf'    => ($inRow && $this->stock->askedFirms($order) !== [] ? $this->button('unaskall', $order, 0, __('Remove queried shops', 'taxmod-stock'), $tab, false, __('Remove all queried shops of this demand? Their columns disappear; orders stay.', 'taxmod-stock'), true) : '')
                . $this->button('discard', $order, 0, __('Discard', 'taxmod-stock'), $tab, false, __('Discard? It is cancelled, not deleted, and can be restored under «Discarded».', 'taxmod-stock'), true),
            // Stefan 08.12.: the whole draft back into its demand — the way back of «Bestellen bei …» (D-1611).
            // Plan 1.1 P2 (Aktionen-Matrix Nr. 7): «Als bestellt markieren» in the row too; the number can be typed on the order later.
            'bestellen' => ($inRow ? $this->button('ordered', $order, 0, __('Mark as ordered', 'taxmod-stock'), $tab, false, __('Mark as ordered without an order number? You can type it on the order later; «Back to draft» under «Ordered» takes it back.', 'taxmod-stock'), true) : '')
                . ($this->stock->purchasing()->hasDemandLines($order, $this->stock->table('order'), $this->stock->table('purchase'))
                    ? $this->button('unsourceall', $order, 0, __('All positions back into the demand', 'taxmod-stock'), $tab, false, __('All positions from a demand back into the demand? An empty order is cancelled.', 'taxmod-stock'), true) : '')
                . $this->button('discard', $order, 0, __('Discard', 'taxmod-stock'), $tab, false, __('Discard? It is cancelled, not deleted, and can be restored under «Discarded».', 'taxmod-stock'), true),
            'beendet', 'archiviert' => '',
            'bestellt'  => $this->button('back', $order, 0, __('Back to draft', 'taxmod-stock'), $tab, false, row: true)
                // Nacht-Review 12.12. (lager-rest Nr. 9): this order in the goods receipt, not the list «Bestellt» (the page opens it at the stage it stands in).
                . ListPage::iconButton('download', __('Goods in', 'taxmod-stock'), InboundPage::url(['tab' => 'ordered', 'order' => $order]), primary: $inRow),
            default     => $this->button('restore', $order, 0, __('Restore', 'taxmod-stock'), $tab, $inRow, row: true),
        };
    }

    /**
     * Earth 2026-12-03 (his word «privat nicht einlagern für den ganzen Kauf»): the whole order private wherever it still has an
     * open purchase, and its way back once one is closed (D-1611) — in a row, on an order's page and on a demand's page alike.
     */
    private function privateButtons(string $tab, int $order, bool $inRow = false): string
    {
        $html = ($this->stock->openPurchasesOf($order) > 0 ? $this->button('private', $order, 0, __('Whole order private (do not put away)', 'taxmod-stock'), $tab, false, row: true) : '')
            . ($this->stock->closedPurchasesOf($order) > 0 ? $this->button('unprivate', $order, 0, __('Undo do-not-put-away (whole order)', 'taxmod-stock'), $tab, false, row: true) : '');

        // Nacht-Review 12.12., A11: pressed on a page of its own, the act comes back to that page — from a list row to the list.
        return $inRow ? $html : str_replace('</form>', '<input type="hidden" name="detail" value="1"></form>', $html);
    }

    /**
     * D-1183 for Einkauf, D-1675 (Stefan 08.12. «bestellungskopf könnte hier hin restlichen knöpfe fehlen wie massen bearbeitung
     * vor zurück»): a draft, an order or a dropped one as the modeller's record page — the order's head (supplier, status,
     * number, date) in the summary, the status arrows, every act in the bar (step forward, way back, acts on the ticked
     * positions), the positions below with a tick each.
     *
     * @return array<string, mixed>
     */
    private function orderView(string $tab, int $order, Table $orders, Table $purchases): array
    {
        $s        = $this->stock->structure();
        $p        = $this->stock->purchasing();
        $label    = $this->titleOf($order, $orders);
        $names    = ['bestellen' => __('Place order', 'taxmod-stock'), 'bestellt' => __('Ordered', 'taxmod-stock'), 'verworfen' => __('Discarded', 'taxmod-stock')];
        $lines    = array_map('intval', $orders->all($order, $s->field('order_lines')));
        $merchant = $p->merchantOf($order, $orders);
        // Earth 28.12. (D-1854): Amazon orders carry the firm as a reference only, their text empty — the reference first, as in
        // Wareneingang (firmOfOrder), the text as fallback.
        $firmId   = $this->stock->firmOfOrder($order);
        $supplier = $firmId === null ? $merchant : (string) (array_replace([], ...array_values($this->stock->firms() ?: [[]]))[$firmId] ?? $merchant);
        $firm     = $supplier === '' ? null : $this->stock->firmOf($supplier);
        $number   = $s->hasField('order_number') ? (string) $orders->first($order, $s->field('order_number')) : '';
        $date     = $s->hasField('order_date') ? (string) $orders->first($order, $s->field('order_date')) : '';
        // The ticks serve several acts, so the form carries no «op» of its own: each button sends its own.
        $form     = $tab === 'bestellen' && $lines !== [] ? 'taxmod-stock-draft-move' : '';
        $draft    = $form !== '';
        $hold     = $form === '' ? '' : '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '"' . \TaxmodStock\WordPress\Plugin::leaves() . '>'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false)
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '"></form>';
        // Stefan 08.12. (D-1611): in a draft the ticked positions go back into their demand together.
        $back     = $draft && $p->hasDemandLines($order, $orders, $purchases);
        $confirm  = __('Remove ticked positions? «Reorder» creates them again.', 'taxmod-stock');
        // The confirm dialog's script, as ListPage::confirm() brings it.
        $draft && ListPage::confirm($confirm);
        $ticked   = $draft ? [$this->moveDialog($order, $tab, $form, $orders),
            ...($back ? [ListPage::button(__('Ticked back into demand', 'taxmod-stock'), '', false, 'op', 'unsourcemany', $form, icon: 'undo')] : []),
            ListPage::button(__('Remove ticked', 'taxmod-stock'), '', false, 'op', 'removemany', $form, icon: 'trash', attributes: ['data-taxmod-confirm' => $confirm])] : [];

        // Stefan 09.12. «oben die Kopfdaten … dann die Buttons … dann die Auflistung»: the head's fields at the top, editable while
        // the order is open; «Speichern» in the bar saves them with the quantities, «Als bestellt markieren» takes the number from them.
        $open     = in_array($tab, ['bestellen', 'bestellt'], true);
        $save     = self::quantitiesForm($order);
        $this->drawnForm = $open;
        $saveForm = $open ? '<form method="post" id="' . esc_attr($save) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . $this->hidden('quantities', $tab)
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '"></form>' : '';
        $head     = $open ? $this->stock->orderHeadControls($order, $save) : [];
        $cart     = $tab === 'bestellen' && $merchant !== '' ? $this->cartButtons($order, $merchant) : ['bar' => '', 'notice' => ''];
        $step     = $tab === 'bestellen' ? [ListPage::button(__('Mark as ordered', 'taxmod-stock'), '', false, 'act', 'ordered', $save, icon: 'yes')] : [];

        $facts = [
            [__('Supplier', 'taxmod-stock'), $firm === null ? esc_html($supplier === '' ? '—' : $supplier) : \Taxmod\WordPress\Admin\Link::to(ContactsPage::url(['tab' => (string) $firm['node'], 'kontakt' => (string) $firm['record']]), $supplier)],
            [__('Order number', 'taxmod-stock'), esc_html($number === '' ? '—' : $number)],
            [__('Ordered on', 'taxmod-stock'), esc_html($date === '' ? '—' : ListPage::date(substr($date, 0, 10)))],
            [__('Positions', 'taxmod-stock'), esc_html((string) count($lines))],
        ];
        // 2.0 item 50a (Stefan 2026-12-23): a later payment's amount sits in the fees and so in the total; it shows here once
        // more with its day and the payment's receipt code.
        $later = $this->laterPayments($number);

        if ($later !== '') {
            $facts[] = [__('Later payments', 'taxmod-stock'), $later];
        }
        // Stefan 2026-12-26 «dass der Request dafür irgendwo erscheint»: every question the shop sent, whatever became of its mail.
        $asked = $this->questions($number);

        if ($asked !== '') {
            $facts[] = [__('Questions from the shop', 'taxmod-stock'), $asked];
        }
        // Stefan 2026-12-18: the head every record page has — the facts while the order is closed. Stefan 2026-12-28: only the
        // supplier's logo stands there, the materials' pictures in the positions' first column; no logo, no picture.
        // Open, its fields stay editable below the head.
        $recordHead = [
            'record'   => $order,
            'line'     => esc_html(sprintf(/* translators: %d: record id */ __('No. %d', 'taxmod-stock'), $order)) . ($firm === null ? '' : ' · ' . $facts[0][1]),
            'facts'    => $head === [] ? $facts : [],
            'pictures' => $firm === null ? [] : [(int) $firm['record']],
        ];
        // D-1665 (G24): the head's fields in the renderer's form layout, not a table of its own.
        $summary = ($head === [] ? '' : ListPage::form([...array_values(array_map(static fn (array $f): array => ['label' => $f['name'], 'control' => $f['control']], $head)),
            ...($later === '' ? [] : [['label' => __('Later payments', 'taxmod-stock'), 'control' => $later]]),
            ...($asked === '' ? [] : [['label' => __('Questions from the shop', 'taxmod-stock'), 'control' => $asked]])]))
            . $saveForm;

        return [
            'kind'      => __('Order', 'taxmod-stock'),
            'name'      => $label === '' ? '#' . $order : $label,
            'back'      => self::url(['tab' => $tab]),
            'backLabel' => sprintf(/* translators: %s: tab */ __('Back to «%s»', 'taxmod-stock'), $names[$tab]),
            'head'      => $recordHead,
            'summary'   => $summary,
            // D-1500/D-1675: the order's place in the purchasing steps; a dropped one stands beside them.
            'status'    => \Taxmod\WordPress\Admin\StatusBar::status([['bedarf', __('Demand', 'taxmod-stock')], ['bestellen', __('Draft', 'taxmod-stock')], ['bestellt', __('Ordered', 'taxmod-stock')], ['beendet', __('Received', 'taxmod-stock')]], $tab),
            'bar'       => \Taxmod\WordPress\Admin\Bar::buttons([
                [...($open ? [$this->saveQuantities($order)] : []), ...($tab === 'bestellen' ? [$this->addDialog($order, $tab)] : [])],
                [...($cart['bar'] === '' ? [] : [$cart['bar']]), ...$step],
                $ticked,
                [$this->rowButtons($tab, $order, false)],
            ]),
            'details'   => $cart['notice'] . $hold . $this->details($tab, $order, $lines, [], $orders, $purchases, $form),
        ];
    }

    /**
     * The shop's questions about the order (filter taxmod_order_questions): «05.12.2026 · 7,94 $ · filed» one below the other, an
     * open one linked to the inbox; empty without any or with an older Modeller.
     */
    private function questions(string $number): string
    {
        $rows = $number === '' ? [] : apply_filters('taxmod_order_questions', [], $number);
        $states = ['open' => __('open in the inbox', 'taxmod-stock'), 'discarded' => __('discarded', 'taxmod-stock'), 'imported' => __('filed', 'taxmod-stock')];
        $lines = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $parts = [ListPage::date((string) ($row['day'] ?? ''))];
            $total = trim((string) ($row['total'] ?? ''));

            if ($total !== '' && (float) $total > 0.0) {
                $parts[] = ListPage::money($total, (string) (($row['currency'] ?? '') ?: 'EUR'));
            }

            $status = (string) ($row['status'] ?? '');
            $text = esc_html(implode(' · ', [...$parts, $states[$status] ?? $status]));
            $reopen = (string) ($row['reopen'] ?? '');
            // D-1611: a question discarded or filed (also by the run itself) stands open again from here.
            $lines[] = $status === 'open'
                ? \Taxmod\WordPress\Admin\Link::to(add_query_arg(['page' => \Taxmod\WordPress\Plugin::INBOX_PAGE], admin_url('admin.php')), implode(' · ', [...$parts, $states['open']]), 'taxmod-error')
                : $text . ($reopen === '' ? '' : ' ' . \Taxmod\WordPress\Admin\Link::to($reopen, __('Open again', 'taxmod-stock')));
        }

        return implode('<br>', $lines);
    }

    /**
     * The order's later payments as the Modeller's inbox took them (filter taxmod_order_later_payments): «20.12.2026 · 12,40 € ·
     * PayPal 1AB…» one below the other; empty without any or with an older Modeller.
     */
    private function laterPayments(string $number): string
    {
        $rows = $number === '' ? [] : apply_filters('taxmod_order_later_payments', [], $number);
        $lines = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $parts = [ListPage::date((string) ($row['day'] ?? '')), ListPage::money((string) ($row['total'] ?? '0'), (string) (($row['currency'] ?? '') ?: 'EUR'))];
            $code = trim((string) ($row['code'] ?? ''));

            if ($code !== '') {
                $parts[] = sprintf(/* translators: %s: PayPal transaction code */ __('PayPal %s', 'taxmod-stock'), $code);
            }

            $reopen = (string) ($row['reopen'] ?? '');
            // D-1611: a later payment the inbox took by itself is taken off again from here (Stefan 2026-12-26).
            $lines[] = esc_html(implode(' · ', $parts)) . ($reopen === '' ? '' : ' ' . \Taxmod\WordPress\Admin\Link::to($reopen, __('Undo', 'taxmod-stock')));
        }

        return implode('<br>', $lines);
    }

    /**
     * @param list<int> $lines
     * @param list<int> $sourced positions of this demand that went to a supplier
     */
    /** @param array<string, mixed>|null $matrix the shops' comparison of a demand (D-1743) */
    private function details(string $tab, int $order, array $lines, array $sourced, Table $orders, Table $purchases, string $pick = '', ?array $matrix = null, string $bulk = ''): string
    {
        $s    = $this->stock->structure();
        $p    = $this->stock->purchasing();
        $edit = in_array($tab, ['bedarf', 'bestellen'], true);
        // Stefan 07.12. «Überlieferung … die Bestellmenge muss angepasst werden»: placed, the quantity still changes until it is received.
        $received = $tab === 'bestellt' ? $this->stock->receivedPurchases() : [];
        $amend    = $edit || $tab === 'bestellt';
        $quantities = self::quantitiesForm($order);
        // Stefan 04.12. (Bild, 0.64.319): fixed widths, or the source form pushed «Bezugsquelle» past the card. 11:24 «speichern immer
        // noch an der position ? doppelte löschbutton ?»: one «Speichern» in the bar (D-1308, D-1671), the row's acts in its last column (D-1668).
        $html = ($amend && $lines !== [] && ! $this->drawnForm ? '<form method="post" id="' . esc_attr($quantities) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . $this->hidden('quantities', $tab)
                . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '"></form>' : '');
        // Stefan 09.12. «Filter fehlt»: the positions as every list (D-1500) — the bar with its filter, the ticks (C5, «Verschieben nach …»),
        // the row's acts in the last column.
        $rows = '';
        // Nacht-Review 12.12. (lager-rest Nr. 24, D-1715): a stored quantity is shown with the page's decimal sign, not as «2.5».
        $shown = static fn (mixed $quantity): string => $quantity === null || $quantity === '' ? '—' : (is_numeric($quantity) ? ListPage::number((float) $quantity) : (string) $quantity);

        $bezug    = $this->bezugLinks([...$lines, ...$sourced], $purchases);
        // Stefan 07.12. «ich würde gerne draufklicken können, damit ich mir das beim Händler anschauen kann»: wherever the order
        // has its supplier; a position that went from a demand to a supplier links at that supplier.
        $merchant = $p->merchantOf($order, $orders);
        $product  = $merchant === '' ? '' : $this->stock->linkTemplates($merchant)['product'];
        $linkAt   = function (string $number, string $shop): string {
            $tpl  = $number === '' || $shop === '' ? '' : $this->stock->linkTemplates($shop)['product'];
            $link = $tpl === '' ? null : \TaxmodStock\Core\PlatformLink::filled($tpl, $number);

            return $link === null ? esc_html($number) : \Taxmod\WordPress\Admin\Link::to($link, $number);
        };
        $firmId   = $merchant === '' ? null : (array_search($merchant, array_replace([], ...array_values($this->stock->firms() ?: [[]])), true) ?: null);
        // D-1692: the sources of these positions' materials in one read, not every Lager record and the whole book.
        $sources  = $matrix !== null ? [] : $this->stock->sourcesOfThings(array_map(static fn (int $line): int => (int) $purchases->first($line, $s->field('purchase_model')), [...$lines, ...$sourced]));

        // Stefan 11.12. «ein bild am anfang würde helfen unnötige positionen schnell zu erkennen»: the material's picture (D-1204)
        // first in the position cell, as in the goods receipt — one read for all positions.
        $models  = array_values(array_unique(array_filter(array_map(static fn (int $line): int => (int) $purchases->first($line, $s->field('purchase_model')), $lines))));
        $thumbs  = $models === [] ? [] : ListPage::thumbnails($this->stock->titleImages($models));
        // Stefan 12.12. «für das Bild eine eigene Spalte … wenn kein Bild da ist, leer … alles gleich aligned».
        $images  = method_exists(ListPage::class, 'showsImages') ? ListPage::showsImages() : $thumbs !== [];
        $picture = static fn (int $thing): array => $images ? [$thumbs[$thing] ?? ''] : [];

        foreach ($lines as $line) {
            $thing  = (int) $purchases->first($line, $s->field('purchase_model'));
            $number = $s->hasField('purchase_number') ? (string) $purchases->first($line, $s->field('purchase_number')) : '';
            $known  = $firmId === null || $thing <= 0 ? [] : ($sources[$thing] ?? []);
            // Stefan 08.12.: the supplier changed in the order's head — a number of another firm is shown as stale, his own stands.
            $at     = SupplierNumber::at($number, $firmId === null ? null : (int) $firmId, $known);
            $number = $at->number;
            // Stefan 07.12. «in der Bestellung … das beim Händler ansehen, um die Menge richtig zu bestimmen»: the number opens the
            // supplier's product page (the firm's «Produkt-Link», D-1249), and the pack it is sold in stands beside it.
            $link   = $number === '' || $product === '' ? null : \TaxmodStock\Core\PlatformLink::filled($product, $number);
            $pack   = '';

            foreach ($known as $row) {
                if ($row->firm !== (int) $firmId) {
                    continue;
                }

                // Stefan 08.12. «Art.-Nr. —» though the material has its «Bezugsquelle» at this supplier: that number stands here.
                if ($number === '' && trim($row->number) !== '') {
                    $number = trim($row->number);
                    $link   = $product === '' ? null : \TaxmodStock\Core\PlatformLink::filled($product, $number);
                }

                if (trim($row->content) !== '' && (float) $row->content > 1.0) {
                    $pack = sprintf(/* translators: %s: pieces in one pack */ __('Pack of %s pcs', 'taxmod-stock'), $row->content);
                }
            }
            $acts   = ($tab === 'bedarf' && $matrix === null ? ListPage::iconButton('cart', __('Order at …', 'taxmod-stock'), '', 'submit', '1', self::sourceFormId($line), primary: true) : '')
                . ($tab === 'bedarf' && has_filter(self::OFFERS) ? ListPage::iconButton('search', __('Quotes', 'taxmod-stock'), self::url(['tab' => 'angebote', 'order' => $order, 'purchase' => $line])) : '')
                . ($tab === 'bestellen' && (int) $purchases->first($line, $s->field('purchase_demand')) > 0 ? $this->button('unsource', $order, $line, __('Back into demand', 'taxmod-stock'), $tab, false, row: true) : '')
                . ($edit ? $this->button('remove', $order, $line, __('Remove position', 'taxmod-stock'), $tab, false, __('Remove position? «Reorder» creates it again.', 'taxmod-stock'), true) : '');
            // C5 (D-1504): the tick sends «positions[]» in the page's form, as before; the rest of the row is the list's (D-1500).
            $tick   = $pick === '' ? '' : ListPage::field(InputKind::Tick, 'positions[]', (string) $line, ['form' => $pick]);
            if ($matrix !== null) {
                // D-1743: in a demand the shops are the columns; the position's number and sources live in its material.
                $rows .= '<tr><th scope="row" class="check-column">' . $tick . '</th><td>' . implode('</td><td>', [...$picture($thing), ($thing > 0 ? \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, 'einkauf'), (string) $purchases->first($line, $s->field('label'))) : esc_html((string) $purchases->first($line, $s->field('label'))))
                    . '<br><span class="description">' . esc_html($thing > 0 ? \Taxmod\WordPress\Admin\ObjectNumber::text('M', $thing) : '#' . $line) . '</span>' . ($bezug[$line] ?? '')
                    . ($tab === 'bedarf' && $thing > 0 ? $this->numberHint($order, $thing, $matrix) : '')
                    . $this->boardLine($thing, (float) ($purchases->first($line, $s->field('purchase_quantity')) ?? 1)),
                    ListPage::field(InputKind::Number, 'quantity[' . $line . ']', (string) ($purchases->first($line, $s->field('purchase_quantity')) ?? '1'), ['min' => '0', 'step' => 'any', 'size' => '5', 'form' => $quantities, 'label' => __('Quantity', 'taxmod-stock')]),
                    ...$this->shopCells($order, $line, $matrix),
                    '<span class="taxmod-stock-row-actions taxmod-row-actions">' . $acts . '</span>',
                ]) . '</td></tr>';

                continue;
            }

            $rows  .= '<tr><th scope="row" class="check-column">' . $tick . '</th><td>' . implode('</td><td>', [...$picture($thing), ($thing > 0 ? \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, 'einkauf'), (string) $purchases->first($line, $s->field('label'))) : esc_html((string) $purchases->first($line, $s->field('label'))))
                . ' <span class="description">#' . esc_html((string) $line) . '</span>' . ($bezug[$line] ?? '')
                . $this->boardLine($thing, (float) ($purchases->first($line, $s->field('purchase_quantity')) ?? 1)),
                ($link === null ? esc_html($number === '' ? '—' : $number) : \Taxmod\WordPress\Admin\Link::to($link, $number))
                . ($at->stale === '' ? '' : '<br><del class="description" title="' . esc_attr(sprintf(/* translators: %1$s: number of another firm, %2$s: supplier */ __('%1$s is another company\'s number, not valid at %2$s', 'taxmod-stock'), $at->stale, $merchant)) . '">' . esc_html($at->stale) . '</del>')
                . ($tab === 'bedarf' && $thing > 0 ? $this->sourceLinks($sources[$thing] ?? [], $linkAt) : '')
                . ($pack === '' ? '' : '<br><span class="description">' . esc_html($pack) . '</span>'),
                ($edit || ($amend && ! isset($received[$line])) ? ListPage::field(InputKind::Number, 'quantity[' . $line . ']', (string) ($purchases->first($line, $s->field('purchase_quantity')) ?? '1'), ['min' => '0', 'step' => 'any', 'form' => $quantities, 'label' => __('Quantity', 'taxmod-stock')]) : esc_html($shown($purchases->first($line, $s->field('purchase_quantity'))))),
                ...($tab === 'bedarf' ? [$this->sourceForm($order, $line, $thing, (string) ($purchases->first($line, $s->field('purchase_quantity')) ?? '1'))] : []),
                '<span class="taxmod-stock-row-actions taxmod-row-actions">' . $acts . '</span>',
            ]) . '</td></tr>';
        }

        foreach ($sourced as $line) {
            $at    = $this->orderOf($line, $orders);
            $state = $at === null ? '' : ($p->isSupplierDraft($at, $orders) ? __('in draft', 'taxmod-stock') : ($p->isOrdered($at, $orders) ? __('ordered', 'taxmod-stock') : __('received or cancelled', 'taxmod-stock')));
            if ($matrix !== null) {
                $rows .= '<tr class="taxmod-faded"><th scope="row" class="check-column"></th>' . ($images ? '<td></td>' : '') . '<td>' . esc_html((string) $purchases->first($line, $s->field('label'))) . ($bezug[$line] ?? '') . '</td>'
                    . '<td>' . esc_html($shown($purchases->first($line, $s->field('purchase_quantity')))) . '</td>'
                    . '<td colspan="' . max(1, count($matrix['shops']) + ($matrix['shops'] === [] ? 0 : 1)) . '">' . esc_html(($at === null ? '' : $p->merchantOf($at, $orders)) . ' · ' . $state) . '</td><td></td></tr>';

                continue;
            }

            $rows .= '<tr class="taxmod-faded"><th scope="row" class="check-column"></th>' . ($images ? '<td></td>' : '') . '<td>' . esc_html((string) $purchases->first($line, $s->field('label'))) . ' <span class="description">#' . esc_html((string) $line) . '</span>' . ($bezug[$line] ?? '') . '</td>'
                . '<td>' . $linkAt($s->hasField('purchase_number') ? (string) $purchases->first($line, $s->field('purchase_number')) : '', $at === null ? '' : $p->merchantOf($at, $orders)) . '</td>'
                . '<td>' . esc_html($shown($purchases->first($line, $s->field('purchase_quantity')))) . '</td>'
                . '<td>' . esc_html(($at === null ? '' : $p->merchantOf($at, $orders)) . ' · ' . $state) . '</td><td></td></tr>';
        }

        $columns = [...($images ? [['', '56px']] : []), ...($matrix !== null
            ? [[__('Position', 'taxmod-stock'), ''], [__('Quantity', 'taxmod-stock'), '6em'], ...array_map(static fn (string $shop): array => [$shop, '10em'], $matrix['shops']), ...($matrix['shops'] === [] ? [] : [[__('Not now', 'taxmod-stock'), ListPage::FIT]])]
            : [[__('Position', 'taxmod-stock'), '30%'], [__('Item no.', 'taxmod-stock'), '15%'], [__('Quantity', 'taxmod-stock'), '8em'], ...($tab === 'bedarf' ? [[__('Source', 'taxmod-stock'), '']] : [])])];
        $count   = count($lines) + count($sourced);
        $rows   .= $count === 0 ? '<tr class="no-items"><td colspan="' . (count($columns) + 2) . '">' . esc_html__('No position.', 'taxmod-stock') . '</td></tr>' : '';
        $label   = sprintf(/* translators: %d: positions */ _n('%d position', '%d positions', $count, 'taxmod-stock'), $count);

        if ($matrix !== null && $matrix['shops'] !== []) {
            // D-1743: the column's own acts (cart file, cart back, remove) above it, the chosen sums below it.
            $head = '<tr class="taxmod-stock-shop-acts"><th scope="row" class="check-column"></th><td colspan="' . ($images ? 3 : 2) . '"></td>';
            $foot = '<tr class="taxmod-stock-shop-sums"><th scope="row" class="check-column"></th><td colspan="' . ($images ? 3 : 2) . '"><strong>' . esc_html__('Chosen (goods value with VAT, without shipping)', 'taxmod-stock') . '</strong></td>';

            foreach ($matrix['shops'] as $shop) {
                $sum   = $matrix['sums'][$shop] ?? ['total' => 0.0, 'count' => 0];
                $head .= '<td><span class="taxmod-row-actions">' . $this->columnActions($order, (int) ($matrix['firm'][$shop] ?? 0), $shop) . '</span></td>';
                // Review 10.12. (M6): the page weighs the picks again as they change ({@see self::pickAssets()}).
                $foot .= '<td class="taxmod-stock-shop-sum" data-shop="' . esc_attr($shop) . '"><strong>' . esc_html(ListPage::money($sum['total'])) . '</strong> · <span>' . esc_html((string) $sum['count']) . '</span> ' . esc_html__('Pos.', 'taxmod-stock')
                    . (isset($sum['shipping']) ? '<br><span class="description">' . esc_html(sprintf(/* translators: %s: amount */ __('+ shipping %s', 'taxmod-stock'), ListPage::money((float) $sum['shipping']))) . '</span>' : '')
                    . (isset($sum['customs']) ? '<br><span class="description">' . esc_html(sprintf(/* translators: %s: amount */ __('+ duty %s', 'taxmod-stock'), ListPage::money((float) $sum['customs']))) . '</span>' : '') . '</td>';
            }

            // Stefan 28.12. «meist alles zusammen bei einem Anbieter»: what everything a shop has costs there alone, with shipping
            // and the EU duty; the cheapest shop that has every priced position is marked.
            $alone = '<tr class="taxmod-stock-shop-whole"><th scope="row" class="check-column"></th><td colspan="' . ($images ? 3 : 2) . '"><strong>' . esc_html__('Everything at one shop (with VAT, shipping and duty)', 'taxmod-stock') . '</strong></td>';

            foreach ($matrix['shops'] as $shop) {
                $whole = $matrix['whole'][$shop] ?? null;

                if ($whole === null) {
                    $alone .= '<td>—</td>';

                    continue;
                }

                $parts  = array_filter([
                    sprintf(/* translators: %s: amount */ __('goods %s', 'taxmod-stock'), ListPage::money($whole['goods'])),
                    $whole['shipping'] > 0.0 ? sprintf(/* translators: %s: amount */ __('+ shipping %s', 'taxmod-stock'), ListPage::money($whole['shipping'])) : '',
                    $whole['customs'] > 0.0 ? sprintf(/* translators: %s: amount */ __('+ duty %s', 'taxmod-stock'), ListPage::money($whole['customs'])) : '',
                ]);
                $best   = ($matrix['best'] ?? null) === $shop;
                $alone .= '<td class="taxmod-stock-shop-alone' . ($best ? ' taxmod-stock-shop-best' : '') . '"><strong>' . esc_html(ListPage::money($whole['total'])) . '</strong> · '
                    . esc_html(sprintf(/* translators: 1: positions the shop has, 2: priced positions */ __('%1$d/%2$d Pos.', 'taxmod-stock'), $whole['count'], (int) ($matrix['priced'] ?? 0)))
                    . implode('', array_map(static fn (string $part): string => '<br><span class="description">' . esc_html($part) . '</span>', $parts))
                    . ($best ? '<span class="taxmod-record-chips"><span class="taxmod-record-chip">' . esc_html__('cheapest with everything', 'taxmod-stock') . '</span></span>' : '') . '</td>';
            }

            $rows = $head . '<td></td><td></td></tr>' . $rows . $foot . '<td></td><td></td></tr>' . $alone . '<td></td><td></td></tr>';
        }

        if ($matrix !== null && $matrix['shops'] !== []) {
            self::pickAssets();
        }

        if ($matrix !== null) {
            // Stefan 10.12. «die Anzahl Positionen unter die Tabelle»; «Verschieben nach …» acts on the ticked rows, so it stands in the list's bar.
            return $html . \Taxmod\WordPress\Admin\Bar::list('', '', '', false, $bulk)
                . \Taxmod\WordPress\Admin\Table::list($columns, $rows, '', true)
                // E25 (e2e): the picks here are not stored — the head's «Ausgewählt» counts what went into a supplier's order, so
                // the line says which is which instead of «gewählt» beside «Ausgewählt 0».
                . '<p class="description">' . ($matrix['shops'] === [] ? esc_html($label) : sprintf(/* translators: 1: positions, 2: picked, 3: shops, 4: shops loaded */ esc_html__('%1$s · %2$s marked in the comparison (count as «Selected» once in a supplier order) · %3$d shops · %4$d loaded', 'taxmod-stock'),
                    esc_html($label), '<span class="taxmod-stock-picked">' . count($matrix['pick']) . '</span>', count($matrix['shops']), count($matrix['shops']) - count($matrix['asked']))) . '</p>';
        }

        return $html . \Taxmod\WordPress\Admin\Bar::list($label, '', '', false)
            . \Taxmod\WordPress\Admin\Table::list($columns, $rows, '', true);
    }


    /**
     * Stefan 07.12. «draufklicken … beim Händler anschauen»: in a demand the material's «Bezugsquellen», each its number linked
     * to that supplier's product page.
     *
     * @param list<\TaxmodStock\Core\SourceRow> $sources the material's sources
     * @param \Closure(string, string): string $linkAt number, shop → markup
     */
    private function sourceLinks(array $sources, \Closure $linkAt): string
    {
        $names = array_replace([], ...array_values($this->stock->firms() ?: [[]]));
        $out   = [];

        foreach ($sources as $row) {
            if (trim($row->number) !== '' && $row->firm !== null && isset($names[$row->firm])) {
                $out[] = esc_html($names[$row->firm]) . ': ' . $linkAt($row->number, (string) $names[$row->firm]);
            }
        }

        return $out === [] ? '' : '<br><span class="description">' . implode('<br>', $out) . '</span>';
    }

    /**
     * Stefan 07.12.: what each position is wanted for — its Bezug as a link to the page of the module that answers for it
     * (`taxmod_record_home`, D-1483), else its name. Read in one go for the shown positions (CD-7).
     *
     * @param list<int> $lines
     * @return array<int, string> position → «für …» markup
     */
    private function bezugLinks(array $lines, Table $purchases): array
    {
        $p    = $this->stock->purchasing();
        $refs = [];

        foreach ($lines as $line) {
            $reference = $p->referenceOf($line, $purchases);

            if ($reference > 0) {
                $refs[$line] = $reference;
            }
        }

        if ($refs === []) {
            return [];
        }

        $ids    = array_values(array_unique($refs));
        $labels = $this->stock->recordLabels($ids);
        $nodes  = $this->stock->nodesOf($ids);
        $out    = [];

        foreach ($refs as $line => $reference) {
            $node  = (int) ($nodes[$reference] ?? 0);
            $home  = (string) apply_filters('taxmod_record_home', null, $reference, $node, $node);
            $name  = (string) ($labels[$reference] ?? '#' . $reference);
            $out[$line] = '<br><span class="description">' . esc_html__('for', 'taxmod-stock') . ' '
                . ($home === '' ? esc_html($name) : \Taxmod\WordPress\Admin\Link::to(LogisticsShell::withOrigin($home, __('Purchasing', 'taxmod-stock')), $name)) . '</span>';
        }

        return $out;
    }

    private static function quantitiesForm(int $order): string
    {
        return 'taxmod-stock-quantities-' . $order;
    }

    private static function sourceFormId(int $purchase): string
    {
        return 'taxmod-stock-source-' . $purchase;
    }

    /** D-1308/D-1671: «Speichern» first in the bar, for the quantities of all positions. */
    private function saveQuantities(int $order): string
    {
        return \Taxmod\Core\Renderer\ControlMarkup::button(\Taxmod\Core\Renderer\Control::saving('submit', '1', __('Save', 'taxmod-stock'), __('Save quantities', 'taxmod-stock'), true, self::quantitiesForm($order)));
    }

    /**
     * Plan 1.3 «Ähnliche Teile, wenn teuer oder nicht lieferbar» (provisional): when no shop has the part in stock for the
     * quantity, or the cheapest costs more than twice the material's own value per piece, the other materials of its group
     * that lie free in the stock are named, each linking to its Bestand.
     *
     * @param list<array<string, mixed>> $ranked
     */
    private function alternativesNote(int $thing, array $ranked, int $quantity): string
    {
        if ($thing <= 0) {
            return '';
        }

        $deliverable = array_filter($ranked, static fn (array $o): bool => ! isset($o['stock']) || ! is_numeric($o['stock']) || (int) $o['stock'] >= $quantity);
        $cheapest    = $ranked[0]['each_ref'] ?? null;
        $own         = $this->stock->valuePerPieceOf($thing);
        $dear        = $cheapest !== null && $own !== null && $own > 0.0 && (float) $cheapest > 2 * $own;

        if ($deliverable !== [] && ! $dear) {
            return '';
        }

        $others = $this->stock->alternativesInStock($thing);

        if ($others === []) {
            return '';
        }

        $things = $this->stock->things();
        $items  = '';

        foreach ($others as $other => $free) {
            $items .= '<li>' . \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($other, 'bestand'), $things->word($other)) . ' · ' . esc_html(sprintf(/* translators: %s: free pieces */ __('%s free', 'taxmod-stock'), ListPage::number($free))) . '</li>';
        }

        $why = $deliverable === [] ? __('No shop has this part in stock for the quantity.', 'taxmod-stock') : __('The cheapest quote costs more than twice the value per piece in stock.', 'taxmod-stock');

        return '<div class="notice notice-info inline"><p>' . esc_html($why . ' ' . __('Similar parts of the same group lie free in stock:', 'taxmod-stock')) . '</p><ul>' . $items . '</ul></div>';
    }

    /**
     * The suppliers' offers for one open position of a demand; «Bestellen bei …» chooses the offer as the position's source,
     * with its number, the price and the quantity to buy (all of it, part of it — the rest stays — or more, a minimum or pack).
     *
     * Stefan 07.12. «da kommt aber nichts … damit kann der Benutzer nichts anfangen»: searched first with the material's own
     * numbers (its «Bezugsquellen», its maker numbers), its name made searchable only when they find nothing; the page says
     * what it asked and what each supplier answered, and below the offers a position is always sourced by hand.
     */
    private function offersView(int $demand, int $purchase, Table $orders, Table $purchases): string
    {
        $s        = $this->stock->structure();
        // D-1667: the offers are priced for whole pieces; a quantity with a fraction asks for the next whole one.
        $quantity = max(1, (int) ceil((float) ($purchases->first($purchase, $s->field('purchase_quantity')) ?? 1)));
        $label    = (string) $purchases->first($purchase, $s->field('label'));
        $thing    = (int) ($purchases->first($purchase, $s->field('purchase_model')) ?? 0);
        $typed    = isset($_GET['q']) ? sanitize_text_field(wp_unslash((string) $_GET['q'])) : '';
        // Nacht-Review 12.12. (lager-rest Nr. 15): back to the demand it came from — a demand opens with `bedarf`.
        $back     = self::url(['tab' => 'bedarf', 'bedarf' => $demand]);

        if (! $orders->has($demand) || ! in_array((string) $purchase, $orders->all($demand, $s->field('order_lines')), true)) {
            throw StockError::notInOrder($purchase);
        }

        // Stefan 30.12. («nicht direkt suchen, sondern dass er in die Suchseite springt … Default-Lieferanten anzeigen … ausgewählt …
        // entweder Suche oder schon eine Artikelnummer»): the page opens with what is known, nothing asked; the shops to ask are
        // ticked (the demand's, else the standard shops); «Search» with the field empty asks by the material's data, with a number
        // only that number — his favourite on top, the known offers below.
        $names   = array_replace([], ...array_values($this->stock->firms() ?: [[]]));
        $askedAt = $this->stock->askedFirms($demand);
        // Stefan 01.01.2027: a bare board is offered at the board makers, a part at the standard shops.
        $offered = array_values(array_unique([...$askedAt, ...$this->stock->shopsFor([$thing])]));
        $run     = isset($_GET['suchen']);
        $ticked  = isset($_GET['shops']) || $run ? array_values(array_intersect(array_map('absint', (array) ($_GET['shops'] ?? [])), $offered)) : ($askedAt !== [] ? $askedAt : $offered);
        $shops   = array_values(array_filter(array_map(static fn (int $firm): string => trim((string) ($names[$firm] ?? '')), $ticked)));
        $inShops = static fn (string $merchant): bool => $shops === [] || array_filter($shops, static fn (string $shop): bool => \TaxmodStock\Core\ApiOffers::sameShop($shop, $merchant)) !== [];
        $queries = ! $run ? [] : ($typed !== '' ? [['query' => $typed, 'why' => __('Your number', 'taxmod-stock'), 'name' => false]] : $this->stock->offerQueries($thing, $label));
        // Stefan 28.12. (Bedarf «Widerstände auffüllen»): a standard part is asked by its value too, in both spellings shops read
        // — «2R7» (Farnell, TME) and «2.7 Ohm» (Mouser) — beside its numbers; equal parts of other makers then come up.
        $valued  = $run && $typed === '' ? array_map(static fn (string $q): array => ['query' => $q, 'why' => __('Value', 'taxmod-stock'), 'name' => false], \TaxmodStock\Core\PartValue::queries($label)) : [];
        $queries = [...array_slice(array_values(array_filter($queries, static fn (array $t): bool => ! $t['name'] || $valued === [])), 0, 4), ...$valued];
        $offers  = [];
        $errors  = [];
        $notes   = [];
        $asked   = [];
        $seen    = [];

        foreach ($queries as $term) {
            // The name only when no number found anything: it finds the most and the least fitting.
            if ($term['name'] && $offers !== []) {
                continue;
            }

            $own     = trim((string) ($term['firm'] ?? ''));

            // A shop's own number of a shop not ticked here is no question of this search.
            if ($own !== '' && ! $inShops($own)) {
                continue;
            }

            $answer  = apply_filters(self::OFFERS, ['list' => [], 'errors' => [], 'notes' => []], $term['query'], $quantity, $own !== '' ? [$own] : $shops);
            $asked[] = $term['query'] . ' (' . $term['why'] . ')';
            // Stefan 28.12. (AliExpress item 1005011922453021 brought EPROMs): a shop's own number is that shop's question — only
            // its exact hit counts, the others' answers to it (word searches) are left out, their notes and errors too.
            $mine    = static fn (string $merchant): bool => $inShops($merchant) && ($own === '' || \TaxmodStock\Core\ApiOffers::sameShop($own, $merchant));
            $errors += array_filter((array) ($answer['errors'] ?? []), static fn (mixed $v, int|string $merchant): bool => $mine((string) $merchant), ARRAY_FILTER_USE_BOTH);
            $notes  += array_filter((array) ($answer['notes'] ?? []), static fn (mixed $v, int|string $merchant): bool => $mine((string) $merchant), ARRAY_FILTER_USE_BOTH);
            $list    = is_array($answer['list'] ?? null) ? array_filter($answer['list'], 'is_array') : [];
            $list    = $own === '' ? array_filter($list, static fn (array $o): bool => $mine((string) ($o['merchant'] ?? ''))) : array_filter($list, static fn (array $o): bool => $mine((string) ($o['merchant'] ?? ''))
                && \TaxmodStock\Core\SourcePack::key((string) ($o['number'] ?? '')) === \TaxmodStock\Core\SourcePack::key($term['query']));

            foreach ($list as $offer) {
                $key = mb_strtolower(trim((string) ($offer['merchant'] ?? '')) . '|' . trim((string) ($offer['number'] ?? '')));

                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $offers[]   = $offer;
                }
            }
        }

        // What the column already knows for this position (answers of the last days, stored prices) — no call; below a search.
        foreach ($typed === '' && $run ? [] : $this->stock->demandCartOffers($demand) as $line) {
            foreach ((int) $line['purchase'] === $purchase ? $line['offers'] : [] as $offer) {
                $key = mb_strtolower(trim((string) ($offer['merchant'] ?? '')) . '|' . trim((string) ($offer['number'] ?? '')));

                if (! isset($seen[$key]) && isset($offer['price']) && is_numeric($offer['price'])) {
                    $seen[$key] = true;
                    $offers[]   = $offer + ['currency' => 'EUR', 'breaks' => [[max(1, (int) ($offer['min'] ?? 1)), (string) $offer['price']]], '_known' => true];
                }
            }
        }

        $ticks = '';

        foreach ($offered as $firm) {
            if (trim((string) ($names[$firm] ?? '')) !== '') {
                $ticks .= '<label class="taxmod-inline">' . ListPage::field(InputKind::Tick, 'shops[]', (string) $firm, ['checked' => in_array($firm, $ticked, true)])
                    . ' ' . esc_html(trim((string) $names[$firm])) . '</label> ';
            }
        }

        $html = '<p><a href="' . esc_url($back) . '">← ' . esc_html__('Back to the demand', 'taxmod-stock') . '</a></p>'
            . Screen::title(sprintf(/* translators: 1: position, 2: quantity */ __('Quotes for %1$s (%2$d pcs)', 'taxmod-stock'), $label, $quantity))
            . '<form method="get" action="' . esc_url(admin_url('admin.php')) . '"><input type="hidden" name="page" value="' . esc_attr(self::PAGE) . '"><input type="hidden" name="tab" value="angebote">'
            . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
            . ($ticks === '' ? '' : '<p>' . esc_html__('Search at:', 'taxmod-stock') . ' ' . $ticks . '</p>')
            . ListPage::field(InputKind::Line, 'q', $typed, ['size' => '40', 'placeholder' => __('Empty: by the material · or the shop\'s item no.', 'taxmod-stock')]) . ' '
            . ListPage::button(__('Search', 'taxmod-stock'), '', true, 'suchen', '1') . '</form>'
            . ($asked === [] ? '<p class="description">' . esc_html__('Nothing asked yet: shown is what the demand already knows. «Search» asks the ticked shops.', 'taxmod-stock') . '</p>'
                : '<p class="description">' . esc_html(sprintf(/* translators: %s: the terms searched */ __('Searched with: %s', 'taxmod-stock'), implode(' · ', $asked))) . '</p>');

        foreach ($errors as $merchant => $error) {
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html($merchant . ': ' . $error) . '</p></div>';
        }

        foreach ($notes as $merchant => $note) {
            $html .= '<p class="description">' . esc_html($merchant . ': ' . $note) . '</p>';
        }

        // Stefan 28.12. (TME showed 10 of many): a shop that found more than it sent says so — the search can then be narrowed.
        $found = [];
        foreach ($offers as $offer) {
            $merchant = trim((string) ($offer['merchant'] ?? ''));
            if (is_numeric($offer['found'] ?? null) && $merchant !== '') {
                $found[$merchant] = [max((int) $offer['found'], $found[$merchant][0] ?? 0), ($found[$merchant][1] ?? 0) + 1];
            }
        }

        foreach ($found as $merchant => [$all, $shown]) {
            $html .= '<p class="description">' . esc_html(sprintf(/* translators: 1: shop, 2: hits found there, 3: hits shown */ __('%1$s: %2$d hits, %3$d shown — narrow the search for the rest.', 'taxmod-stock'), $merchant, $all, $shown)) . '</p>';
        }

        // His wish 2026-12-05: the suppliers side by side — the quantity each really sells, its unit price and that total in
        // euro (ECB rate of today, only shown), cheapest first.
        $rates  = [];
        $rate   = static function (string $currency) use (&$rates): ?float {
            if (! array_key_exists($currency, $rates)) {
                $quote             = class_exists(\Taxmod\WordPress\Currency\EcbRates::class) ? (new \Taxmod\WordPress\Currency\EcbRates())->quoteOn($currency, wp_date('Y-m-d')) : null;
                $rates[$currency]  = $quote === null || ! is_numeric($quote) ? null : (float) $quote;
            }

            return $rates[$currency];
        };
        $rows   = [];
        // Stefan 13.12. «nur die 500er sollten priorisiert werden»: the rows naming more of the material's values first.
        $ranked = OfferComparison::matchFirst(OfferComparison::formFirst(OfferComparison::onePerPart(OfferComparison::rank($offers, $quantity, $rate)), $this->stock->formNameOf($thing)),
            explode('·', $thing > 0 ? (string) ($this->stock->recordLabels([$thing])[$thing] ?? $label) : $label));
        $best   = $ranked[0]['total_ref'] ?? null;
        // Stefan 28.12.: for 2,7 Ω Mouser answered «270K OHM» — a hit naming another value goes last, marked, and cannot be ticked.
        $other  = array_map(static fn (array $offer): ?array => \TaxmodStock\Core\PartValue::other($label, (string) ($offer['description'] ?? ''), (string) ($offer['number'] ?? '')), $ranked);
        // Stefan 28.12. («Unpassendes gehört nicht nach oben»): a hit of exactly a number asked for stands first.
        $exact  = array_map(static fn (array $offer): bool => array_intersect([\TaxmodStock\Core\SourcePack::key((string) ($offer['number'] ?? '')), \TaxmodStock\Core\SourcePack::key((string) ($offer['maker_number'] ?? ''))],
            array_map(static fn (array $t): string => \TaxmodStock\Core\SourcePack::key($t['query']), $queries)) !== [], $ranked);
        // Koordinator 30.12. (10 kΩ ±1 %: TME CF1/4W-10K ±5 %): a looser tolerance is marked only (Stefan 30.12. «5 % ist okay»);
        // a lower power than the material names is marked and goes behind the fitting hits.
        $worse  = array_map(fn (array $offer): array => $this->worseThan($label, (string) ($offer['description'] ?? '')), $ranked);
        // Stefan 30.12. («das wäre mein Favorit»): the hit of the number he typed stands first, marked as his.
        $typedKey = \TaxmodStock\Core\SourcePack::key($typed);
        $fav    = array_map(static fn (array $offer): bool => $typedKey !== '' && in_array($typedKey, [\TaxmodStock\Core\SourcePack::key((string) ($offer['number'] ?? '')), \TaxmodStock\Core\SourcePack::key((string) ($offer['maker_number'] ?? ''))], true), $ranked);
        $order  = array_keys($ranked);
        usort($order, static fn (int $a, int $b): int => [! $fav[$a], $other[$a] !== null, $worse[$a]['weak'], ! $exact[$a], $a] <=> [! $fav[$b], $other[$b] !== null, $worse[$b]['weak'], ! $exact[$b], $b]);
        $picks  = 'taxmod-offer-picks-' . $purchase;
        wp_enqueue_script('taxmod-stock-one-per-shop', plugins_url('assets/one-per-shop.js', dirname(__DIR__, 3) . '/wp_tax_stock.php'), [], (string) TAXMOD_STOCK_VERSION, true);

        foreach ($order as $i) {
            $offer = $ranked[$i];
            $text  = static fn (string $key): string => trim((string) ($offer[$key] ?? ''));
            $otherText = $other[$i] === null ? '' : sprintf(/* translators: 1: the value the shop names, 2: the material's value */ __('Other value: %1$s instead of %2$s', 'taxmod-stock'),
                \TaxmodStock\Core\PartValue::format($other[$i]), \TaxmodStock\Core\PartValue::format(\TaxmodStock\Core\PartValue::ofLabel($label) ?? $other[$i]));
            $differs   = implode(' · ', array_filter([$otherText, $worse[$i]['text']]));
            $wrong = ($fav[$i] ? '<br><strong>★ ' . esc_html__('Your number', 'taxmod-stock') . '</strong>' : '')
                . (! empty($offer['_known']) ? '<br><span class="description">' . esc_html__('Known from the demand, not asked again', 'taxmod-stock') . '</span>' : '')
                . ($worse[$i]['text'] === '' ? '' : '<br><em class="taxmod-warning">' . esc_html($worse[$i]['text']) . '</em>') . ($otherText === '' ? '' : '<br><em class="taxmod-warning">' . esc_html($otherText) . '</em>');
            // Koordinator 28.12.: whether the shop module says the price is net goes along, so the price is kept with tax.
            $net   = is_bool($offer['net'] ?? null) ? ($offer['net'] ? '1' : '0') : '';
            // Stefan 28.12. «mehrfach auswahl … nur eins pro lieferant»: ticked hits are assigned together, one per supplier.
            $tick  = $other[$i] !== null ? '' : '<input type="checkbox" name="picks[]" value="' . esc_attr((string) $i) . '" form="' . esc_attr($picks) . '" data-taxmod-one-per="' . esc_attr(mb_strtolower($text('merchant'))) . '"'
                . ' aria-label="' . esc_attr(sprintf(/* translators: %s: merchant and number */ __('Tick %s', 'taxmod-stock'), $text('merchant') . ' ' . $text('number'))) . '">';

            foreach (['merchant', 'number', 'maker_number', 'url'] as $key) {
                $tick .= $other[$i] !== null ? '' : '<input type="hidden" name="pick[' . esc_attr((string) $i) . '][' . $key . ']" value="' . esc_attr($text($key)) . '" form="' . esc_attr($picks) . '">';
            }

            if ($other[$i] === null) {
                $tick .= '<input type="hidden" name="pick[' . esc_attr((string) $i) . '][euro]" value="' . esc_attr($offer['each_ref'] === null ? '' : (string) round((float) $offer['each_ref'], 4)) . '" form="' . esc_attr($picks) . '">'
                    . '<input type="hidden" name="pick[' . esc_attr((string) $i) . '][stock]" value="' . esc_attr(isset($offer['stock']) && is_numeric($offer['stock']) ? (string) (int) $offer['stock'] : '') . '" form="' . esc_attr($picks) . '">'
                    . '<input type="hidden" name="pick[' . esc_attr((string) $i) . '][net]" value="' . esc_attr($net) . '" form="' . esc_attr($picks) . '">';
            }

            $price = $text('price');
            $total = $offer['total_ref'] === null ? '—' : ListPage::money($offer['total_ref']);
            $rows[] = [$tick, esc_html($text('merchant')), $text('url') === '' ? esc_html($text('number')) : \Taxmod\WordPress\Admin\Link::to($text('url'), $text('number')),
                esc_html(trim($text('maker') . ' ' . $text('maker_number'))), esc_html($text('description')) . $wrong
                    . ((int) ($offer['variants'] ?? 0) > 0 ? '<br><span class="description">' . esc_html(sprintf(/* translators: %d: other packagings of the same part at this shop */ _n('%d more packaging (more expensive for this quantity)', '%d more packagings (more expensive for this quantity)', (int) $offer['variants'], 'taxmod-stock'), (int) $offer['variants'])) . '</span>' : ''),
                // An offer without a stock figure (AliExpress search) is unknown, not «0» (Earth e2e 18.12.).
                esc_html(isset($offer['stock']) && is_numeric($offer['stock']) ? (string) (int) $offer['stock'] : '—'), esc_html($price === '' ? '—' : $price . ' ' . $text('currency')),
                esc_html((string) max(1, (int) ($offer['min'] ?? 1))) . ((int) ($offer['mult'] ?? 1) > 1 ? ' / ×' . esc_html((string) (int) $offer['mult']) : ''),
                esc_html((string) $offer['buy']),
                $best !== null && $offer['total_ref'] === $best ? '<strong>' . esc_html($total) . '</strong>' : esc_html($total),
                // Stefan 12.12. (Karte «Zuordnen, bleibt im Bedarf»): the hit is assigned — number to the material, price into the
                // shop's column of the demand; the position stays there. Main function of the row: the blue square (D-1683).
                // Stefan 30.12. («wenn da irgendwas nicht übereinstimmt, dann sollte er das kenntlich machen»): a hit that differs from
                // the material (value, tolerance, power) asks before it is assigned; it is never ticked along unasked.
                '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-control-row"'
                . ($differs === '' ? '>' : ListPage::confirm(sprintf(/* translators: 1: what differs, 2: the position */ __('%1$s — assign to «%2$s» all the same?', 'taxmod-stock'), $differs, $label)) . '><input type="hidden" name="confirmed" value="1">')
                . $this->hidden('assign', 'bedarf')
                . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
                . '<input type="hidden" name="merchant" value="' . esc_attr($text('merchant')) . '"><input type="hidden" name="number" value="' . esc_attr($text('number')) . '">'
                . '<input type="hidden" name="maker" value="' . esc_attr($text('maker_number')) . '"><input type="hidden" name="url" value="' . esc_attr($text('url')) . '">'
                . '<input type="hidden" name="euro" value="' . esc_attr($offer['each_ref'] === null ? '' : (string) round((float) $offer['each_ref'], 4)) . '">'
                . '<input type="hidden" name="stock" value="' . esc_attr(isset($offer['stock']) && is_numeric($offer['stock']) ? (string) (int) $offer['stock'] : '') . '">'
                . '<input type="hidden" name="net" value="' . esc_attr($net) . '">'
                . ListPage::iconButton('yes', sprintf(/* translators: %s: merchant */ __('Assign: into the column %s, position stays in the demand', 'taxmod-stock'), $text('merchant')), primary: true) . '</form>'];
        }

        // Stefan 12.12. «die ausgewählten Shops schon als Dummy-Zeile»: a shop of the demand («Angefragt bei») without a hit
        // stands below as an empty row — Art.-Nr. and price by hand, optional, then «Bestellen» as in «Von Hand».
        $names = array_replace([], ...array_values($this->stock->firms() ?: [[]]));
        // e2e 12.12. (0.64.392): the material's own «Bezugsquelle» at that shop stands in the row's Art.-Nr.
        $known = [];

        foreach ($thing > 0 ? $this->stock->sourcesOf($this->stock->things()->lagerOf($thing)) : [] as $source) {
            $known[(int) $source->firm] ??= (string) $source->number;
        }

        $hit   = array_map(static fn (array $offer): string => mb_strtolower(trim((string) ($offer['merchant'] ?? ''))), $ranked);

        foreach ($this->stock->askedFirms($demand) as $firm) {
            $shop = trim((string) ($names[$firm] ?? ''));

            if ($shop === '' || array_filter($hit, static fn (string $m): bool => $m !== '' && \TaxmodStock\Core\ApiOffers::sameShop($shop, $m)) !== []) {
                continue;
            }

            $form   = 'taxmod-shoprow-' . $purchase . '-' . $firm;
            /* translators: %s: shop */
            $title  = sprintf(__('Order at %s: position into this shop\'s shopping list', 'taxmod-stock'), $shop);
            $rows[] = ['', esc_html($shop),
                ListPage::field(InputKind::Line, 'number', $known[$firm] ?? '', ['form' => $form, 'size' => 10, 'placeholder' => __('Item no.', 'taxmod-stock')]),
                '', '<span class="description">' . esc_html__('no hit', 'taxmod-stock') . '</span>', '',
                ListPage::field(InputKind::Decimal, 'price', '', ['form' => $form, 'size' => 6, 'placeholder' => __('€/pc', 'taxmod-stock')]), '',
                ListPage::field(InputKind::Decimal, 'take', (string) $quantity, ['form' => $form, 'size' => 5, 'title' => __('Quantity ordered at this supplier', 'taxmod-stock')]), '',
                '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-control-row">' . $this->hidden('source', 'bedarf')
                . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
                . '<input type="hidden" name="firm" value="' . esc_attr((string) $firm) . '">'
                . ListPage::iconButton('cart', $title, primary: true) . '</form>'];
        }

        // Stefan 30.12. («oder ich kann schon eine Artikelnummer eingeben»): a ticked shop that did not answer to his number gets it
        // all the same — assigned without a price, the background prices it.
        foreach ($typed !== '' && $run ? $ticked : [] as $firm) {
            $shop = trim((string) ($names[$firm] ?? ''));

            if ($shop === '' || array_filter(array_keys($ranked), static fn (int $i): bool => $fav[$i] && \TaxmodStock\Core\ApiOffers::sameShop($shop, (string) ($ranked[$i]['merchant'] ?? ''))) !== []) {
                continue;
            }

            $rows[] = ['', esc_html($shop), esc_html($typed), '', '<strong>★ ' . esc_html__('Your number', 'taxmod-stock') . '</strong><br><span class="description">' . esc_html__('The shop did not answer to this number; assigned without a price.', 'taxmod-stock') . '</span>',
                '—', '—', '', '', '—',
                '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-control-row"' . ListPage::confirm(sprintf(/* translators: 1: number, 2: shop, 3: position */ __('%2$s did not confirm %1$s — assign it to «%3$s» all the same?', 'taxmod-stock'), $typed, $shop, $label)) . '>'
                . $this->hidden('assigndirect', 'bedarf') . '<input type="hidden" name="confirmed" value="1">'
                . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
                . '<input type="hidden" name="firm" value="' . esc_attr((string) $firm) . '"><input type="hidden" name="number" value="' . esc_attr($typed) . '">'
                . ListPage::iconButton('yes', __('Assign without searching: number to the material, price from this shop', 'taxmod-stock'), primary: true) . '</form>'];
        }

        $html .= $this->alternativesNote($thing, $ranked, $quantity);

        return $html . '<p class="description">' . esc_html__('Matching package first, then the cheapest total, converted to euro at today\'s ECB rate. Assign puts item no. and price into the shop\'s column in the demand; ordering happens there with «Create orders».', 'taxmod-stock') . '</p>'
            . ($ranked === [] ? '' : '<form method="post" id="' . esc_attr($picks) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-control-row">' . $this->hidden('assignmany', 'bedarf')
                . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
                . ListPage::button(__('Assign ticked (one per supplier)', 'taxmod-stock'), icon: 'yes') . '</form>')
            // Stefan 28.12. «tabellen kopf ist nicht nach dem standard»: the one list (D-1227/D-1462) — its head sorts, filters and
            // groups the rows on the page; its tick column carries the picks. The order drawn (package, then cheapest) is the start.
            . \Taxmod\WordPress\Admin\Table::list([[__('Supplier', 'taxmod-stock'), ''], [__('Item no.', 'taxmod-stock'), ''], [__('Manufacturer', 'taxmod-stock'), ''], [__('Description', 'taxmod-stock'), ''],
                [__('Warehouse', 'taxmod-stock'), ListPage::FIT], [__('Price/pc', 'taxmod-stock'), ListPage::FIT], [__('Minimum quantity', 'taxmod-stock'), ListPage::FIT],
                [__('Order quantity', 'taxmod-stock'), ListPage::FIT], [__('Total', 'taxmod-stock'), ListPage::FIT]],
                $rows === [] ? '<tr class="no-items"><td class="colspanchange" colspan="11">' . esc_html__('No quote found. Enter supplier and item no. by hand below.', 'taxmod-stock') . '</td></tr>'
                    : implode('', array_map(static fn (array $row): string => '<tr><th scope="row" class="check-column">' . $row[0] . '</th>'
                        . implode('', array_map(static fn (string $cell): string => '<td>' . $cell . '</td>', array_slice($row, 1, 9))) . '<td class="taxmod-right">' . $row[10] . '</td></tr>', $rows)), '', true, '')
            . '<h3>' . esc_html__('By hand', 'taxmod-stock') . '</h3>' . $this->manualSource($demand, $purchase, $thing, $quantity);
    }

    /** Stefan 07.12.: a position sourced by hand — firm or merchant, number, price and quantity — beside the offers. */
    private function manualSource(int $demand, int $purchase, int $thing, int $quantity): string
    {
        $sources = $thing > 0 ? $this->stock->sourcesOf($this->stock->things()->lagerOf($thing)) : [];
        $first   = $sources[0] ?? null;

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-control-row">' . $this->hidden('source', 'bedarf')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
            . FirmChoice::field('firm', $this->stock->firmTree(), $first?->firm)
            . ListPage::field(InputKind::Line, 'merchant', '', ['size' => 10, 'placeholder' => __('or supplier', 'taxmod-stock')])
            . ListPage::field(InputKind::Line, 'number', (string) ($first->number ?? ''), ['size' => 10, 'placeholder' => __('Item no.', 'taxmod-stock')])
            . ListPage::field(InputKind::Decimal, 'price', '', ['size' => 6, 'placeholder' => __('€/pc', 'taxmod-stock')])
            . ListPage::field(InputKind::Decimal, 'take', (string) $quantity, ['size' => 5, 'title' => __('Quantity ordered at this supplier', 'taxmod-stock')])
            . ' ' . ListPage::button(__('Place order', 'taxmod-stock')) . '</form>';
    }

    /** A firm of the register (proposed: the material's first source) or a merchant typed in, its number and a price. */
    private function sourceForm(int $demand, int $purchase, int $thing, string $quantity = ''): string
    {
        $sources = $thing > 0 ? $this->stock->sourcesOf($this->stock->things()->lagerOf($thing)) : [];
        $first   = $sources[0] ?? null;
        // Its act «Bestellen bei …» stands with the row's other acts (D-1668) and sends this form by its id.
        return '<form method="post" id="' . esc_attr(self::sourceFormId($purchase)) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-control-row">' . $this->hidden('source', 'bedarf')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">'
            . FirmChoice::field('firm', $this->stock->firmTree(), $first?->firm)
            . ListPage::field(InputKind::Line, 'merchant', '', ['size' => 10, 'placeholder' => __('or supplier', 'taxmod-stock')])
            . ListPage::field(InputKind::Line, 'number', (string) ($first->number ?? ''), ['size' => 10, 'placeholder' => __('Item no.', 'taxmod-stock')])
            . ListPage::field(InputKind::Decimal, 'price', '', ['size' => 6, 'placeholder' => __('€/pc', 'taxmod-stock')])
            // e2e 07.12.: «Bestellen bei …» orders this quantity; less than the demand splits the position, the rest stays here.
            . ListPage::field(InputKind::Decimal, 'take', $quantity, ['size' => 5, 'title' => __('Quantity ordered at this supplier; less than the demand splits the position', 'taxmod-stock')]) . '</form>';
    }

    /** @return list<int> purchases of this demand that stand in a supplier's order now ({@see Purchasing::sourcedFrom()}) */
    private function sourcedFrom(int $demand, Table $orders, Table $purchases): array
    {
        return $this->stock->purchasing()->sourcedFrom($demand, $orders, $purchases);
    }

    /** A cancelled order counts as made here when one of its purchases has a demand, or it never had a supplier. */
    private function madeHere(int $order, Table $orders, Table $purchases): bool
    {
        $s = $this->stock->structure();

        if ($this->stock->purchasing()->merchantOf($order, $orders) === '' && trim((string) $orders->first($order, $s->field('label'))) !== '') {
            return true;
        }

        // Stefan 08.12.: a supplier's draft emptied by «Zusammenführen» — kept under «Verworfen» for its way back (D-1611).
        if ($orders->all($order, $s->field('order_lines')) === [] && trim((string) $orders->first($order, $s->field('label'))) !== '') {
            return true;
        }

        foreach ($orders->all($order, $s->field('order_lines')) as $line) {
            if ((int) $purchases->first((int) $line, $s->field('purchase_demand')) > 0) {
                return true;
            }
        }

        // Nacht-Review 12.12. (Rückwege, D-1611): a draft from «Warenkorb einlesen» has a supplier and positions without a demand —
        // discarded, it stood in no list and «Wiederherstellen» was out of reach. Never placed (no order number, no «Bestellt
        // am»), it can only be a draft of this page; an imported order that was cancelled carries its number.
        $number = $s->hasField('order_number') ? trim((string) $orders->first($order, $s->field('order_number'))) : '';
        $date   = $s->hasField('order_date') ? trim((string) $orders->first($order, $s->field('order_date'))) : '';

        return $number === '' && $date === '';
    }

    private function orderOf(int $purchase, Table $orders): ?int
    {
        $field = $this->stock->structure()->field('order_lines');

        foreach ($orders->ids() as $order) {
            if (in_array((string) $purchase, $orders->all($order, $field), true)) {
                return $order;
            }
        }

        return null;
    }

    /** @return array<int, string> thing → quantity, from the dialog */
    private function quantities(): array
    {
        $out = [];

        foreach ((array) ($_POST['quantity'] ?? []) as $thing => $quantity) {
            if (absint($thing) > 0) {
                $out[absint($thing)] = sanitize_text_field(wp_unslash((string) $quantity));
            }
        }

        return $out;
    }

    /** e2e 08.12.: an order's name with its supplier part read from its supplier ({@see OrderTitle}). */
    private function titleOf(int $order, Table $orders): string
    {
        static $firms = null;
        $firms ??= array_values(array_replace([], ...array_values($this->stock->firms() ?: [[]])));

        return \TaxmodStock\Core\OrderTitle::of((string) $orders->first($order, $this->stock->structure()->field('label')), $this->stock->purchasing()->merchantOf($order, $orders), $firms);
    }

    /** @return array<int|string, mixed> the head's fields as posted (`kopf[relation]`), slashed as the modeller reads them */
    private function postedHead(): array
    {
        return is_array($_POST['kopf'] ?? null) ? $_POST['kopf'] : [];
    }

    /**
     * Stefan 09.12. «Warenkorbdatei sollte einfach ein Button in der Buttonleiste sein»: the cart file's dialog (and the
     * supplier's upload page) for the bar; what is missing from the cart as a notice above the positions.
     *
     * @return array{bar: string, notice: string}
     */
    private function cartButtons(int $order, string $merchant): array
    {
        if (! method_exists(ListPage::class, 'fileDialog')) {
            return ['bar' => '', 'notice' => $this->cartBlock($order, $merchant, $this->stock->cartRows($order), 'bestellen')];
        }

        $firm   = $this->stock->linkTemplates($merchant);
        $cart   = CartFile::build($firm['cart_head'], $firm['cart_line'], $this->stock->cartRows($order));
        $none   = count($cart->lines) === ($firm['cart_head'] === '' ? 0 : 1) ? __('No position with item no.', 'taxmod-stock') : '';
        $upload = preg_match('#^https?://#i', $firm['cart_link']) === 1 ? $firm['cart_link'] : null;

        return [
            /* translators: %s: supplier */
            // Stefan 09.12. «erst die Datei ansehen, bevor ich sie herunterladen kann … anders besprochen»: download first, looking is extra,
            // the supplier's upload page a button of the same bar.
            'bar'    => ($none === '' ? $this->button('cart', $order, 0, __('Download cart file', 'taxmod-stock'), 'bestellen', false) : '')
                . ListPage::fileDialog('taxmod-cart-' . $order, sprintf(__('View cart file %s', 'taxmod-stock'), $merchant), $cart->text(), CartFile::fileName($merchant, gmdate('Y-m-d')), $firm['cart_head'] !== '', $none)
                . ($upload === null ? '' : ' ' . ListPage::button(sprintf(/* translators: %s: supplier */ __('To the order page of %s', 'taxmod-stock'), $merchant), $upload, icon: 'external'))
                . $this->apiCartButtons($order, $merchant)
                . $this->otherCartForm($order, $merchant),
            /* translators: %s: the positions without article number */
            'notice' => ($cart->missing === [] ? '' : '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(__('Without item no. and manufacturer number, not in the cart: %s', 'taxmod-stock'), implode(' · ', $cart->missing))) . '</p></div>')
                . self::byMakerNotice($cart),
        ];
    }

    /** E46: the positions that went into the cart with the maker's number, because the supplier's own is not known — said, not silent. */
    private static function byMakerNotice(CartFile $cart): string
    {
        return ($cart->byMaker === [] ? '' : '<div class="notice notice-info inline"><p>' . esc_html(sprintf(
            /* translators: %s: the positions */
            __('No item no. of this supplier known, in the cart with the manufacturer number: %s', 'taxmod-stock'),
            implode(' · ', $cart->byMaker)
        )) . '</p></div>')
            // Live 28.12. (TME Quick Buy): a shop that reads only its own numbers gets no other — these still need its number.
            . ($cart->foreign === [] ? '' : '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(
                /* translators: %s: the positions */
                __('Still without this supplier\'s own item no., not in the cart: %s', 'taxmod-stock'),
                implode(' · ', $cart->foreign)
            )) . '</p></div>');
    }

    /** Where the shop's cart made over its API is kept per draft, for the button that opens it (14 days). */
    private const API_CART = 'taxmod_stock_api_cart_';

    /**
     * Stefan 12.12.: «In den Warenkorb bei …» where a shop module offers `taxmod_supplier_cart` (Mouser with its order key),
     * and the cart made last for this draft to open at the shop (new tab, D-1682).
     */
    private function apiCartButtons(int $order, string $merchant): string
    {
        if (! has_filter('taxmod_supplier_cart')) {
            return $this->apiOrderButton($order, $merchant);
        }

        $made = get_transient(self::API_CART . $order);

        return $this->apiOrderButton($order, $merchant) . ' ' . $this->button('apicart', $order, 0, sprintf(/* translators: %s: supplier */ __('Put into the cart at %s', 'taxmod-stock'), $merchant), 'bestellen', false)
            . (is_array($made) && preg_match('#^https://#i', (string) ($made['url'] ?? '')) === 1
                ? ListPage::button(sprintf(/* translators: %s: supplier */ __('Open the cart at %s', 'taxmod-stock'), $merchant), (string) $made['url'], icon: 'external') . ' '
                : '');
    }

    /** Stage 1.3: the draft's rows as the shop modules read them — its number, else the maker's, the quantity, the mark. @return list<array{number: string, quantity: mixed, ref: string}> */
    private function shopRows(int $order): array
    {
        return array_map(static fn (array $row): array => [
            'number'   => trim((string) $row['number']) !== '' ? trim((string) $row['number']) : trim((string) ($row['maker'] ?? '')),
            'quantity' => $row['quantity'],
            'ref'      => (string) ($row['ref'] ?? ''),
        ], $this->stock->cartRows($order));
    }

    /**
     * Stage 1.3 (Stefan 18.12. «automatisch bestellen aus Einkaufsliste», provisional): where a shop module places orders
     * (`taxmod_supplier_order`), «Order via API at …» — its dry run says what would be sent (items, address, paid or not)
     * in the question before the click; nothing is sent before it.
     */
    private function apiOrderButton(int $order, string $merchant): string
    {
        if (! has_filter('taxmod_supplier_order')) {
            return '';
        }

        $preview = apply_filters('taxmod_supplier_order', null, $merchant, $this->shopRows($order), true, '');

        if (! is_array($preview)) {
            return '';
        }

        $errors = array_map('strval', (array) ($preview['errors'] ?? []));

        if ($errors !== []) {
            return ' <span class="description">' . esc_html(sprintf(/* translators: 1: supplier, 2: why not */ __('Order via API at %1$s not possible: %2$s', 'taxmod-stock'), $merchant, implode(' ', $errors))) . '</span>';
        }

        $items    = array_filter((array) ($preview['items'] ?? []), 'is_array');
        $pieces   = array_sum(array_map(static fn (array $i): int => (int) ($i['product_count'] ?? 0), $items));
        $question = sprintf(
            /* translators: 1: supplier, 2: positions, 3: pieces, 4: delivery address, 5: paid or not */
            __('Really order at %1$s now? %2$d positions, %3$d pieces, to: %4$s. %5$s', 'taxmod-stock'),
            $merchant, count($items), $pieces, (string) ($preview['address'] ?? ''),
            ! empty($preview['pay']) ? __('It is paid at once.', 'taxmod-stock') : __('It stays unpaid until you pay it at the shop.', 'taxmod-stock')
        );

        return ' ' . $this->button('apiorder', $order, 0, sprintf(/* translators: %s: supplier */ __('Order via API at %s', 'taxmod-stock'), $merchant), 'bestellen', true, $question);
    }

    /**
     * Stage 1.3: the draft placed over the shop's module; its order numbers make the draft «bestellt» as «Mark as ordered»
     * does. A refusal leaves the draft as it was and says why.
     *
     * @return array<string, mixed>
     */
    private function apiOrder(int $order): array
    {
        $merchant = $this->stock->purchasing()->merchantOf($order, $this->stock->table('order'));
        $answer   = apply_filters('taxmod_supplier_order', null, $merchant, $this->shopRows($order), false, 'Taxmod-' . $order);

        if (! is_array($answer)) {
            /* translators: %s: supplier */
            Notice::remember('error', sprintf(__('%s takes no orders via the API.', 'taxmod-stock'), $merchant));

            return [];
        }

        $numbers = array_values(array_filter(array_map('strval', (array) ($answer['numbers'] ?? []))));

        if ($numbers === []) {
            $errors = array_map('strval', (array) ($answer['errors'] ?? []));
            Notice::remember('error', $merchant . ': ' . ($errors === [] ? __('nothing ordered.', 'taxmod-stock') : implode(' ', $errors)));

            return [];
        }

        $result = $this->stock->markOrdered($order, implode(' ', $numbers));
        /* translators: 1: supplier, 2: order numbers */
        Notice::remember('success', sprintf(__('Ordered at %1$s: %2$s. The draft is now «Ordered».', 'taxmod-stock'), $merchant, implode(', ', $numbers)));

        return $result;
    }

    /**
     * Stefan 12.12.: the draft's rows (the shop's number, else the maker's; the material's mark) into a new cart at the shop
     * over its module (`taxmod_supplier_cart`). Nothing is written to the model, nothing is ordered (D-1314): he orders at
     * the shop and then marks the draft «bestellt» as always.
     *
     * @return array<string, mixed>
     */
    private function apiCart(int $order): array
    {
        $merchant = $this->stock->purchasing()->merchantOf($order, $this->stock->table('order'));
        $rows     = array_map(static fn (array $row): array => [
            'number'   => trim((string) $row['number']) !== '' ? trim((string) $row['number']) : trim((string) ($row['maker'] ?? '')),
            'quantity' => $row['quantity'],
            'ref'      => (string) ($row['ref'] ?? ''),
        ], $this->stock->cartRows($order));
        $answer   = apply_filters('taxmod_supplier_cart', null, $merchant, $rows);

        if (! is_array($answer)) {
            /* translators: %s: supplier */
            Notice::remember('error', sprintf(__('%s has no cart via the API. Please use the cart file.', 'taxmod-stock'), $merchant));

            return [];
        }

        $errors = array_map('strval', (array) ($answer['errors'] ?? []));

        if (trim((string) ($answer['cart_key'] ?? '')) === '') {
            Notice::remember('error', $merchant . ': ' . ($errors === [] ? __('no cart created.', 'taxmod-stock') : implode(' ', $errors)));

            return [];
        }

        set_transient(self::API_CART . $order, ['url' => (string) ($answer['url'] ?? ''), 'key' => (string) $answer['cart_key']], 14 * DAY_IN_SECONDS);
        $items   = array_filter((array) ($answer['items'] ?? []), 'is_array');
        $refused = array_values(array_filter(array_map(static fn (array $i): string => trim((string) ($i['error'] ?? '')) === '' ? '' : $i['number'] . ': ' . $i['error'], $items)));
        $text    = sprintf(
            /* translators: 1: lines, 2: supplier, 3: total, 4: currency */
            __('%1$d positions in the new cart at %2$s, total %3$s %4$s. Nothing ordered: order at %2$s, then «Mark as ordered».', 'taxmod-stock'),
            count($items) - count($refused), $merchant, ListPage::number((float) ($answer['total'] ?? 0), 2), (string) ($answer['currency'] ?? '')
        );

        if ($refused !== [] || $errors !== []) {
            /* translators: %s: refused lines */
            $text .= ' ' . sprintf(__('Refused: %s', 'taxmod-stock'), implode(' · ', [...$refused, ...$errors]));
        }

        Notice::remember($refused === [] && $errors === [] ? 'success' : 'warning', $text);

        return [];
    }

    /**
     * Stefan 10.12. «eine BOM für verschiedene Anbieter … dann lade ich die und entscheide später»: the same draft as the cart
     * file of any other firm that has a «Warenkorb-Zeile» — its own numbers, else the maker's, the material's mark to come back.
     */
    private function otherCartForm(int $order, string $merchant, string $tab = 'bestellen'): string
    {
        return ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">' . $this->hidden('cart', $tab)
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '">'
            // D-1488: the firm with the record chooser; a firm without a cart template gets the plain «Art.-Nr. Menge» file.
            . FirmChoice::field('firm', $this->stock->firmTree(), null) . ' '
            . ListPage::iconButton('download', __('Download the cart file for the chosen supplier (for price comparison)', 'taxmod-stock')) . '</form>';
    }

    /**
     * Review 10.12. (M6): the sums under the shops' columns and «n gewählt» follow the picks and the quantities as they are
     * changed on the page — what «Bestellungen erzeugen» will send.
     */
    private static function pickAssets(): void
    {
        if (wp_script_is('taxmod-stock-pick')) {
            return;
        }

        // Prüftor 11.12. (D-1068): the Lager's page script, as {@see StockPage} hands in its own — no script tag in the markup.
        wp_register_script('taxmod-stock-pick', false, [], (string) TAXMOD_STOCK_VERSION, true);
        wp_enqueue_script('taxmod-stock-pick');
        wp_add_inline_script('taxmod-stock-pick', '(function(){var sum=function(){var by={},n=0;document.querySelectorAll("input[type=radio][name^=\"pick[\"]:checked").forEach(function(r){'
            . 'var v;try{v=JSON.parse(r.value);}catch(e){return;}if(!v||!v.merchant){return;}'
            . 'var id=(/\\[(\\d+)\\]/.exec(r.name)||[])[1],q=document.querySelector("input[name=\"quantity["+id+"]\"]"),m=q?parseFloat(String(q.value).replace(/\\s/g,"").replace(",",".")):1;'
            . 'm=m>1?m:1;m=Math.ceil(Math.max(v.min||1,Math.ceil(m))/(v.mult||1))*(v.mult||1);by[v.merchant]=by[v.merchant]||{t:0,c:0};by[v.merchant].t+=parseFloat(v.price)*m;by[v.merchant].c++;n++;});'
            . 'document.querySelectorAll("td.taxmod-stock-shop-sum").forEach(function(td){var s=by[td.dataset.shop]||{t:0,c:0},b=td.querySelector("strong"),c=td.querySelector("span");'
            . 'if(b){b.textContent=s.t.toLocaleString("de-DE",{style:"currency",currency:"EUR"});}if(c){c.textContent=String(s.c);}});'
            . 'var p=document.querySelector(".taxmod-stock-picked");if(p){p.textContent=String(n);}};'
            . 'document.addEventListener("change",function(e){var t=e.target;if(t&&t.name&&/^(pick|quantity)\\[/.test(t.name)){sum();}});'
            . 'document.addEventListener("input",function(e){var t=e.target;if(t&&t.name&&/^quantity\\[/.test(t.name)){sum();}});})();');
    }

    private static function pickFormId(int $demand): string
    {
        return 'taxmod-stock-pick-' . $demand;
    }

    /** D-1743: «Angefragt: Mouser · LCSC» for a demand's row in the list, «—» without. */
    private function askedText(int $demand): string
    {
        $names = array_replace([], ...array_values($this->stock->firms() ?: [[]]));
        $shops = array_filter(array_map(static fn (int $f): string => (string) ($names[$f] ?? ''), $this->stock->askedFirms($demand)));

        /* translators: %s: shops */
        return $shops === [] ? '—' : esc_html(sprintf(__('Queried: %s', 'taxmod-stock'), implode(' · ', $shops)));
    }

    /**
     * D-1749 (to D-1743/D-1745) «Shop hinzufügen», Stefan 12.12.: the firm into «Angefragt bei»; a shop with an API is asked for every open position
     * right away ({@see StockService::askShopApi()}), a shop without one keeps the way over its cart file.
     *
     * @return array<string, mixed>
     */
    private function askAdd(int $demand, int $firm): array
    {
        $done = $this->stock->setAsked($demand, [$firm]);
        $api  = $this->stock->askShopApi($demand, $firm);

        // One notice per page (Notice keeps the last): what the API brought, what it said, what is left.
        // e2e 12.12. (0.64.382): without a key nothing was asked — said so, not «0 Preise (1 Abfragen)»; counts in singular and plural.
        $text = [match (true) {
            $api['api'] && $api['asked'] === 0 => __('Shop added, nothing queried via the API.', 'taxmod-stock'),
            $api['api']                         => sprintf(
                /* translators: 1: prices taken over («1 Preis», «2 Preise»), 2: searches sent («1 Abfrage», «2 Abfragen») */
                __('Via the API: %1$s taken over (%2$s). Nothing ordered.', 'taxmod-stock'),
                sprintf(_n('%d price', '%d prices', $api['found'], 'taxmod-stock'), $api['found']),
                sprintf(_n('%d query', '%d queries', $api['asked'], 'taxmod-stock'), $api['asked'])
            ),
            default                             => __('Shop added: download the cart file and load it back.', 'taxmod-stock'),
        }];

        foreach ($api['notes'] as $merchant => $note) {
            $text[] = $merchant . ': ' . $note;
        }

        if ($api['left'] > 0) {
            /* translators: %d: positions not asked yet */
            $text[] = sprintf(_n('%d position not queried yet — adding the shop again continues.', '%d positions not queried yet — adding the shop again continues.', $api['left'], 'taxmod-stock'), $api['left']);
        }

        Notice::remember($api['notes'] !== [] || $api['left'] > 0 ? 'warning' : 'success', implode(' ', $text));

        return $done;
    }

    /**
     * Stefan 28.12. (Karte «Alles in einer Stufe»): «Nummern vorschlagen» — the AI proposes numbers for every position whose
     * material has none, within one page's time; nothing is written until «Übernehmen».
     *
     * @return array<string, mixed>
     */
    private function suggestNumbers(int $demand): array
    {
        $got   = $this->stock->numberSuggestions($demand, true);
        $found = count(array_filter($got['numbers']));
        $text  = [$found === 0
            ? __('No number proposed.', 'taxmod-stock')
            /* translators: %d: positions with a proposal */
            : sprintf(_n('%d position has a proposed number: check it and take it over.', '%d positions have a proposed number: check them and take them over.', $found, 'taxmod-stock'), $found)];

        if ($got['note'] !== '') {
            $text[] = $got['note'];
        }

        if ($got['left'] > 0) {
            /* translators: %d: positions not asked yet */
            $text[] = sprintf(_n('%d position not asked yet — «Propose numbers» again continues.', '%d positions not asked yet — «Propose numbers» again continues.', $got['left'], 'taxmod-stock'), $got['left']);
        }

        Notice::remember($found === 0 || $got['note'] !== '' || $got['left'] > 0 ? 'warning' : 'success', implode(' ', $text));

        return [];
    }

    /**
     * @param list<int> $things
     * @return array<string, mixed>
     */
    private function takeNumbers(int $demand, array $things): array
    {
        $done = $this->stock->takeNumbers($demand, array_values(array_filter($things)));
        $none = $done['taken'] - count($done['confirmed']);

        Notice::remember('success', implode(' ', array_filter([
            /* translators: %d: materials */
            sprintf(_n('Numbers taken over for %d material.', 'Numbers taken over for %d materials.', $done['taken'], 'taxmod-stock'), $done['taken']),
            $done['confirmed'] === [] ? '' : sprintf(/* translators: %s: shops */ __('C-number confirmed by %s and kept as a source.', 'taxmod-stock'), implode(', ', array_unique(array_merge([], ...array_values($done['confirmed']))))),
            $none > 0 ? __('A C-number no shop confirmed was not kept.', 'taxmod-stock') : '',
            __('Way back: ↶ at the position.', 'taxmod-stock'),
        ])));

        return $done;
    }

    /**
     * @param list<int> $positions
     * @return list<int> their materials
     */
    private function thingsOfPositions(array $positions): array
    {
        $s         = $this->stock->structure();
        $purchases = $this->stock->table('purchase');

        return array_values(array_unique(array_filter(array_map(static fn (int $line): int => (int) ($purchases->first($line, $s->field('purchase_model')) ?? 0), $positions))));
    }

    /**
     * Stefan 01.01.2027 («Platine bei JLCPCB bestellen», Karte «Gerber + Werte an der Position»): under a bare board's line what
     * the modules give for ordering its revision — the Gerber zip (Fertigung), the values in the fab's words (JLCPCB). Filter
     * `taxmod_board_order_line` (list of escaped HTML pieces, revision, quantity); an element with `data-taxmod-copy` copies its value.
     */
    private function boardLine(int $thing, float $quantity): string
    {
        $revision = $thing > 0 ? $this->stock->boardRevision($thing) : 0;

        if ($revision <= 0) {
            return '';
        }

        // Prüftor CD-5: what another module gives is escaped here — links, copy buttons and their words only, never a script.
        $allowed = [
            'a'      => ['href' => true, 'download' => true, 'target' => true, 'rel' => true, 'title' => true, 'class' => true],
            'button' => ['type' => true, 'class' => true, 'title' => true, 'data-taxmod-copy' => true],
            'span'   => ['class' => true, 'title' => true, 'data-taxmod-copy' => true],
            'code'   => [],
        ];
        $parts   = array_values(array_filter(array_map(static fn (mixed $part): string => wp_kses((string) $part, $allowed), (array) apply_filters('taxmod_board_order_line', [], $revision, $quantity))));

        if ($parts === []) {
            return '';
        }

        wp_enqueue_script('taxmod-stock-copy-value', plugins_url('assets/copy-value.js', dirname(__DIR__, 3) . '/wp_tax_stock.php'), [], (string) TAXMOD_STOCK_VERSION, true);

        return '<br><span class="taxmod-board-line">' . implode(' · ', $parts) . '</span>';
    }

    /**
     * The proposal under a position whose material has no number, or what was taken over with its way back.
     *
     * @param array<string, mixed> $matrix
     */
    private function numberHint(int $demand, int $thing, array $matrix): string
    {
        $taken = $matrix['taken'][$thing] ?? null;

        if ($taken !== null) {
            return '<br><span class="description">' . esc_html(sprintf(/* translators: %s: numbers */ __('Taken over: %s', 'taxmod-stock'), implode(' · ', array_filter([(string) ($taken['mpn'] ?? ''), (string) ($taken['source'][1] ?? '')])))) . '</span> '
                . $this->thingButton('untakenumber', $demand, $thing, __('Take the numbers back', 'taxmod-stock'));
        }

        if (! array_key_exists($thing, $matrix['numbers'] ?? [])) {
            return '';
        }

        $proposal = $matrix['numbers'][$thing];

        if ($proposal === null) {
            return '<br><span class="description">' . esc_html__('No number yet: no shop can be asked. «Propose numbers» asks the AI.', 'taxmod-stock') . '</span>';
        }

        $words = ['high' => __('sure', 'taxmod-stock'), 'medium' => __('fairly sure', 'taxmod-stock'), 'low' => __('unsure', 'taxmod-stock')];

        return '<br><span class="description" title="' . esc_attr($proposal['note']) . '">' . esc_html(sprintf(
            /* translators: 1: numbers, 2: how sure */
            __('Proposed (AI, %2$s): %1$s', 'taxmod-stock'),
            implode(' · ', array_filter([trim($proposal['maker'] . ' ' . $proposal['mpn']), $proposal['lcsc'] === '' ? '' : 'LCSC ' . $proposal['lcsc']])),
            $words[$proposal['confidence']] ?? $words['low']
        )) . '</span> ' . $this->thingButton('takenumber', $demand, $thing, __('Take the proposed numbers over', 'taxmod-stock'));
    }

    private function thingButton(string $op, int $demand, int $thing, string $label): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">' . $this->hidden($op, 'bedarf')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="thing" value="' . esc_attr((string) $thing) . '">'
            . ListPage::iconButton(self::ICONS[$op] ?? 'admin-generic', $label) . '</form>';
    }

    /**
     * Stefan 16.12. (Karte «Jetzt bauen»): «Alle Shops abfragen» — every shop of the demand's «Angefragt bei» asked over its API
     * as «Shop hinzufügen» does, one after the other within one page's time; a shop without an API keeps its cart file.
     *
     * @return array<string, mixed>
     */
    private function askAll(int $demand): array
    {
        $names = array_replace([], ...array_values($this->stock->firms() ?: [[]]));
        $until = microtime(true) + 20.0;
        $sum   = ['found' => 0, 'asked' => 0, 'left' => 0];
        $text  = [];
        $open  = [];

        foreach ($this->stock->askedFirms($demand) as $firm) {
            if (microtime(true) > $until) {
                $open[] = (string) ($names[$firm] ?? '#' . $firm);
                continue;
            }

            $api = $this->stock->askShopApi($demand, $firm, $until);
            $sum = ['found' => $sum['found'] + $api['found'], 'asked' => $sum['asked'] + $api['asked'], 'left' => max($sum['left'], $api['left'])];

            foreach ($api['notes'] as $merchant => $note) {
                $text[] = $merchant . ': ' . $note;
            }
        }

        array_unshift($text, sprintf(
            /* translators: 1: prices taken over («1 Preis», «2 Preise»), 2: searches sent («1 Abfrage», «2 Abfragen») */
            __('All shops: %1$s taken over (%2$s). Nothing ordered.', 'taxmod-stock'),
            sprintf(_n('%d price', '%d prices', $sum['found'], 'taxmod-stock'), $sum['found']),
            sprintf(_n('%d query', '%d queries', $sum['asked'], 'taxmod-stock'), $sum['asked'])
        ));

        if ($open !== [] || $sum['left'] > 0) {
            /* translators: %s: shops not (fully) asked yet */
            $text[] = sprintf(__('Not finished yet%s — «Query all shops» again continues.', 'taxmod-stock'), $open === [] ? '' : ' (' . implode(', ', $open) . ')');
        }

        Notice::remember($open !== [] || $sum['left'] > 0 || count($text) > 1 ? 'warning' : 'success', implode(' ', $text));

        return [];
    }

    /**
     * D-1743: «Shop hinzufügen» — a firm into the demand's «Angefragt bei»; its column then offers the cart file and the way back.
     * Stefan 12.12.: the same text button as «Position hinzufügen» beside it, not a bare «+».
     */
    private function addShop(int $demand): string
    {
        if (! $this->stock->structure()->hasField('order_asked')) {
            return '';
        }

        // Live 0.64.356: a <p> around the chooser was closed by its <div>, and the dialog's buttons stood open in the bar.
        $body = '<span class="taxmod-block">' . esc_html__('Shop', 'taxmod-stock') . '</span>' . FirmChoice::field('firm', $this->stock->firmTree(), null);

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">' . $this->hidden('askadd', 'bedarf')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '">'
            . ListPage::dialogAction('taxmod-askadd-' . $demand, __('Add shop', 'taxmod-stock'), __('Add shop', 'taxmod-stock'), $body, 'go', '1', __('Add', 'taxmod-stock'),
                tooltip: __('A column for this shop: with API prices at once, otherwise download the cart file and load it back', 'taxmod-stock')) . '</form>';
    }

    /**
     * Stefan 30.12. (Bild «Vorschlag A», replaces D-1743's mix of positions and shops): the stages of a demand's positions, counted,
     * never stored — Offen (no offer of an asked shop) → Angebot da (a shop is preselected) | Nicht jetzt (offers, none preselected) →
     * In Bestellung (in a supplier's draft) → Bestellt. Each position stands in exactly one; the demand stands in the earliest that
     * still holds positions.
     *
     * @param list<int> $lines   the open positions
     * @param list<int> $sourced the positions that went from the demand into a supplier's order
     * @param array<string, mixed>|null $matrix the offer comparison ({@see self::offerMatrix()})
     * @return array{of: array<int, string>, counts: array<string, int>, overall: string}
     */
    private function demandStages(array $lines, array $sourced, ?array $matrix, Table $orders): array
    {
        $of = [];

        foreach ($lines as $line) {
            $of[$line] = match (true) {
                ($matrix['rows'][$line] ?? []) === [] => 'offen',
                isset($matrix['pick'][$line])         => 'angebot',
                default                               => 'nichtjetzt',
            };
        }

        $in     = [];
        $lineOf = $this->stock->structure()->field('order_lines');

        foreach ($sourced === [] ? [] : $orders->ids() as $order) {
            foreach ($orders->all($order, $lineOf) as $line) {
                $in[(int) $line] = (int) $order;
            }
        }

        foreach ($sourced as $line) {
            // Review 10.12. (M7): what came in was ordered — only a position still in a supplier's draft is «In Bestellung».
            $of[$line] = isset($in[$line]) && $this->stock->purchasing()->isSupplierDraft($in[$line], $orders) ? 'bestellung' : 'bestellt';
        }

        $counts = array_map(static fn (string $stage): int => count(array_keys($of, $stage, true)), array_combine(array_keys(self::stageLabels()), array_keys(self::stageLabels())));
        $held   = array_keys(array_filter($counts));

        return ['of' => $of, 'counts' => $counts, 'overall' => $held[0] ?? 'offen'];
    }

    /** @return array<string, string> the stages of a demand's positions, in their order */
    private static function stageLabels(): array
    {
        return [
            'offen'      => __('Pending', 'taxmod-stock'),
            'angebot'    => __('Quote there', 'taxmod-stock'),
            'nichtjetzt' => __('Not now', 'taxmod-stock'),
            'bestellung' => __('In an order', 'taxmod-stock'),
            'bestellt'   => __('Ordered', 'taxmod-stock'),
        ];
    }

    /**
     * The stage bar of a demand: every stage a link that shows only its positions, «Alle» at the end shows all again. Marked is the
     * chosen stage, else the stage the demand stands in.
     *
     * @param array{of: array<int, string>, counts: array<string, int>, overall: string} $stages
     */
    private function demandSteps(int $demand, string $from, array $stages, string $filter): string
    {
        $steps = [];

        foreach (self::stageLabels() as $key => $label) {
            $steps[] = [$key, $label, $stages['counts'][$key]];
        }

        return \Taxmod\WordPress\Admin\StatusBar::process($steps, $filter === '' ? $stages['overall'] : $filter,
            static fn (string $stage): string => self::url(['tab' => $from, 'bedarf' => $demand, 'stufe' => $stage === 'alle' ? '' : $stage]),
            all: ['alle', __('All', 'taxmod-stock'), array_sum($stages['counts'])]);
    }

    /**
     * Stefan 30.12. (Bild «Vorschlag B»): the changes of a demand and its positions, newest first, in words — what was added, removed,
     * assigned, which quantity changed —, each with the modeller's «Undo» (the same way as Modeller › Änderungen; a change written over
     * since is refused with the later one named) at the row and for the ticked ones together.
     *
     * @param list<int> $lines the positions it holds now and the ones that went into orders
     */
    private function demandChanges(int $demand, array $lines, Table $purchases): string
    {
        if (! \TaxmodStock\WordPress\Plugin::changesOfRecords()) {
            return '<p>' . esc_html__('The list of changes needs a newer Taxonomy Modeller.', 'taxmod-stock') . '</p>';
        }

        $s      = $this->stock->structure();
        $acts   = ModelDoor::actsOf([$demand, ...$lines], self::CHANGES);
        $door   = ModelDoor::shared();
        $fields = [];

        foreach (['order', 'purchase'] as $node) {
            foreach ($s->hasNode($node) ? $door->fields($s->node($node)) : [] as $id => $field) {
                $fields[(int) $id] = (string) $field['name'];
            }
        }

        $firms = array_replace([], ...array_values($this->stock->firms() ?: [[]]));
        $named = [];

        // A removed position is no longer in the table: its name and material are read from the rows of the act that wrote them.
        foreach (array_reverse($acts) as $act) {
            foreach ($act['entries'] as $entry) {
                if ($entry['kind'] === 'record_value' && $entry['after'] !== null && $s->hasField('label') && $entry['relation'] === $s->field('label')) {
                    $named[$entry['record']] = (string) $entry['after'];
                }
            }
        }

        $rows  = '';
        $form  = 'taxmod-stock-demand-changes';
        $moved = $this->listMoves($acts, $demand);

        foreach ($acts as $act) {
            $what = $this->actWords($act['entries'], $demand, $moved[$act['act']] ?? [], $fields, $firms, $named, $purchases);
            $user = $act['by_user'] === null ? false : get_userdata($act['by_user']);
            $who  = $user !== false ? $user->display_name : match ($act['actor_kind']) {
                'ai'      => __('AI', 'taxmod-stock'),
                'process' => __('Process', 'taxmod-stock'),
                default   => __('the machine', 'taxmod-stock'),
            };

            $rows .= ListPage::row($form, (string) $act['act'], [
                esc_html('#' . $act['act']),
                esc_html(mysql2date('d.m.Y H:i', $act['at'])),
                esc_html($who),
                $what === [] ? '<span class="description">' . esc_html__('Other fields', 'taxmod-stock') . '</span>' : implode('<br>', array_map('esc_html', $what)),
                $act['undone_by'] === null ? '' : esc_html(sprintf(/* translators: %d: change number */ __('taken back by #%d', 'taxmod-stock'), $act['undone_by'])),
            ], $act['undone_by'] === null ? \Taxmod\WordPress\Admin\ChangesScreen::undoButton($act['act']) : '', '');
        }

        if ($rows === '') {
            $rows = '<tr><td colspan="7">' . esc_html__('No changes yet.', 'taxmod-stock') . '</td></tr>';
        }

        return \Taxmod\WordPress\Admin\ChangesScreen::notice()
            . \Taxmod\WordPress\Admin\Bar::bulk($form, \Taxmod\WordPress\Admin\ChangesScreen::ACTION, [\Taxmod\WordPress\Admin\ChangesScreen::ACTION => __('Undo', 'taxmod')],
                sprintf(/* translators: %d: number of changes */ _n('the latest %d change', 'the latest %d changes', count($acts), 'taxmod-stock'), count($acts)), '', false)
            . \Taxmod\WordPress\Admin\Table::list([
                [__('No.', 'taxmod-stock'), '6em'],
                [__('When', 'taxmod-stock'), '9em'],
                [__('Who', 'taxmod-stock'), '9em'],
                [__('What', 'taxmod-stock')],
                [__('Status', 'taxmod-stock'), '10em'],
            ], $rows);
    }

    /**
     * What left the demand's list of positions and what joined it, per act. The modeller writes a list anew as «value cleared» (naming
     * only the first value it had) and one «value appended» per value — so the list before an act is the one the act before it left,
     * read from the oldest act on; before the first act shown it is unknown, and only what is named for sure is said.
     *
     * @param list<array{act: int, entries: list<array{record: int, kind: string, what: string, relation: int, before: ?string, after: ?string}>}> $acts newest first
     * @return array<int, array<int, int>> act → position → 1 removed, -1 added
     */
    private function listMoves(array $acts, int $demand): array
    {
        $s     = $this->stock->structure();
        $field = (int) $s->field('order_lines');
        $list  = null;
        $moves = [];

        foreach (array_reverse($acts) as $act) {
            $rows = array_values(array_filter($act['entries'], static fn (array $e): bool => $e['record'] === $demand && $e['relation'] === $field && $e['kind'] === 'record_value'));

            if ($rows === []) {
                continue;
            }

            $cleared = null;
            $added   = [];

            foreach ($rows as $row) {
                if ($row['what'] === 'value cleared') {
                    $cleared = $row['before'] === null ? [] : [(int) $row['before']];
                    $added   = [];
                } elseif ($row['after'] !== null) {
                    $added[] = (int) $row['after'];
                }
            }

            $born = in_array(['record' => $demand, 'what' => 'record created'], array_map(static fn (array $e): array => ['record' => $e['record'], 'what' => $e['what']], $act['entries']), true);
            $list = $list ?? ($born ? [] : null);
            $new  = $cleared !== null ? $added : [...($list ?? []), ...$added];
            $old  = $list ?? ($cleared ?? []);

            $moves[$act['act']] = array_replace(
                array_fill_keys(array_values(array_diff($old, $new)), 1),
                array_fill_keys($list === null && $cleared !== null ? [] : array_values(array_diff($new, $old)), -1)
            );
            // Unknown before, the list is known once an act wrote it whole.
            $list = $list !== null || $cleared !== null ? $new : null;
        }

        return $moves;
    }

    /** How many changes the tab «Änderungen» of a demand lists. */
    private const CHANGES = 50;

    /**
     * One act of a demand in words, each line once.
     *
     * @param list<array{record: int, kind: string, what: string, relation: int, before: ?string, after: ?string}> $entries
     * @param array<int, int>    $out    position → 1 left the demand's list, -1 joined it ({@see self::listMoves()})
     * @param array<int, string> $fields relation → field name
     * @param array<int, string> $firms  firm → name
     * @param array<int, string> $named  position → its name, also for one removed since
     * @return list<string>
     */
    private function actWords(array $entries, int $demand, array $out, array $fields, array $firms, array $named, Table $purchases): array
    {
        $s     = $this->stock->structure();
        $key   = static fn (string $role): int => $s->hasField($role) ? (int) $s->field($role) : -1;
        $name  = function (int $line) use ($purchases, $s, $named): string {
            $label = trim((string) ($purchases->first($line, $s->field('label')) ?? '')) ?: ($named[$line] ?? '');

            return $label === '' ? '#' . $line : $label;
        };
        $short = static fn (?string $value): string => $value === null || $value === '' ? '—' : (mb_strlen($value) > 40 ? mb_substr($value, 0, 39) . '…' : $value);
        $words = [];
        $made  = [];
        $into  = [];
        $lines = $key('order_lines');

        foreach ($entries as $entry) {
            if ($entry['kind'] === 'record' && $entry['what'] === 'record created') {
                $made[$entry['record']] = true;
            }

            // Sourced: the position now points back at its demand from a supplier's order (D-1098).
            if ($entry['kind'] === 'record_value' && $entry['relation'] === $key('purchase_demand') && $entry['after'] === (string) $demand) {
                $into[$entry['record']] = true;
            }
        }

        foreach ($out as $line => $balance) {
            $words[] = match (true) {
                $balance > 0 && isset($into[$line]) => sprintf(/* translators: %s: position */ __('Position into an order: %s', 'taxmod-stock'), $name($line)),
                $balance > 0                        => sprintf(/* translators: %s: position */ __('Position removed: %s', 'taxmod-stock'), $name($line)),
                $balance < 0                        => sprintf(/* translators: %s: position */ __('Position added: %s', 'taxmod-stock'), $name($line)),
                default                             => '',
            };
        }

        foreach ($entries as $entry) {
            $record = $entry['record'];

            if ($entry['kind'] === 'record') {
                $words[] = $record === $demand && $entry['what'] === 'record created' ? __('Demand created', 'taxmod-stock')
                    // A position removed with its record; one only made in this act was named above, an order made beside it is not the demand's.
                    : ($entry['what'] === 'record removed' && ! isset($out[$record]) ? sprintf(/* translators: %s: position */ __('Position removed: %s', 'taxmod-stock'), $name($record)) : '');
                continue;
            }

            if ($entry['relation'] <= 0 || $entry['relation'] === $lines || isset($made[$record]) || isset($into[$record])) {
                continue;
            }

            $words[] = match ($entry['relation']) {
                $key('order_asked') => $entry['after'] !== null
                    ? sprintf(/* translators: %s: shop */ __('Shop added: %s', 'taxmod-stock'), $firms[(int) $entry['after']] ?? '#' . $entry['after'])
                    : sprintf(/* translators: %s: shop */ __('Shop removed: %s', 'taxmod-stock'), $firms[(int) $entry['before']] ?? '#' . $entry['before']),
                $key('label')       => '',
                $key('order_status') => sprintf(/* translators: 1: before, 2: after */ __('Status: %1$s → %2$s', 'taxmod-stock'), $short($this->valueName($entry['before'])), $short($this->valueName($entry['after']))),
                default             => sprintf(/* translators: 1: field, 2: position or demand, 3: before, 4: after */ __('%1$s (%2$s): %3$s → %4$s', 'taxmod-stock'),
                    $fields[$entry['relation']] ?? '#' . $entry['relation'], $record === $demand ? __('Demand', 'taxmod-stock') : $name($record), $short($entry['before']), $short($entry['after'])),
            };
        }

        return array_values(array_unique(array_filter($words)));
    }

    /** A stored status (a value record's id) by its word, else the raw value. */
    private function valueName(?string $value): ?string
    {
        $s     = $this->stock->structure();
        $words = ['status_draft' => __('Draft', 'taxmod-stock'), 'status_ordered' => __('Ordered', 'taxmod-stock'), 'status_cancelled' => __('Discarded', 'taxmod-stock'),
            'status_shipped' => __('Shipped', 'taxmod-stock'), 'status_received' => __('Received', 'taxmod-stock')];

        foreach ($value === null ? [] : $words as $role => $word) {
            if ($s->hasValue($role) && (string) $s->value($role) === $value) {
                return $word;
            }
        }

        return $value;
    }

    /**
     * The asked shops whose cart came back (offers in the cache for a position of the demand).
     *
     * @param list<int> $asked
     * @return list<string> shop names
     */
    private function loadedShops(int $demand, array $asked): array
    {
        $names = array_replace([], ...array_values($this->stock->firms() ?: [[]]));
        $want  = array_map(static fn (int $f): string => mb_strtolower((string) ($names[$f] ?? '')), $asked);
        // Stefan 16.12.: a stored price is no loaded offer — the stage stays «angefragt» until the shop answers.
        $lines = array_map(static fn (array $line): array => ['offers' => array_values(array_filter($line['offers'], static fn (array $o): bool => ! \TaxmodStock\Core\StoredSourcePrice::isStored($o)))] + $line, $this->stock->demandCartOffers($demand));
        $shops = \TaxmodStock\Core\OfferMatrix::build($lines)['shops'];

        return array_values(array_filter($shops, static fn (string $shop): bool => in_array(mb_strtolower($shop), $want, true)));
    }

    /**
     * Stefan 10.12. «am Schluss gehe ich durch die Liste und wähle aus, was wo gekauft wird»: the open positions against the
     * shops whose carts came back, a pick per row (cheapest in stock first), the sum per shop below; nothing stored.
     */
    /**
     * D-1743: the comparison of a demand — its positions with the offers of the shops in «Angefragt bei»; removing a shop there
     * removes its column with its prices.
     *
     * @return array{shops: list<string>, firm: array<string, int>, rows: array<int, array<string, array<string, mixed>>>, pick: array<int, string>, sums: array<string, array{total: float, count: int}>, asked: list<string>}
     */
    private function offerMatrix(int $demand): array
    {
        $names  = array_replace([], ...array_values($this->stock->firms() ?: [[]]));
        $ids    = $this->stock->structure()->hasField('order_asked') ? $this->stock->askedFirms($demand) : [];
        $byName = [];

        foreach ($ids as $id) {
            if (isset($names[$id])) {
                $byName[mb_strtolower($names[$id])] = [$id, $names[$id]];
            }
        }

        $keep   = static fn (string $shop): bool => isset($byName[mb_strtolower(trim($shop))]);
        // Review 10.12. (M1): the pick and the sums weigh the asked shops only — a cheaper offer of a shop without a column
        // must not leave the row at «nicht jetzt».
        $lines  = array_map(static fn (array $line): array => ['offers' => array_values(array_filter($line['offers'], static fn (array $offer): bool => $keep((string) ($offer['merchant'] ?? ''))))] + $line, $this->stock->demandCartOffers($demand));
        // Stefan 28.12.: the material's group is one kind of goods for the EU duty (an estimate of the tariff heading); one read.
        $groups = $this->stock->nodesOf(array_values(array_unique(array_filter(array_map(static fn (array $line): int => (int) ($line['thing'] ?? 0), $lines)))));
        $lines  = array_map(static fn (array $line): array => ['kind' => (string) ($groups[(int) ($line['thing'] ?? 0)] ?? '')] + $line, $lines);
        // Stage 1.3, Frage 3 (provisional «Gesamtkosten je Shop»): a shop module may tell its shipping — name → cost, free from.
        $shipping = array_filter((array) apply_filters(\TaxmodStock\WordPress\StockService::SHOP_SHIPPING_FILTER, []), static fn (mixed $rule): bool => is_array($rule) && (is_numeric($rule['cost'] ?? null) || is_numeric($rule['customs'] ?? null) || is_bool($rule['net'] ?? null)));
        $matrix   = \TaxmodStock\Core\OfferMatrix::build($lines, $shipping, $this->stock->vatRate() / 100);
        $matrix['shops'] = array_values(array_map(static fn (array $f): string => $f[1], $byName));
        $matrix['pick']  = array_filter($matrix['pick'], $keep);
        $matrix['sums']  = array_filter($matrix['sums'], $keep, ARRAY_FILTER_USE_KEY);
        $matrix['whole'] = array_filter($matrix['whole'], $keep, ARRAY_FILTER_USE_KEY);
        // Stefan 28.12.: positions without any number, with the AI's proposal where one is answered; no question asked here.
        $matrix['numbers'] = $this->stock->numberSuggestions($demand, false)['numbers'];
        $matrix['taken']   = $this->stock->takenNumbers($demand);
        $matrix['rows']  = array_map(static fn (array $cells): array => array_filter($cells, $keep, ARRAY_FILTER_USE_KEY), $matrix['rows']);
        $matrix['firm']  = array_combine(array_map(static fn (array $f): string => $f[1], $byName), array_map(static fn (array $f): int => (int) $f[0], $byName)) ?: [];
        $loaded          = [];

        foreach ($matrix['rows'] as $cells) {
            $loaded += array_fill_keys(array_keys(array_filter($cells, static fn (mixed $cell): bool => ! is_array($cell) || ! \TaxmodStock\Core\StoredSourcePrice::isStored($cell))), true);
        }

        $matrix['asked'] = array_values(array_filter($matrix['shops'], static fn (string $shop): bool => ! isset($loaded[$shop])));

        return $matrix;
    }

    /**
     * A position's cells in the shops' columns: the offer as a choice (preselected: the cheapest in stock), «angefragt» while
     * its cart is not back, then «nicht jetzt».
     *
     * @param array<string, mixed> $matrix
     * @return list<string>
     */
    private function shopCells(int $demand, int $line, array $matrix): array
    {
        $form  = self::pickFormId($demand);
        $cells = [];

        foreach ($matrix['shops'] as $shop) {
            $cell = $matrix['rows'][$line][$shop] ?? null;

            if ($cell === null) {
                $cells[] = in_array($shop, $matrix['asked'], true) ? '<span class="description">' . esc_html__('queried', 'taxmod-stock') . '</span>' : '—';
                continue;
            }

            // Stefan 28.12.: minimum and steps go along — the sum and «Bestellungen erzeugen» take what the shop really sells.
            $value   = wp_json_encode(['merchant' => $shop, 'number' => $cell['number'], 'price' => (string) $cell['price']] + array_filter(['min' => (int) ($cell['min'] ?? 1), 'mult' => (int) ($cell['mult'] ?? 1)], static fn (int $v): bool => $v > 1)) ?: '';
            // Stefan 18.12. «kein Link zu AliExpress»: the number opens the shop's product page — the offer's own, else the
            // firm's «Produkt-Link» (D-1249).
            $link    = (string) ($cell['url'] ?? '') !== '' ? (string) $cell['url']
                : (string) \TaxmodStock\Core\PlatformLink::filled($this->stock->linkTemplates($shop)['product'], $cell['number']);
            $number  = $link === '' ? esc_html($cell['number']) : \Taxmod\WordPress\Admin\Link::to($link, $cell['number']);
            $cells[] = ListPage::field(InputKind::Choice, 'pick[' . $line . ']', ($matrix['pick'][$line] ?? '') === $shop ? $value : '',
                ['form' => $form, 'choices' => [$value => ListPage::money($cell['total'])]])
                . '<br><span class="description">' . ($cell['stock'] === null ? $number : esc_html(sprintf(/* translators: %d: stock */ __('Stock %d', 'taxmod-stock'), $cell['stock'])) . ($cell['number'] === '' ? '' : ' · ' . $number)) . '</span>'
                . ($cell['short'] ? ' <strong>' . esc_html__('too little', 'taxmod-stock') . '</strong>' : '')
                // Stefan 28.12. «100 Stück · 0,79 €» for 50 wanted: what is bought when the shop sells more than wanted.
                . (! empty($cell['more']) ? '<br><span class="description">' . esc_html(sprintf(/* translators: %s: pieces bought */ __('buys %s pcs', 'taxmod-stock'), ListPage::number((float) $cell['buy']))) . '</span>' : '')
                . (isset($cell['better']) ? '<br><span class="description">' . esc_html(sprintf(/* translators: 1: pieces, 2: total */ __('from %1$s pcs: %2$s in all', 'taxmod-stock'), ListPage::number((float) $cell['better']['amount']), wp_strip_all_tags(ListPage::money($cell['better']['total'])))) . '</span>' : '')
                // Stefan 30.12.: the choice taken back here, the position stays (no more deleting it to choose again).
                . ($cell['number'] === '' || ! empty($cell['stored']) || ! isset($matrix['firm'][$shop]) ? '' : ' ' . $this->unassignButton($demand, $line, (int) $matrix['firm'][$shop], $shop, (string) $cell['number']))
                // Stefan 30.12.: a resistor of the same value from another maker — a proposal; what could not be compared is named.
                . (! empty($cell['value']) ? '<br><span class="description" title="' . esc_attr__('Not the material\'s own number: the shop\'s cheapest resistor of the same value, the same or a higher power and the same Bauform. Assign it in 🔍 to keep it.', 'taxmod-stock') . '">≈ '
                    . esc_html(implode(' · ', [__('same value', 'taxmod-stock'), ...self::openWords((array) ($cell['open'] ?? []))])) . '</span>' : '')
                // Stefan 16.12.: a stored price only estimates — named with its day, a new question to the shop renews it.
                . (! empty($cell['stored']) ? '<br><span class="description" title="' . esc_attr__('Price stored at the source, not queried again. «Query all shops» fetches the current one.', 'taxmod-stock') . '">'
                    . esc_html((string) ($cell['note'] ?? '')) . '</span>' : '');
        }

        if ($matrix['shops'] !== []) {
            // «Nicht jetzt» keeps the position in the demand.
            $cells[] = ListPage::field(InputKind::Choice, 'pick[' . $line . ']', isset($matrix['pick'][$line]) ? 'x' : '-',
                ['form' => $form, 'choices' => ['-' => __('not now', 'taxmod-stock')]]);
        }

        return $cells;
    }

    private function unassignButton(int $demand, int $line, int $firm, string $shop, string $number): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline">' . $this->hidden('unassign', 'bedarf')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="purchase" value="' . esc_attr((string) $line) . '">'
            . '<input type="hidden" name="firm" value="' . esc_attr((string) $firm) . '"><input type="hidden" name="number" value="' . esc_attr($number) . '">'
            /* translators: 1: number, 2: shop */
            . ListPage::iconButton('no-alt', sprintf(__('Take back %1$s at %2$s: number off the material, price out of the column; the position stays', 'taxmod-stock'), $number, $shop)) . '</form>';
    }

    /**
     * Koordinator 30.12.: what a hit is worse in than the material — a looser tolerance, a lower power — as a warning (`text`, ''
     * when neither or the material or the shop does not say); `weak`: the power is lower.
     *
     * @return array{text: string, weak: bool}
     */
    private function worseThan(string $label, string $text): array
    {
        $out  = [];
        $want = \TaxmodStock\Core\ValueOffers::tolerance($label);
        $have = \TaxmodStock\Core\ValueOffers::tolerance($text);

        if ($want !== null && $have !== null && $have > $want + 1e-9) {
            /* translators: 1: the shop's tolerance, 2: the material's */
            $out[] = sprintf(__('Tolerance ±%1$s %% instead of ±%2$s %%', 'taxmod-stock'), ListPage::number($have), ListPage::number($want));
        }

        $want = \TaxmodStock\Core\ValueOffers::power($label);
        $have = \TaxmodStock\Core\ValueOffers::power($text);

        if ($want !== null && $have !== null && $have < $want - 1e-9) {
            /* translators: 1: the shop's power, 2: the material's */
            $out[] = sprintf(__('Power %1$s W instead of %2$s W', 'taxmod-stock'), ListPage::number($have), ListPage::number($want));
        }

        return ['text' => implode(' · ', $out), 'weak' => $want !== null && $have !== null && $have < $want - 1e-9];
    }

    /**
     * Koordinator 30.12.: what a proposal of the same value could not be compared in, as words.
     *
     * @param list<mixed> $open
     * @return list<string>
     */
    private static function openWords(array $open): array
    {
        $words = [
            \TaxmodStock\Core\ValueOffers::OPEN_TOLERANCE => __('tolerance open', 'taxmod-stock'),
            \TaxmodStock\Core\ValueOffers::OPEN_POWER     => __('power open', 'taxmod-stock'),
            \TaxmodStock\Core\ValueOffers::OPEN_FORM      => __('Bauform open', 'taxmod-stock'),
            \TaxmodStock\Core\ValueOffers::LOOSER         => __('looser tolerance', 'taxmod-stock'),
        ];

        return array_values(array_filter(array_map(static fn (mixed $key): string => $words[(string) $key] ?? '', $open)));
    }

    private function columnActions(int $demand, int $firm, string $shop): string
    {
        $post = fn (string $op, string $icon, string $label, string $confirm = ''): string => '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"'
            . ($confirm === '' ? '' : ListPage::confirm($confirm)) . '>' . $this->hidden($op, 'bedarf')
            . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="firm" value="' . esc_attr((string) $firm) . '">'
            . ListPage::iconButton($icon, $label) . '</form>';

        /* translators: %s: shop */
        return $post('cart', 'download', sprintf(__('Download cart file for %s', 'taxmod-stock'), $shop))
            /* translators: %s: shop */
            . ListPage::iconLink('upload', sprintf(__('Load back the cart of %s', 'taxmod-stock'), $shop), self::url(['tab' => 'einlesen', 'bedarf' => $demand, 'firm' => $firm]), ['target' => '_self'])
            /* translators: %s: shop */
            . $this->columnUndo($demand, $firm, $shop)
            . $post('unask', 'no-alt', sprintf(__('Remove %s from the comparison', 'taxmod-stock'), $shop), sprintf(__('Remove %s? The column with its prices disappears; orders stay.', 'taxmod-stock'), $shop));
    }

    private static function takeConfirm(): string
    {
        return __('Undo sources? The numbers entered in this step disappear from the materials, their prices from the comparison.', 'taxmod-stock');
    }

    /** @var array<int, array<string, array<string, mixed>>> demand → the takes among its positions' materials */
    private array $demandTakes = [];

    /**
     * D-1611 (review 10.12.; Prüftor 11.12.: read from the changelog): the way back of «Als Angebote übernehmen» in the shop's
     * column — the newest step that gave this shop's numbers to materials of this demand.
     */
    private function columnUndo(int $demand, int $firm, string $shop): string
    {
        $this->demandTakes[$demand] ??= $this->stock->sourceTakes(array_values(array_unique(array_map(static fn (array $row): int => (int) $row['thing'], $this->stock->demandCartOffers($demand)))));

        foreach ($this->demandTakes[$demand] as $id => $take) {
            if ((int) $take['firm'] === $firm) {
                return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"' . ListPage::confirm(self::takeConfirm()) . '>'
                    . $this->hidden('cartundo', 'bedarf') . '<input type="hidden" name="order" value="' . esc_attr((string) $demand) . '"><input type="hidden" name="take" value="' . esc_attr((string) $id) . '">'
                    /* translators: %s: shop */
                    . ListPage::iconButton('undo', sprintf(__('Undo sources taken over from %s', 'taxmod-stock'), $shop)) . '</form>';
            }
        }

        return '';
    }

    /**
     * D-1611 (review 10.12., M5; Prüftor 11.12.): the steps that gave materials new «Bezugsquellen», newest first, each with its
     * way back — per row and for the ticked ones; the same step stands in the shop's column of its demand. Read from the
     * changelog ({@see \TaxmodStock\WordPress\StockService::sourceTakes()}), so the way back stands as long as the numbers do.
     */
    private function cartTakeList(): string
    {
        $takes = $this->stock->sourceTakes(null, 20);

        if ($takes === []) {
            return '';
        }

        $labels = $this->stock->recordLabels(array_values(array_unique(array_merge([], ...array_map(static fn (array $take): array => $take['things'], array_values($takes))))));
        $rows   = '';

        foreach ($takes as $id => $take) {
            $things = array_map(static fn (int $thing): string => \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, 'bestand'), trim((string) ($labels[$thing] ?? '')) ?: '#' . $thing), array_slice($take['things'], 0, 5));
            $more   = count($take['things']) - count($things);
            $rows  .= ListPage::row(self::BULK_FORM, (string) $id, [
                esc_html((string) $take['act']),
                esc_html((string) $take['name']),
                /* translators: %d: further materials */
                implode(', ', $things) . ($more > 0 ? ' ' . esc_html(sprintf(__('+ %d more', 'taxmod-stock'), $more)) : ''),
                esc_html((string) count($take['parts'])),
            ], '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"' . ListPage::confirm(self::takeConfirm()) . '>'
                . $this->hidden('cartundo', 'einlesen') . '<input type="hidden" name="take" value="' . esc_attr((string) $id) . '">'
                . ListPage::iconButton('undo', __('Undo sources', 'taxmod-stock')) . '</form>', '', false);
        }

        return '<h3>' . esc_html__('Newly entered sources', 'taxmod-stock') . '</h3>'
            . $this->routed('einlesen', \Taxmod\WordPress\Admin\Bar::bulk(self::BULK_FORM, self::ACTION, ['cartundomany' => __('Undo sources', 'taxmod-stock')],
                sprintf(/* translators: %d: entries */ _n('%d entry', '%d entries', count($takes), 'taxmod-stock'), count($takes))))
            . \Taxmod\WordPress\Admin\Table::list([[__('Change no.', 'taxmod-stock'), '9em'], [__('Shop', 'taxmod-stock'), ''], [__('Material', 'taxmod-stock'), ''], [__('Sources', 'taxmod-stock'), '9em']], $rows, '', true);
    }

    /** @return list<int> the orders ticked in a list */
    private function selectedOrders(): array
    {
        return array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
    }

    /**
     * C5 (D-1320) «Verschieben nach …»: a demand's positions into another demand, a supplier's draft's (Stefan 08.12.) into
     * another draft of the same supplier — or into a new one of the name given.
     */
    private function moveDialog(int $order, string $tab, string $form, Table $orders): string
    {
        $s        = $this->stock->structure();
        $p        = $this->stock->purchasing();
        $draft    = $tab === 'bestellen';
        $merchant = mb_strtolower($p->merchantOf($order, $orders));
        $targets  = [];

        foreach ($orders->ids() as $id) {
            $fits = $draft ? $p->isSupplierDraft($id, $orders) && mb_strtolower($p->merchantOf($id, $orders)) === $merchant : $p->isDemand($id, $orders);

            if ($id !== $order && $fits) {
                $targets[(string) $id] = ($this->titleOf($id, $orders) ?: '#' . $id) . ($draft ? ' (#' . $id . ')' : '');
            }
        }

        $body = '<label class="taxmod-block">' . esc_html($draft ? __('Into the draft', 'taxmod-stock') : __('Into the demand', 'taxmod-stock')) . '<br>'
            . SelectMarkup::of('demand', $targets, null, formId: $form, attributes: ['class' => 'taxmod-full-width'], nothingWord: $draft ? __('— new draft —', 'taxmod-stock') : __('— new demand —', 'taxmod-stock')) . '</label>'
            . '<label class="taxmod-block taxmod-space-above-half">' . esc_html($draft ? __('Name of the new draft', 'taxmod-stock') : __('Name of the new demand', 'taxmod-stock')) . '<br>' . ListPage::field(InputKind::Line, 'name', '', ['form' => $form, 'size' => 40]) . '</label>'
            . '<p class="description">' . esc_html($draft ? __('The ticked positions move with their values and reference into the chosen draft of the same supplier; the name only applies to «new draft».', 'taxmod-stock')
                : __('The ticked positions move with their values; the name only applies to «new demand».', 'taxmod-stock')) . '</p>';

        return ListPage::dialogAction('taxmod-stock-' . ($draft ? 'draft' : 'demand') . '-move-dialog', __('Move to …', 'taxmod-stock'), __('Move positions', 'taxmod-stock'), $body, 'op', 'move', __('Move', 'taxmod-stock'), $form);
    }

    /** @param array<string, string> $actions */
    private function bulkBar(string $tab, array $actions, int $count): string
    {
        $bar = \Taxmod\WordPress\Admin\Bar::bulk(self::BULK_FORM, self::ACTION, $actions, sprintf(/* translators: %d: entries */ _n('%d entry', '%d entries', $count, 'taxmod-stock'), $count));

        return $this->routed($tab, $bar);
    }

    /** As in the cockpit: admin-post routes on «action», so a bulk bar's choice travels as «bulk». */
    private function routed(string $tab, string $bar): string
    {
        return str_replace(
            ['name="action" id="' . self::BULK_FORM . '-action"', '</form>'],
            ['name="bulk" id="' . self::BULK_FORM . '-action"', '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="tab" value="' . esc_attr($tab) . '"></form>'],
            $bar
        );
    }

    /** D-1500: a row's action is an icon square (`$row`), a toolbar's a text button. */
    private function button(string $op, int $order, int $purchase, string $label, string $tab, bool $primary, string $confirm = '', bool $row = false): string
    {
        // F62 (Stefan 28.12.2026): an act on the order or demand asks first while its quantities or head fields are unsaved.
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-inline"' . \TaxmodStock\WordPress\Plugin::leaves()
            . ($confirm === '' ? '' : ListPage::confirm($confirm)) . '>'
            . $this->hidden($op, $tab) . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '">'
            . ($purchase > 0 ? '<input type="hidden" name="purchase" value="' . esc_attr((string) $purchase) . '">' : '')
            . ($row ? ListPage::iconButton(self::ICONS[$op] ?? 'admin-generic', $label, primary: $primary) : ListPage::button($label, '', $primary)) . '</form> ';
    }

    /** D-1500: the icon of each row action. */
    private const ICONS = [
        'takenumber'   => 'yes-alt',
        'untakenumber' => 'undo',
        'again'    => 'controls-repeat',
        'ordered'  => 'yes',
        'cart'     => 'cart',
        'discard'  => 'dismiss',
        'back'     => 'undo',
        'unsourceall' => 'undo',
        'restore'  => 'undo',
        'unsource' => 'undo',
        'remove'   => 'trash',
        'private'  => 'hidden',
        'unprivate' => 'undo',
        'unaskall' => 'no-alt',
        'cartundo' => 'undo',
    ];

    /**
     * The cart of a supplier's draft in his shop's own format (the firm's «Warenkorb-Vorlage»): the lines to copy, a download
     * of the file and the shop's upload page in a new tab (D-1682). Positions without article number are named, not written.
     *
     * @param list<array{number: string, quantity: float, label: string, maker?: string}> $rows
     */
    private function cartBlock(int $order, string $merchant, array $rows, string $tab): string
    {
        $firm = $this->stock->linkTemplates($merchant);
        $cart = CartFile::build($firm['cart_head'], $firm['cart_line'], $rows);
        $none = count($cart->lines) === ($firm['cart_head'] === '' ? 0 : 1) ? __('No position with item no.', 'taxmod-stock') : '';

        // Stefan 07.12.: only «Datei ansehen» — the modeller's file dialog shows the cart (CSV as table or raw) and downloads it.
        if (method_exists(ListPage::class, 'fileDialog')) {
            $upload = preg_match('#^https?://#i', $firm['cart_link']) === 1 ? $firm['cart_link'] : null;
            // A <div>, not a <p>: the dialog's content is no paragraph text (e2e 07.12.).
            $html   = '<div class="taxmod-cart-file"><strong>' . esc_html__('Cart file', 'taxmod-stock') . '</strong> '
                /* translators: %s: supplier */
                . ListPage::fileDialog('taxmod-cart-' . $order, sprintf(__('View cart file %s', 'taxmod-stock'), $merchant), $cart->text(), CartFile::fileName($merchant, gmdate('Y-m-d')), $firm['cart_head'] !== '', $none)
                // Stefan 09.12. «günstigere Teile auswählen»: the same cart by type and value only, the shop proposes the parts.
                . (CartFile::describes($firm['cart_line'])
                    /* translators: %s: supplier */
                    ? ' <strong>' . esc_html__('Type/value only', 'taxmod-stock') . '</strong> ' . ListPage::fileDialog('taxmod-cart-typ-' . $order, sprintf(__('Cart file %s with type/value only (choose parts in the shop)', 'taxmod-stock'), $merchant), CartFile::build($firm['cart_head'], $firm['cart_line'], $rows, true)->text(), CartFile::fileName($merchant, gmdate('Y-m-d'), 'typ'), $firm['cart_head'] !== '')
                    : '')
                . ($upload === null ? '' : ' ' . ListPage::iconLink('external', __('Open the supplier\'s upload page', 'taxmod-stock'), $upload, ['target' => '_blank', 'rel' => 'noopener noreferrer']))
                . '</div>';

            if ($cart->missing !== []) {
                /* translators: %s: the positions without article number */
                $html .= '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(__('Without item no. and manufacturer number, not in the cart: %s', 'taxmod-stock'), implode(' · ', $cart->missing))) . '</p></div>';
            }

            return $html . self::byMakerNotice($cart);
        }

        $html = '<p><label><strong>' . esc_html__('Cart list', 'taxmod-stock') . '</strong> <span class="description">'
            . esc_html($firm['cart_line'] === '' ? __('(item no. quantity, for the shop\'s quick order; format per supplier under Contacts › Company «Cart line»)', 'taxmod-stock') : __('(in the supplier\'s format, to paste or upload as a file)', 'taxmod-stock')) . '</span><br>'
            . ListPage::field(InputKind::Code, 'taxmod_cart_list', $cart->text("\n"), ['rows' => (string) max(2, count($cart->lines))]) . '</label></p>';

        if ($cart->missing !== []) {
            /* translators: %s: the positions without article number */
            $html .= '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(__('Without item no. and manufacturer number, not in the cart: %s', 'taxmod-stock'), implode(' · ', $cart->missing))) . '</p></div>';
        }

        $upload = preg_match('#^https?://#i', $firm['cart_link']) === 1 ? $firm['cart_link'] : null;

        return $html . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . $this->hidden('cart', $tab)
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order) . '">'
            . ListPage::iconButton('download', __('Download cart file', 'taxmod-stock'), name: 'go', value: '1', disabled: $none)
            . ($upload === null ? '' : ' ' . ListPage::iconLink('external', __('Open the supplier\'s upload page', 'taxmod-stock'), $upload, ['target' => '_blank', 'rel' => 'noopener noreferrer']))
            . '</form>';
    }

    private const CART_READ = 'taxmod_stock_cart_read_';

    /**
     * «Warenkorb einlesen»: without a read file the form (firm, file or pasted text); with one the lines, each with its
     * material — found by the firm's «Bezugsquelle», else chosen here — and «Übernehmen» into the firm's draft.
     */
    private function cartReadView(): string
    {
        $read = get_transient(self::CART_READ . get_current_user_id());
        $from = absint($_GET['bedarf'] ?? 0);
        $back = ListPage::button(__('Cancel', 'taxmod-stock'), self::url($from > 0 ? ['tab' => 'bedarf', 'bedarf' => $from] : ['tab' => 'bestellen']), attributes: ['target' => '_self']);

        if (! is_array($read) || empty($_GET['lesen'])) {
            return '<p class="description">' . esc_html__('The file the shop gives out for the cart is read with the company\'s cart line (Contacts › Company). Each number finds its material via the source.', 'taxmod-stock') . '</p>'
                . '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">' . $this->hidden('cartread', 'einlesen')
                . '<input type="hidden" name="bedarf" value="' . esc_attr((string) absint($_GET['bedarf'] ?? 0)) . '">'
                . '<div><span class="taxmod-block">' . esc_html__('Company (empty: recognise by the file\'s header line)', 'taxmod-stock') . '</span>' . FirmChoice::field('firm', $this->stock->firmTree(), absint($_GET['firm'] ?? 0) ?: null) . '</div>'
                . '<p><label>' . esc_html__('File', 'taxmod-stock') . '<br><input type="file" name="file" accept=".csv,.txt,.xls,.xlsx,text/csv,text/plain"></label></p>'
                . '<p><label>' . esc_html__('or paste content', 'taxmod-stock') . '<br>' . ListPage::field(InputKind::LongText, 'text', '', ['rows' => 6]) . '</label></p>'
                . \Taxmod\WordPress\Admin\Bar::buttons([[ListPage::button(__('Read in', 'taxmod-stock'), icon: 'upload')], [$back]]) . '</form>'
                . $this->cartTakeList();
        }

        $page  = new StockPage($this->stock);
        $first = true;
        $rows  = [];

        $sum    = 0.0;
        $priced = false;
        $fresh  = 0;

        foreach ($read['rows'] as $i => $row) {
            $thing = $row['thing'] === null ? null : (int) $row['thing'];
            $cell  = $thing !== null
                ? \Taxmod\WordPress\Admin\Link::to(StockPage::thingUrl($thing, 'bestand'), $row['label'])
                    // Stefan 10.12.: found by the mark the file carried back — the number is new to the material.
                    . (empty($row['new']) ? '' : ' <span class="description">' . esc_html__('(number new as source)', 'taxmod-stock') . '</span>')
                : ($first ? $page->materialPicker('thing[' . $i . ']') : $page->materialChooser('thing[' . $i . ']'));
            $first = $first && $thing !== null;
            $fresh += empty($row['new']) ? 0 : 1;
            $price = isset($row['price']) && is_numeric($row['price']) ? (float) $row['price'] : null;
            $line  = $price === null ? null : $price * (float) (\Taxmod\Core\Renderer\DecimalText::typed((string) $row['quantity']) ?? 0);
            $sum  += $line ?? 0.0;
            $priced = $priced || $price !== null;
            // Stefan 28.12.: what the row answers (the uploaded description) and LCSC's «Partial Match» stand under the number.
            $asked  = trim((string) ($row['asked'] ?? ''));
            $number = esc_html($row['number'])
                . ($asked === '' ? '' : '<br><span class="description">' . esc_html($asked) . '</span>')
                . (empty($row['partial']) ? '' : '<br><em class="taxmod-warning">' . esc_html__('Partial match: check type and size before taking it.', 'taxmod-stock') . '</em>');
            $rows[] = [$number, esc_html($row['quantity']), esc_html($price === null ? '' : ListPage::number($price, 4)), esc_html($line === null ? '' : ListPage::number($line, 2)), $cell];
        }

        $missing = count(array_filter($read['rows'], static fn (array $row): bool => $row['thing'] === null));
        $html    = '<h3>' . esc_html(sprintf(/* translators: %s: firm */ __('Cart of %s', 'taxmod-stock'), $read['firm'])) . '</h3>'
            . ($missing > 0 ? '<p class="description">' . esc_html(sprintf(/* translators: %d: lines */ _n('%d number is not assigned to a material yet: choose a material, it gets the number as source. Without a choice the row is left out.', '%d numbers are not assigned to a material yet: choose a material, it gets the number as source. Without a choice the row is left out.', $missing, 'taxmod-stock'), $missing)) . '</p>' : '')
            . ($read['unread'] === [] ? '' : '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(/* translators: %s: lines */ __('Not readable: %s', 'taxmod-stock'), implode(' · ', $read['unread']))) . '</p></div>')
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . $this->hidden('cartimport', 'einlesen')
            . \Taxmod\WordPress\Admin\Table::plain([[__('Item no.', 'taxmod-stock')], [__('Quantity', 'taxmod-stock')], [__('Unit price', 'taxmod-stock')], [__('Sum', 'taxmod-stock')], [__('Material', 'taxmod-stock')]], $rows)
            // Stefan 10.12. «Preise … dort bestellen, wo es am günstigsten ist»: the file's total as the shop priced it (without shipping).
            . ($priced ? '<p><strong>' . esc_html(sprintf(/* translators: 1: firm, 2: total */ __('Goods value according to the file of %1$s: %2$s (without shipping)', 'taxmod-stock'), $read['firm'], ListPage::number($sum, 2))) . '</strong></p>' : '')
            . \Taxmod\WordPress\Admin\Bar::buttons([
                [ListPage::button(__('Take into the draft', 'taxmod-stock'), icon: 'yes')],
                // Stefan 10.12. «… und entscheide später»: only the numbers into the materials, no draft.
                [ListPage::button(__('Take as quotes', 'taxmod-stock'), '', false, 'op', 'cartsources', icon: 'database-import',
                    attributes: ['title' => __('Prices stand for 14 days as quotes of the demand positions; the shop numbers go to the materials as sources. No draft.', 'taxmod-stock')])],
                [ListPage::button(__('Other file', 'taxmod-stock'), self::url(['tab' => 'einlesen']), attributes: ['target' => '_self'])],
                [$back],
            ]) . '</form>';

        return $html;
    }

    /** Stefan 27./28.12. (LCSC «export_project_….xls»): a workbook is read by its columns; one that cannot be read asks for CSV. */
    public static function workbookProblem(string $text): ?string
    {
        return \TaxmodStock\Core\Spreadsheet::is($text) && \TaxmodStock\Core\Spreadsheet::rows($text) === null
            ? __('This Excel file cannot be read. Save it as CSV and read it in again.', 'taxmod-stock') : null;
    }

    /** admin-post «cartread»: the file (or pasted text) read and looked up, kept for this user for an hour; nothing written. */
    private function readCartFile(int $firm): never
    {
        $text = '';
        $file = $_FILES['file'] ?? null;

        if (is_array($file) && (int) ($file['error'] ?? 4) === 0 && is_uploaded_file((string) $file['tmp_name']) && (int) $file['size'] <= 1048576) {
            $text = (string) file_get_contents((string) $file['tmp_name']);
        }

        if (trim($text) === '') {
            $text = (string) wp_unslash($_POST['text'] ?? '');
        }

        $demand = absint($_POST['bedarf'] ?? 0);
        // Stefan 27.12.: after a failed read the form keeps its firm and demand.
        $again  = static fn (int $firm): string => self::url(['tab' => 'einlesen'] + array_filter(['bedarf' => $demand, 'firm' => $firm]));

        if (($problem = self::workbookProblem($text)) !== null) {
            Notice::remember('error', $problem);
            wp_safe_redirect($again($firm));
            exit;
        }

        try {
            // Stefan 10.12.: the firm comes from the file's head line where the field was left empty (among the shops asked first).
            $firm = $firm ?: ($this->stock->cartFirmOf($text, $demand > 0 ? $this->stock->askedFirms($demand) : []) ?: $this->stock->cartFirmOf($text));
            $read = $this->stock->readCart($firm ?: throw StockError::noMerchant(), $text);

            if ($read['rows'] === []) {
                Notice::remember('error', __('No row read. Does the company\'s cart line fit the file?', 'taxmod-stock'));
                wp_safe_redirect($again($firm));
                exit;
            }

            set_transient(self::CART_READ . get_current_user_id(), $read + ['firm_id' => $firm, 'demand' => $demand], HOUR_IN_SECONDS);
            wp_safe_redirect(self::url(['tab' => 'einlesen', 'lesen' => 1] + ($demand > 0 ? ['bedarf' => $demand] : [])));
        } catch (StockError $e) {
            Notice::remember('error', Messages::of($e));
            wp_safe_redirect($again($firm));
        }

        exit;
    }

    /**
     * admin-post «cartimport»: the kept lines into the firm's draft.
     *
     * @param array<int|string, int> $chosen row index → material for an unknown number
     * @return array<string, mixed>
     */
    private function importCartFile(array $chosen, bool $sourcesOnly = false): array
    {
        $key  = self::CART_READ . get_current_user_id();
        $read = get_transient($key);

        if (! is_array($read)) {
            throw StockError::nothingToBook();
        }

        if ($sourcesOnly) {
            $result = $this->stock->importCartSources((int) $read['firm_id'], $read['rows'], array_filter(array_map('intval', $chosen)));
            delete_transient($key);

            return $result + ['demand' => (int) ($read['demand'] ?? 0)];
        }

        $result = $this->stock->importCart((int) $read['firm_id'], $read['rows'], array_filter(array_map('intval', $chosen)), sprintf(/* translators: %s: date */ __('Cart %s', 'taxmod-stock'), current_time('d.m.Y')), (int) ($read['demand'] ?? 0));
        delete_transient($key);

        return $result;
    }

    /** @return array<int, array{merchant: string, number: string, price: string}> the picks posted by the comparison, «nicht jetzt» left out */
    private function picks(): array
    {
        $out = [];

        foreach ((array) ($_POST['pick'] ?? []) as $purchase => $raw) {
            $pick = json_decode((string) wp_unslash((string) $raw), true);

            if (absint($purchase) > 0 && is_array($pick) && trim((string) ($pick['merchant'] ?? '')) !== '') {
                $out[absint($purchase)] = ['merchant' => sanitize_text_field((string) $pick['merchant']), 'number' => sanitize_text_field((string) ($pick['number'] ?? '')), 'price' => sanitize_text_field((string) ($pick['price'] ?? ''))];
            }
        }

        return $out;
    }

    /** admin-post «cart»: the cart file of a supplier's draft as a download; nothing is written. */
    private function sendCart(int $order, int $for = 0): never
    {
        $orders    = $this->stock->table('order');
        $p         = $this->stock->purchasing();
        $names     = $for > 0 ? array_replace([], ...array_values($this->stock->firms() ?: [[]])) : [];
        $merchant  = $names[$for] ?? $p->merchantOf($order, $orders);
        $firm      = $this->stock->linkTemplates($merchant);
        $cart      = CartFile::build($firm['cart_head'], $firm['cart_line'], $this->stock->cartRows($order, isset($names[$for]) ? $for : 0));

        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . CartFile::fileName($merchant, gmdate('Y-m-d')) . '"');
        echo $cart->text(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV file, not HTML
        exit;
    }

    private function hidden(string $op, string $tab): string
    {
        return '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="op" value="' . esc_attr($op) . '">'
            . '<input type="hidden" name="tab" value="' . esc_attr($tab) . '">' . wp_nonce_field(self::ACTION, '_wpnonce', true, false);
    }
}
