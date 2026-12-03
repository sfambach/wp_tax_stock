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

$page = static fn (string $slug): string => admin_url('admin.php?page=' . $slug);

check('L6: material and goods receipt are one area', Link::area($page(Pages::STOCK)) === Link::area($page(Pages::INBOUND)));
check('L6: every page of the Lager is the area taxmod-lager', array_unique(array_map(static fn (string $s): string => Link::area($page($s)), [Pages::COCKPIT, Pages::PURCHASE, Pages::INBOUND, Pages::STOCK, Pages::CONTACTS, Pages::CHOICES, Pages::SETTINGS, Pages::RECORD, Pages::TEST_RULES])) === ['taxmod-lager']);
check('L2: a jump between two Lager pages stays in the tab', Link::target($page(Pages::RECORD), Link::area($page(Pages::STOCK))) === '');
check('L3: from the Lager to the modeller opens the modeller\'s tab', Link::target($page('taxmod'), 'taxmod-lager') === 'taxmod');

exit($bad === 0 ? 0 : 1);
