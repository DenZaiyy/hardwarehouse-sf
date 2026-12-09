<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Order;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Suppression d'un compte depuis le back-office (B9) : les règles de l'espace client, par le même service.
 */
final class UserDeletionTest extends WebTestCase
{
    use CreatesShopEntities;

    public function testSuperAdminDeletesACustomerWithADeliveredOrder(): void
    {
        $client = static::createClient();
        $customer = $this->createUser();
        $order = $this->createOrder($customer)->setStatus(OrderStatus::DELIVERED)->setCustomerEmail('client@example.com');
        $this->logInSuperAdmin($client);
        [$customerId, $orderId] = [$customer->getId(), $order->getId()];
        [$url, $token] = $this->deleteActionOf($client, $customer);

        $client->request('POST', $url, ['token' => $token]);

        self::assertResponseRedirects();
        $this->entityManager()->clear();
        self::assertNull($this->entityManager()->find(User::class, $customerId));
        $keptOrder = $this->entityManager()->find(Order::class, $orderId);
        self::assertNotNull($keptOrder);
        // Par le service de l'espace client : la suppression par défaut d'EasyAdmin gardait l'e-mail
        self::assertNull($keptOrder->getCustomerEmail());
    }

    public function testDeleteActionIsHiddenForACustomerWithAnOrderUnderway(): void
    {
        $client = static::createClient();
        $customer = $this->createUser();
        $this->createOrder($customer);
        $this->logInSuperAdmin($client);

        $crawler = $this->listPageOf($client, $customer);

        self::assertCount(0, $crawler->filter(sprintf('tr[data-id="%d"] .action-delete', $customer->getId())));
    }

    public function testDeleteActionIsHiddenForAdministrators(): void
    {
        $client = static::createClient();
        $administrator = $this->createUser('admin')->setRoles(['ROLE_ADMIN']);
        $this->logInSuperAdmin($client);

        $crawler = $this->listPageOf($client, $administrator);

        self::assertCount(0, $crawler->filter(sprintf('tr[data-id="%d"] .action-delete', $administrator->getId())));
    }

    /** Masquer l'action ne l'empêche pas de s'exécuter : la règle est revérifiée au moment de supprimer. */
    public function testDeletionRacingANewOrderIsRefusedWithItsReason(): void
    {
        $client = static::createClient();
        $customer = $this->createUser();
        $this->logInSuperAdmin($client);
        [$url, $token] = $this->deleteActionOf($client, $customer);

        // La commande arrive entre l'affichage de la liste et la confirmation de la suppression
        $this->createOrder($customer);
        $this->entityManager()->flush();
        $client->request('POST', $url, ['token' => $token]);

        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Une commande est en cours.');
        $this->entityManager()->clear();
        self::assertNotNull($this->entityManager()->find(User::class, $customer->getId()));
    }

    private function logInSuperAdmin(KernelBrowser $client): void
    {
        $client->loginUser($this->createUser('admin')->setRoles(['ROLE_SUPER_ADMIN']));
        $this->entityManager()->flush();
    }

    /** La page de liste réduite au compte par la recherche, sa ligne comprise. */
    private function listPageOf(KernelBrowser $client, User $account): Crawler
    {
        $crawler = $client->request('GET', '/fr/admin/user?query='.urlencode((string) $account->getEmail()));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('tr[data-id="%d"]', $account->getId())));

        return $crawler;
    }

    /**
     * L'action Supprimer telle que la page de liste la propose : son URL et le jeton CSRF de la page.
     *
     * @return array{string, string}
     */
    private function deleteActionOf(KernelBrowser $client, User $account): array
    {
        $crawler = $this->listPageOf($client, $account);
        $action = $crawler->filter(sprintf('tr[data-id="%d"] .action-delete', $account->getId()));
        self::assertCount(1, $action);
        $formId = $action->attr('data-ea-action-form-id');
        $url = null !== $formId ? $crawler->filter('#'.$formId)->attr('action') : $action->attr('href');

        return [(string) $url, (string) $crawler->filter('#action-confirmation-form input[name="token"]')->attr('value')];
    }
}
