<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Utils\Cart;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeSession;

/**
 * Commande en cours gardée en session : quantités seulement, jamais de prix.
 */
class CartTest extends TestCase
{
    /**
     * @param array<string,mixed> $values
     */
    private function cart(array $values = []): Cart
    {
        return new Cart(FakeSession::withValues($this, $values));
    }

    public function testANewCartIsEmpty(): void
    {
        $cart = $this->cart();

        $this->assertTrue($cart->isEmpty());
        $this->assertSame([], $cart->items());
        $this->assertSame(0, $cart->count());
    }

    public function testAddingTheSameProductTwiceAddsUpTheQuantities(): void
    {
        $cart = $this->cart();

        $cart->add(3, 2);
        $cart->add(3, 1);

        $this->assertSame([3 => 3], $cart->items());
        $this->assertSame(3, $cart->count());
    }

    public function testSettingAQuantityToZeroRemovesTheLine(): void
    {
        $cart = $this->cart(['cart' => [3 => 2, 5 => 1]]);

        $cart->set(3, 0);

        $this->assertSame([5 => 1], $cart->items());
    }

    public function testQuantitiesAreCappedToAvoidAbsurdOrders(): void
    {
        $cart = $this->cart();

        $cart->set(3, 10000);

        $this->assertSame(Cart::MAX_QUANTITY, $cart->quantity(3));
    }

    /** Une session bricolée à la main ne doit pas faire planter l'affichage. */
    public function testBrokenSessionContentIsIgnored(): void
    {
        $cart = $this->cart(['cart' => [0 => 5, 3 => 'deux', 4 => -1, 7 => '2']]);

        $this->assertSame([7 => 2], $cart->items());
    }

    public function testClearEmptiesEverything(): void
    {
        $cart = $this->cart(['cart' => [3 => 2]]);

        $cart->clear();

        $this->assertTrue($cart->isEmpty());
    }

    public function testWithoutSessionTheCartStaysEmptyWithoutError(): void
    {
        $cart = new Cart(null);

        $cart->add(3, 2);

        $this->assertSame([], $cart->items());
        $this->assertSame(0, $cart->count());
    }
}
