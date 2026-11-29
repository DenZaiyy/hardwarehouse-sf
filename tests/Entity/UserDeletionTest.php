<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Cart;
use App\Entity\CartLine;
use App\Entity\User;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class UserDeletionTest extends KernelTestCase
{
    use CreatesShopEntities;

    public function testDeletingACustomerAlsoDeletesTheirCartAndItsLines(): void
    {
        self::bootKernel();
        $customer = $this->createUser();
        $cart = $this->createGuestCart(bin2hex(random_bytes(8)), bin2hex(random_bytes(12)), 'ryzen-7-7800x3d', 2, '449.90');
        $cart->setUser($customer);
        $this->entityManager()->flush();
        $cartId = $cart->getId();
        $customerId = $customer->getId();
        // Comme dans l'administration : le client est relu depuis la base avant d'être supprimé
        $this->entityManager()->clear();
        $customer = $this->entityManager()->find(User::class, $customerId);
        self::assertInstanceOf(User::class, $customer);

        // Le panier et ses lignes partent avec le client
        $this->entityManager()->remove($customer);
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        self::assertNull($this->entityManager()->find(Cart::class, $cartId));
        self::assertSame(0, $this->entityManager()->getRepository(CartLine::class)->count(['cart' => $cartId]));
    }
}
