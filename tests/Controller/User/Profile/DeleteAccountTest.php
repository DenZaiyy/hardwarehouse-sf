<?php

declare(strict_types=1);

namespace App\Tests\Controller\User\Profile;

use App\Entity\User;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Suppression du compte depuis l'espace client (B9) : le mot de passe actuel la confirme, la session se ferme, et
 * une commande en cours la bloque avec son motif.
 */
final class DeleteAccountTest extends WebTestCase
{
    use CreatesShopEntities;

    private const string PASSWORD = 'Secret-De-Test-2026!';

    public function testDeletionPageRequiresTheCustomerToBeLoggedIn(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/profile/delete');

        self::assertResponseRedirects('/fr/connexion');
    }

    public function testWrongPasswordKeepsTheAccount(): void
    {
        $client = static::createClient();
        $customer = $this->createCustomerWithPassword();
        $client->loginUser($customer);

        $this->submitDeletion($client, 'Pas-Le-Bon-Secret-1!');

        // 422 : Turbo réaffiche alors le formulaire avec son erreur
        self::assertResponseStatusCodeSame(422);
        self::assertTrue($this->stillExists($customer));
    }

    public function testDeletionLogsOutAndReturnsHome(): void
    {
        $client = static::createClient();
        $customer = $this->createCustomerWithPassword();
        $client->loginUser($customer);

        $this->submitDeletion($client, self::PASSWORD);

        self::assertResponseRedirects('/fr', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Votre compte a été supprimé.');
        self::assertFalse($this->stillExists($customer));
        $client->request('GET', '/fr/profile');
        self::assertResponseRedirects('/fr/connexion');
    }

    public function testOtherSessionsEndWithTheAccount(): void
    {
        $client = static::createClient();
        $customer = $this->createCustomerWithPassword();
        $client->loginUser($customer);
        $otherBrowser = $client->getCookieJar()->all();
        $client->getCookieJar()->clear();
        $client->loginUser($customer);

        $this->submitDeletion($client, self::PASSWORD);
        self::assertResponseRedirects('/fr', 303);

        // Le même compte, ouvert dans un autre navigateur : sa requête suivante est anonyme, sans erreur 500
        $client->getCookieJar()->clear();
        foreach ($otherBrowser as $cookie) {
            $client->getCookieJar()->set($cookie);
        }
        $client->request('GET', '/fr/profile');
        self::assertResponseRedirects('/fr/connexion');
    }

    public function testDeletionIsRefusedWhileAnOrderIsUnderway(): void
    {
        $client = static::createClient();
        $customer = $this->createCustomerWithPassword();
        $this->createOrder($customer);
        $this->entityManager()->flush();
        $client->loginUser($customer);

        $client->request('GET', '/fr/profile/delete');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.account-delete-refusal', 'Une commande est en cours.');
        self::assertSelectorNotExists('form[name="delete_account_form"]');
    }

    /** Une commande passée dans un autre onglet pendant que la page était ouverte : le motif s'affiche. */
    public function testOrderPlacedWhileThePageWasOpenStopsTheDeletionWithItsReason(): void
    {
        $client = static::createClient();
        $customer = $this->createCustomerWithPassword();
        $client->loginUser($customer);
        $crawler = $client->request('GET', '/fr/profile/delete');
        $form = $crawler->filter('form[name="delete_account_form"]')->form(['delete_account_form[password]' => self::PASSWORD]);

        $this->createOrder($customer);
        $this->entityManager()->flush();
        $client->submit($form);

        // Turbo n'affiche la réponse d'un formulaire que si elle redirige ou signale une erreur
        self::assertResponseRedirects('/fr/profile/delete', 303);
        $client->followRedirect();
        self::assertSelectorTextContains('.account-delete-refusal', 'Une commande est en cours.');
        self::assertTrue($this->stillExists($customer));
    }

    public function testProfileLinksToTheDeletionPage(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $client->request('GET', '/fr/profile');

        self::assertSelectorExists('a.profile-delete-link[href="/fr/profile/delete"]');
    }

    private function submitDeletion(KernelBrowser $client, string $password): void
    {
        $crawler = $client->request('GET', '/fr/profile/delete');
        $client->submit($crawler->filter('form[name="delete_account_form"]')->form([
            'delete_account_form[password]' => $password,
        ]));
    }

    private function createCustomerWithPassword(): User
    {
        $customer = $this->createUser();
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertInstanceOf(UserPasswordHasherInterface::class, $hasher);
        $customer->setPassword($hasher->hashPassword($customer, self::PASSWORD));
        $this->entityManager()->flush();

        return $customer;
    }

    /** Relit la base : le client redémarre le noyau entre deux requêtes, avec un autre gestionnaire d'entités. */
    private function stillExists(User $customer): bool
    {
        $this->entityManager()->clear();

        return null !== $this->entityManager()->find(User::class, $customer->getId());
    }
}
