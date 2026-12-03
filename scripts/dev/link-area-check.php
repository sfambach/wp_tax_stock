<?php declare(strict_types=1);

/**
 * D-1680 L6 against a local WordPress: every page of the Lager is one link area, so a jump between two of them stays in the
 * tab (L2) and a jump to the modeller opens the modeller's tab (L3).
 *
 *     php scripts/dev/link-area-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Admin\Link;
use TaxmodStock\WordPress\Admin\Pages;

$bad = 0;

function check(string $what, bool $passed): void
{
    global $bad;
    echo ($passed ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $passed ? 0 : 1;
}

if (! class_exists(Link::class)) {
    echo "  FAIL the modeller has no Link building block (D-1680)\n";
    exit(1);
}

// The menu shows what the person may open; the owner may open everything.
wp_set_current_user(1);

$page = static fn (string $slug, string $tab = ''): string => admin_url('admin.php?page=' . $slug . ($tab === '' ? '' : '&tab=' . $tab));

// His card 03.12.: the area is the area of the logistics menu.
check('L6: Material is a tab of the stock page but stands under Stammdaten', Link::area($page(Pages::STOCK, 'material')) === 'taxmod-masterdata');
check('L6: Verbrauch on the same page stands under Bestand', Link::area($page(Pages::STOCK, 'verbrauch')) === 'taxmod-stock');
check('L6: Kontakte and Auswahllisten are Stammdaten too', Link::area($page(Pages::CONTACTS)) === 'taxmod-masterdata' && Link::area($page(Pages::CHOICES)) === 'taxmod-masterdata');
check('L2: two steps of the goods receipt stay in the tab', Link::target($page(Pages::INBOUND, 'arrived'), Link::area($page(Pages::INBOUND, 'ordered'))) === '');
check('L2: «Als Set einlagern» and «Aufteilen» of a receipt row stay in the goods receipt\'s tab (D-1440)', Link::target($page(Pages::STOCK, 'wareneingang'), Link::area($page(Pages::INBOUND, 'arrived'))) === '');
check('L3: from Bestand to Material opens the Stammdaten tab', Link::target($page(Pages::STOCK, 'material'), Link::area($page(Pages::STOCK, 'verbrauch'))) === 'taxmod-masterdata');
check('L3: from the Lager to the modeller opens the modeller\'s tab', Link::target($page('taxmod'), 'taxmod-stock') === 'taxmod');

exit($bad === 0 ? 0 : 1);
