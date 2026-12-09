<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Stefan 08.12. «buttons schon wieder unten», 09.12. «oben die Kopfdaten … dann die Buttons … dann die Auflistung»: guard that
 * the head's fields stand in the summary, the cart file and «Als bestellt markieren» in the bar, the positions below.
 */
final class OrderedHeadPlacementTest extends TestCase
{
    private static function method(string $name): string
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/PurchasePage.php');
        self::assertSame(1, preg_match('/function ' . $name . '\(.*?\n    }\n/s', $src, $m), $name);

        return $m[0];
    }

    #[Test]
    public function the_order_page_renders_the_head_and_its_buttons_before_the_positions(): void
    {
        $view = self::method('orderView');
        $head = strpos($view, 'orderHeadControls(');
        $bar  = strpos($view, "'bar'");
        $list = strpos($view, '$this->details(');

        self::assertNotFalse($head);
        self::assertNotFalse($list);
        self::assertLessThan($bar, $head);
        self::assertLessThan($list, $bar);
        self::assertStringContainsString("'act', 'ordered'", $view, '«Als bestellt markieren» is a button of the bar');
        self::assertStringContainsString("\$cart['bar']", $view, 'the cart file is a button of the bar');
    }

    #[Test]
    public function the_positions_carry_no_cart_or_ordered_form(): void
    {
        $details = self::method('details');

        self::assertStringNotContainsString('cartBlock(', $details);
        self::assertStringNotContainsString("hidden('ordered'", $details);
        self::assertStringNotContainsString('Als bestellt markieren', $details);
    }
}
