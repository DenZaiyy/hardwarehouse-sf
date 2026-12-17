<?php

declare(strict_types=1);

namespace App\Tests\Controller\Page;

use App\Entity\Carrier;
use App\Entity\Order;
use App\Entity\Shipment;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Enum\ShipmentStatus;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Fonction de rétractation en ligne : tout client, avec ou sans compte, retrouve sa commande par sa référence et son
 * e-mail, puis confirme. Une recherche infructueuse ne dit rien de l'existence d'une commande, et son débit est limité.
 */
final class WithdrawalControllerTest extends WebTestCase
{
    use CreatesShopEntities;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testGuestWithdrawsWithTheReferenceAndEmail(): void
    {
        $order = $this->order(null, OrderStatus::SHIPPED);
        $this->client->request('GET', '/fr/retractation');
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Continuer', $this->lookupFields($order));
        self::assertResponseRedirects('/fr/retractation/confirmation');
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', (string) $order->getReference());

        $this->client->submitForm('Confirmer la rétractation');

        self::assertResponseRedirects();
        self::assertEmailCount(2);
        self::assertSame(OrderStatus::WITHDRAWAL_REQUESTED, $this->reload($order)->getStatus());
    }

    public function testWrongEmailGetsANeutralMessage(): void
    {
        $order = $this->order(null, OrderStatus::SHIPPED);
        $this->client->request('GET', '/fr/retractation');

        $this->client->submitForm('Continuer', ['withdrawal_lookup[reference]' => (string) $order->getReference(), 'withdrawal_lookup[email]' => 'quelqu-un@example.com']);

        self::assertSelectorTextContains('main', 'Aucune commande ouverte à la rétractation ne correspond');
        self::assertSame(OrderStatus::SHIPPED, $this->reload($order)->getStatus());
    }

    public function testClosedOrderIsExplained(): void
    {
        $order = $this->order(null, OrderStatus::DELIVERED);
        $carrier = (new Carrier())->setName('Transporteur '.bin2hex(random_bytes(3)))->setDescription('48 h')->setPrice('4.90');
        $this->entityManager()->persist($carrier);
        $order->addShipment((new Shipment())
            ->setCarrier($carrier)
            ->setTrackingNumber('6A123456789FR')
            ->setDeliveryDate(new \DateTimeImmutable('-30 days'))
            ->setStatus(ShipmentStatus::DELIVERED));
        $this->entityManager()->flush();
        $this->client->request('GET', '/fr/retractation');

        $this->client->submitForm('Continuer', $this->lookupFields($order));

        self::assertSelectorTextContains('main', 'Le délai de rétractation de cette commande est passé');
    }

    public function testConfirmationTwiceAcknowledgesOnce(): void
    {
        $order = $this->order(null, OrderStatus::CONFIRMED);
        $this->client->request('GET', '/fr/retractation');
        $this->client->submitForm('Continuer', $this->lookupFields($order));
        $form = $this->client->followRedirect()->selectButton('Confirmer la rétractation')->form();
        $this->client->submit($form);

        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertEmailCount(0);
    }

    public function testCustomerFindsTheButtonOnAnOpenOrder(): void
    {
        $customer = $this->createUser();
        $order = $this->order($customer, OrderStatus::SHIPPED);
        $this->client->loginUser($customer);

        $page = $this->client->request('GET', '/fr/profile/orders/'.$order->getReference());

        self::assertCount(1, $page->filter(\sprintf('a[href$="/fr/profile/orders/%s/withdraw"]', $order->getReference())));
    }

    public function testNoButtonOnACancelledOrder(): void
    {
        $customer = $this->createUser();
        $order = $this->order($customer, OrderStatus::CANCELLED);
        $this->client->loginUser($customer);

        $page = $this->client->request('GET', '/fr/profile/orders/'.$order->getReference());

        self::assertCount(0, $page->filter('a[href$="/withdraw"]'));
    }

    public function testCustomerButtonLeadsToTheConfirmation(): void
    {
        $customer = $this->createUser();
        $order = $this->order($customer, OrderStatus::DELIVERED);
        $this->client->loginUser($customer);

        $this->client->request('GET', '/fr/profile/orders/'.$order->getReference().'/withdraw');
        self::assertResponseRedirects('/fr/retractation/confirmation');
        $this->client->followRedirect();
        $this->client->submitForm('Confirmer la rétractation');

        self::assertResponseRedirects('/fr/profile/orders/'.$order->getReference());
        self::assertSame(OrderStatus::WITHDRAWAL_REQUESTED, $this->reload($order)->getStatus());
    }

