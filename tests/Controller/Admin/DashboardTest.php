<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Enum\OrderStatus;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Tableau de bord EasyAdmin : les chiffres des ventes, les dernières commandes et un menu rangé, traduit, sans les
 * écrans techniques (lignes de panier et de commande).
 */
final class DashboardTest extends WebTestCase
{
    use CreatesShopEntities;

    public function testDashboardShowsTheSalesFiguresAndTheLatestOrders(): void
    {
        $client = static::createClient();
        $order = $this->createOrder(null)->setStatus(OrderStatus::CONFIRMED);
        $this->logInAdministrator($client);

        $crawler = $client->request('GET', '/fr/admin');

        self::assertResponseIsSuccessful();
        $figures = $crawler->filter('#sales-figures .card');
        self::assertCount(4, $figures);
        foreach (["Chiffre d'affaires", 'Commandes payées', 'Panier moyen', 'À expédier'] as $label) {
            self::assertStringContainsString($label, $crawler->filter('#sales-figures')->text());
        }
        self::assertSelectorTextContains('#latest-orders', (string) $order->getReference());
        self::assertSelectorExists(sprintf('#latest-orders a[href$="/admin/order/%d"]', $order->getId()));
        self::assertSelectorExists('#best-sellers');
    }

    public function testMenuGroupsTheScreensInFrenchWithoutTheTechnicalOnes(): void
    {
        $client = static::createClient();
        $this->logInAdministrator($client);

        $menu = $client->request('GET', '/fr/admin')->filter('#main-menu');

        foreach (['Tableau de bord', 'Ventes', 'Commandes', 'Factures', 'Expéditions', 'Clients', 'Paniers', 'Catalogue', 'Avis clients', 'Transporteurs', 'Back-office du catalogue'] as $label) {
            self::assertStringContainsString($label, $menu->text());
        }
        foreach (['Cart line', 'Order line', 'Add carrier', 'Dashboard'] as $label) {
            self::assertStringNotContainsString($label, $menu->text());
        }
        self::assertCount(1, $menu->filter('a[href$="/admin"][target="_blank"]'));
    }

    public function testMenuAndFiguresAreTranslatedInEnglish(): void
    {
        $client = static::createClient();
        $this->logInAdministrator($client);

        $crawler = $client->request('GET', '/en/admin');

        self::assertStringContainsString('Sales', $crawler->filter('#main-menu')->text());
        self::assertStringContainsString('Revenue', $crawler->filter('#sales-figures')->text());
    }

    public function testLatestOrdersShowEveryStatusWithItsColour(): void
    {
        $client = static::createClient();
        foreach (OrderStatus::cases() as $status) {
            $this->createOrder(null)->setStatus($status);
        }
        $this->logInAdministrator($client);

        $crawler = $client->request('GET', '/fr/admin');

        self::assertResponseIsSuccessful();
        $badges = $crawler->filter('#latest-orders .badge');
        self::assertCount(\count(OrderStatus::cases()), $badges);
        foreach ($badges as $badge) {
            self::assertMatchesRegularExpression('/\btext-bg-\w+/', (string) $badge->getAttribute('class'));
        }
    }

    private function logInAdministrator(KernelBrowser $client): void
    {
        $client->loginUser($this->createUser('admin')->setRoles(['ROLE_ADMIN']));
        $this->entityManager()->flush();
    }
}
