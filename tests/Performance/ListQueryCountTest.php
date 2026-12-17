<?php

declare(strict_types=1);

namespace App\Tests\Performance;

use App\Entity\CreditNote;
use App\Entity\Invoice;
use App\Entity\Rating;
use App\Entity\User;
use App\Tests\Support\CreatesShopEntities;
use App\Tests\Support\FakesCatalogApi;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Une liste ne doit pas faire une requête de plus par ligne (N+1) : le nombre de requêtes SQL est le même avec
 * une ligne et avec cinq. Le noyau redémarre entre deux requêtes, la carte d'identité de Doctrine ne masque donc rien.
 */
final class ListQueryCountTest extends WebTestCase
{
    use CreatesShopEntities;
    use FakesCatalogApi;

    protected function tearDown(): void
    {
        $this->forgetApiResponses();
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminLists(): iterable
    {
        yield 'adresses' => ['address'];
        yield 'commandes' => ['order'];
        yield 'utilisateurs' => ['user'];
        yield 'avis' => ['rating'];
        yield 'avoirs' => ['credit-note'];
    }

    #[DataProvider('adminLists')]
    public function testAdminListQueriesDoNotGrowWithItsRows(string $list): void
    {
        $client = static::createClient();
        $admin = $this->createUser('admin');
        $admin->setRoles(['ROLE_SUPER_ADMIN']);
        $this->entityManager()->flush();
        $client->loginUser($admin);
        // Amorçage : la session et l'utilisateur connecté ne comptent pas dans la mesure
        $client->request('GET', '/fr/admin/carrier');

        $this->addAdminRow($list);
        $withOne = $this->queriesOf($client, '/fr/admin/'.$list);
        for ($i = 0; $i < 4; ++$i) {
            $this->addAdminRow($list);
        }

        self::assertSame($withOne, $this->queriesOf($client, '/fr/admin/'.$list));
    }

    public function testCustomerOrdersQueriesDoNotGrowWithTheOrders(): void
    {
        $client = static::createClient();
        $customer = $this->createUser();
        $this->createOrder($customer);
        $client->loginUser($customer);
        $client->request('GET', '/fr/profile/orders');
        $withOne = $this->queriesOf($client, '/fr/profile/orders');

        // Relu dans le gestionnaire d'entités du noyau courant
        $customer = $this->entityManager()->find(User::class, $customer->getId());
        self::assertInstanceOf(User::class, $customer);
        for ($i = 0; $i < 4; ++$i) {
            $this->createOrder($customer);
        }

        self::assertSame($withOne, $this->queriesOf($client, '/fr/profile/orders'));
    }

    public function testProductReviewsQueriesDoNotGrowWithTheReviews(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $this->apiHasProduct($slug);
        $this->createRating(self::productId($slug));
        // Amorçage : la première requête du noyau compte des requêtes qui ne se répètent pas
        $client->request('GET', '/fr/produits/'.$slug);
        $withOne = $this->queriesOf($client, '/fr/produits/'.$slug);

        for ($i = 0; $i < 4; ++$i) {
            $this->createRating(self::productId($slug));
        }

        self::assertSame($withOne, $this->queriesOf($client, '/fr/produits/'.$slug));
    }

    private function addAdminRow(string $list): void
    {
        match ($list) {
            'address' => $this->createAddress($this->createUser()),
            'order' => $this->createOrder($this->createUser()),
            'user' => $this->createUser(),
            'rating' => $this->createRating(),
            'credit-note' => $this->createCreditNote(),
        };
    }

    private function createCreditNote(): CreditNote
    {
        $order = $this->createOrder($this->createUser());
        $invoice = (new Invoice())
            ->setReference('FAC-TEST-'.bin2hex(random_bytes(4)))
            ->setFilePath('test/facture.pdf')
            ->setCreatedAt(new \DateTimeImmutable());
        $order->setInvoice($invoice);
        $creditNote = (new CreditNote())
            ->setReference('AV-TEST-'.bin2hex(random_bytes(4)))
            ->setFilePath('test/avoir.pdf')
            ->setAmount('120.00')
            ->setCreatedAt(new \DateTimeImmutable())
            ->setInvoice($invoice);
        $order->setCreditNote($creditNote);
        $this->entityManager()->persist($invoice);
        $this->entityManager()->persist($creditNote);
        $this->entityManager()->flush();

        return $creditNote;
    }

    private function createRating(?string $productId = null): Rating
    {
        $rating = (new Rating())->setUser($this->createUser())->setProductId($productId ?? bin2hex(random_bytes(12)))->setNote(4.0)->setComment('Bien');
        $this->entityManager()->persist($rating);
        $this->entityManager()->flush();

        return $rating;
    }

    private function queriesOf(KernelBrowser $client, string $url): int
    {
        $client->enableProfiler();
        $client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $profile = $client->getProfile();
        self::assertNotFalse($profile);

        /** @var \Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector $collector */
        $collector = $profile->getCollector('db');

        return $collector->getQueryCount();
    }
}
