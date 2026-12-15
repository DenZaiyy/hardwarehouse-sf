<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Tests\Support\CreatesShopEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Les écrans de l'administration nomment leurs entités dans la langue de l'interface : sans libellé traduit, EasyAdmin
 * affichait le nom de la classe (Order, Shipment) et le signalait comme traduction manquante.
 */
final class AdminEntityLabelsTest extends WebTestCase
{
    use CreatesShopEntities;

    /** @return iterable<string, array{string, string}> */
    public static function screens(): iterable
    {
        yield 'commandes' => ['/fr/admin/order', 'Commandes'];
        yield 'expéditions' => ['/fr/admin/shipment', 'Expéditions'];
        yield 'factures' => ['/fr/admin/invoice', 'Factures'];
        yield 'transporteurs' => ['/fr/admin/carrier', 'Transporteurs'];
        yield 'avis' => ['/fr/admin/rating', 'Avis'];
        yield 'paniers' => ['/fr/admin/cart', 'Paniers'];
        yield 'utilisateurs' => ['/fr/admin/user', 'Utilisateurs'];
        yield 'orders' => ['/en/admin/order', 'Orders'];
        yield 'shipments' => ['/en/admin/shipment', 'Shipments'];
    }

    #[DataProvider('screens')]
    public function testScreenNamesItsEntityInTheInterfaceLanguage(string $url, string $label): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser('admin')->setRoles(['ROLE_SUPER_ADMIN']));
        $this->entityManager()->flush();

        $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertPageTitleContains($label);
    }
}