    public function testAnotherCustomerCannotWithdrawTheOrder(): void
    {
        $order = $this->order($this->createUser(), OrderStatus::SHIPPED);
        $this->client->loginUser($this->createUser('voisin'));

        $this->client->request('GET', '/fr/profile/orders/'.$order->getReference().'/withdraw');

        self::assertResponseStatusCodeSame(404);
    }

    public function testConfirmationNeverWithdrawsAnotherOrderThanTheOneShown(): void
    {
        $shown = $this->order(null, OrderStatus::CONFIRMED);
        $other = $this->order(null, OrderStatus::CONFIRMED);
        $this->client->request('GET', '/fr/retractation');
        $this->client->submitForm('Continuer', $this->lookupFields($shown));
        $form = $this->client->followRedirect()->selectButton('Confirmer la rétractation')->form();
        // Une recherche faite dans un autre onglet remplace la commande gardée en session
        $this->client->request('GET', '/fr/retractation');
        $this->client->submitForm('Continuer', $this->lookupFields($other));

        $this->client->submit($form);

        self::assertEmailCount(0);
        self::assertSame(OrderStatus::CONFIRMED, $this->reload($shown)->getStatus());
        self::assertSame(OrderStatus::CONFIRMED, $this->reload($other)->getStatus());
    }

    public function testReferenceIsFoundWhateverItsCase(): void
    {
        $order = $this->order(null, OrderStatus::CONFIRMED);
        $this->client->request('GET', '/fr/retractation');

        $this->client->submitForm('Continuer', ['withdrawal_lookup[reference]' => strtolower((string) $order->getReference())] + $this->lookupFields($order));

        self::assertResponseRedirects('/fr/retractation/confirmation');
    }

    /** Article 11 bis de la directive 2011/83 : la déclaration fait confirmer le nom, le contrat et l'adresse de l'accusé. */
    public function testConfirmationShowsTheNameAndTheAddressOfTheAcknowledgment(): void
    {
        $order = $this->withAddresses($this->order(null, OrderStatus::CONFIRMED));
        $this->client->request('GET', '/fr/retractation');
        $this->client->submitForm('Continuer', $this->lookupFields($order));

        $page = $this->client->followRedirect();

        self::assertStringContainsString('Jean Dupont', $page->filter('main')->text());
        self::assertStringContainsString((string) $order->getCustomerEmail(), $page->filter('main')->text());
    }

    /** Article L221-24 : le remboursement peut attendre la récupération des produits ou la preuve de leur envoi. */
    public function testShippedOrderIsToldTheRefundCanWaitForTheProducts(): void
    {
        $order = $this->order(null, OrderStatus::SHIPPED);
        $carrier = (new Carrier())->setName('Transporteur '.bin2hex(random_bytes(3)))->setDescription('48 h')->setPrice('4.90');
        $this->entityManager()->persist($carrier);
        $order->addShipment((new Shipment())->setCarrier($carrier)->setTrackingNumber('6A123456789FR')->setStatus(ShipmentStatus::IN_TRANSIT));
        $this->entityManager()->flush();
        $this->client->request('GET', '/fr/retractation');
        $this->client->submitForm('Continuer', $this->lookupFields($order));

        $page = $this->client->followRedirect();

        self::assertStringContainsString('preuve de leur expédition', $page->filter('main')->text());
    }

    private function order(?User $customer, OrderStatus $status): Order
    {
        $order = $this->createOrder($customer)
            ->setStatus($status)
            ->setCustomerEmail(\sprintf('client-%s@example.com', bin2hex(random_bytes(3))));
        $this->entityManager()->flush();

        return $order;
    }

    /** @return array<string, string> */
    private function lookupFields(Order $order): array
    {
        // La casse de l'e-mail ne compte pas
        return ['withdrawal_lookup[reference]' => (string) $order->getReference(), 'withdrawal_lookup[email]' => strtoupper((string) $order->getCustomerEmail())];
    }

    private function reload(Order $order): Order
    {
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(Order::class, $order->getId());
        self::assertInstanceOf(Order::class, $reloaded);

        return $reloaded;
    }
}
