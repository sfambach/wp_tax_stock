<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Stefan 08.12. «buttons schon wieder unten»: guard that the draft's cart file and «Als bestellt markieren» stay above the positions. */
final class OrderedHeadPlacementTest extends TestCase
{
    private static function method(string $name): string
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/WordPress/Admin/PurchasePage.php');
        self::assertSame(1, preg_match('/function ' . $name . '\(.*?\n    }\n/s', $src, $m), $name);

        return $m[0];
    }

    #[Test]
    public function the_order_page_renders_the_head_before_the_positions(): void
    {
        $view = self::method('orderView');
        $head = strpos($view, '$this->orderedHead(');
        $list = strpos($view, '$this->details(');

        self::assertNotFalse($head);
        self::assertNotFalse($list);
        self::assertLessThan($list, $head);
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
