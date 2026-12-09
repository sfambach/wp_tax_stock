<?php declare(strict_types=1);

namespace TaxmodStock\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodStock\Core\PurchaseWording;

final class PurchaseWordingTest extends TestCase
{
    #[Test]
    public function the_material_s_own_name_or_its_group_in_front_is_a_repetition_and_a_name_of_its_own_is_not(): void
    {
        self::assertTrue(PurchaseWording::repeatsMaterial('BC640', 'bc640', 'Transistoren'));
        // Prüftor 09.12. (e2e 0.64.350, material #57127): an old import words the purchase by the group.
        self::assertTrue(PurchaseWording::repeatsMaterial('Buchsenleiste · 40 polig · 2,54 mm · Rundkontakte', '1×40 polig · 2,54 mm', 'Buchsenleiste'));
        self::assertFalse(PurchaseWording::repeatsMaterial('LM2930T-5.0 ×5', 'LM2930T-5.0', 'Spannungsregler'));
        self::assertFalse(PurchaseWording::repeatsMaterial('Buchsenleisten-Set', '1×40 polig', 'Buchsenleiste'), 'a longer word is not the group');
        self::assertFalse(PurchaseWording::repeatsMaterial('Stiftleiste · 40 polig', '1×40 polig', ''));
    }
}
