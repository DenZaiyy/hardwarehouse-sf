<?php

declare(strict_types=1);

namespace App\Tests\Controller\User\Profile;

use App\Entity\Carrier;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Entity\Shipment;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Enum\ShipmentStatus;
use App\Service\Order\OrderRefund;
use App\Tests\Support\CreatesShopEntities;
use App\Tests\Support\FakeRefundGateway;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * « Mes commandes » : chaque client ne voit que ses commandes, et le détail d'une commande d'un autre
 * client est introuvable plutôt qu'interdit (son existence n'est pas révélée).
 */
final class OrderControllerTest extends WebTestCase
{
    use CreatesShopEntities;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testCustomerSeesOnlyTheirOwnOrders(): void
    {
        $customer = $this->createUser();
        $own = $this->orderWithLine($customer, quantity: 2);
        $other = $this->orderWithLine($this->createUser('autre'), quantity: 1);

        $this->client->loginUser($customer);
        $page = $this->client->request('GET', '/fr/profile/orders');

        self::assertResponseIsSuccessful();
        $rows = $page->filter('table tbody tr');
        self::assertCount(1, $rows);
        self::assertStringContainsString((string) $own->getReference(), $rows->text());
        self::assertStringContainsString('Confirmé', $rows->text());
        self::assertStringNotContainsString((string) $other->getReference(), $page->text());
    }

    public function testOrderDetailShowsItsLinesAndTotal(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 2);

        $this->client->loginUser($customer);
        $page = $this->client->request('GET', '/fr/profile/orders/'.$order->getReference());

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('AMD Ryzen 7 7800X3D', $page->text());
        self::assertStringContainsString('124,90', $page->text());
        // Le pays est un code ISO converti par le filtre country, à traduire ensuite
        self::assertStringContainsString('France', $page->filter('main')->text());
    }

    public function testOrderDetailNamesTheCarrierPaidFor(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 2)->setCarrierNameSnapshot('Chronopost');
        $this->entityManager()->flush();

        $this->client->loginUser($customer);
        $page = $this->client->request('GET', '/fr/profile/orders/'.$order->getReference())->filter('main')->text();

        self::assertStringContainsString('Chronopost, 4,90', str_replace(["\u{a0}", "\u{202f}"], ' ', $page));
    }

    public function testOrderDetailShowsItsTotalsIncludingTax(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 2);

        $this->client->loginUser($customer);
        $page = $this->client->request('GET', '/fr/profile/orders/'.$order->getReference())->filter('main')->text();

        // 124,90 € TTC dont 4,90 € de port : 120,00 € de produits TTC, dont 20,00 € de TVA
        self::assertStringContainsString('Sous-total TTC', $page);
        self::assertStringContainsString('120,00', $page);
        self::assertStringContainsString('Dont TVA', $page);
        self::assertStringContainsString('20,00', $page);
        self::assertDoesNotMatchRegularExpression('/\bHT\b/', $page);
    }

    public function testOrderOfAnotherCustomerIsNotFound(): void
    {
        $other = $this->orderWithLine($this->createUser('autre'), quantity: 1);

        $this->client->loginUser($this->createUser());
        $this->client->request('GET', '/fr/profile/orders/'.$other->getReference());

        self::assertResponseStatusCodeSame(404);
    }

    public function testCustomerDownloadsTheInvoiceOfAPaidOrder(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 1);

        $this->client->loginUser($customer);
        $this->client->request('GET', '/fr/profile/orders/'.$order->getReference().'/invoice');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringContainsString('filename=facture-FAC-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testUnpaidOrderHasNoInvoice(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 1)->setStatus(OrderStatus::PENDING);
        $this->entityManager()->flush();

        $this->client->loginUser($customer);
        $this->client->request('GET', '/fr/profile/orders/'.$order->getReference().'/invoice');

        self::assertResponseStatusCodeSame(404);
    }

    public function testVisitorIsAskedToLogIn(): void
    {
        $this->client->request('GET', '/fr/profile/orders');

        self::assertResponseRedirects();
        self::assertStringContainsString('/connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testShippedOrderShowsItsCarrierAndTrackingNumber(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 1)->setStatus(OrderStatus::SHIPPED);
        $carrier = (new Carrier())->setName('Colissimo test')->setDescription('48 h')->setPrice('4.90');
        $this->entityManager()->persist($carrier);
        $order->addShipment((new Shipment())
            ->setCarrier($carrier)
            ->setTrackingNumber('6A123456789FR')
            ->setExpeditionDate(new \DateTimeImmutable('2026-12-15 10:00:00'))
            ->setStatus(ShipmentStatus::IN_TRANSIT));
        $this->entityManager()->flush();
        $this->client->loginUser($customer);

        $page = $this->client->request('GET', '/fr/profile/orders/'.$order->getReference());

        // L'étape atteinte porte le libellé du statut, comme le badge
        self::assertSelectorTextContains('main ol[aria-label] [aria-current="step"]', 'Expédié');
        $text = $page->filter('main')->text();
        self::assertStringContainsString('6A123456789FR', $text);
        self::assertStringContainsString('Colissimo test', $text);
        self::assertStringContainsString('15/12/2026', $text);
    }

    public function testOrderBeingPreparedShowsTheStepInPreparation(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 1)->setStatus(OrderStatus::PROCESSING);
        $this->entityManager()->flush();
        $this->client->loginUser($customer);

        $this->client->request('GET', '/fr/profile/orders/'.$order->getReference());

        // Même mot que l'action Passer en préparation de l'administration
        self::assertSelectorTextSame('main ol[aria-label] [aria-current="step"]', 'En préparation');
    }

    public function testWithdrawnOrderShowsTheDateOfTheWithdrawal(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 1)
            ->setStatus(OrderStatus::WITHDRAWAL_REQUESTED)
            ->setWithdrawalRequestedAt(new \DateTimeImmutable('2026-12-16 15:42:00'));
        $this->entityManager()->flush();
        $this->client->loginUser($customer);

        $page = $this->client->request('GET', '/fr/profile/orders/'.$order->getReference());

        self::assertStringContainsString('16/12/2026', $page->filter('main')->text());
        // Plus d'étapes de suivi : la commande attend son remboursement
        self::assertSelectorNotExists('main ol[aria-label]');
    }

    public function testWithdrawalDateIsWrittenInEnglishOnTheEnglishPage(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 1)
            ->setStatus(OrderStatus::WITHDRAWAL_REQUESTED)
            ->setWithdrawalRequestedAt(new \DateTimeImmutable('2026-12-16 15:42:00'));
        $this->entityManager()->flush();
        $this->client->loginUser($customer);

        $page = $this->client->request('GET', '/en/profile/orders/'.$order->getReference());

        self::assertStringContainsString('Declared on 16/12/2026 at 15:42', $page->filter('main')->text());
    }

    public function testRefundedOrderOffersItsCreditNote(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 1)->setStripePaymentIntentId('pi_test_'.bin2hex(random_bytes(6)));
        $this->entityManager()->flush();
        $refunds = static::getContainer()->get(OrderRefund::class);
        self::assertInstanceOf(OrderRefund::class, $refunds);
        $refunds->refund($order);
        $this->client->loginUser($customer);

        $page = $this->client->request('GET', '/fr/profile/orders/'.$order->getReference());
        $link = $page->filter(\sprintf('main a[href$="/fr/profile/orders/%s/credit-note"]', $order->getReference()));
        self::assertCount(1, $link);
        $this->client->request('GET', '/fr/profile/orders/'.$order->getReference().'/credit-note');

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/pdf');
    }

    public function testCreditNoteOfAnotherCustomerIsNotFound(): void
    {
        $order = $this->orderWithLine($this->createUser(), quantity: 1)->setStripePaymentIntentId('pi_test_'.bin2hex(random_bytes(6)));
        $this->entityManager()->flush();
        $refunds = static::getContainer()->get(OrderRefund::class);
        self::assertInstanceOf(OrderRefund::class, $refunds);
        $refunds->refund($order);
        $this->client->loginUser($this->createUser('voisin'));

        $this->client->request('GET', '/fr/profile/orders/'.$order->getReference().'/credit-note');

        self::assertResponseStatusCodeSame(404);
    }

    public function testCancelledOrderShowsNoProgress(): void
    {
        $customer = $this->createUser();
        $order = $this->orderWithLine($customer, quantity: 1)->setStatus(OrderStatus::CANCELLED);
        $this->entityManager()->flush();
        $this->client->loginUser($customer);

        $this->client->request('GET', '/fr/profile/orders/'.$order->getReference());

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('main ol[aria-label]');
    }

    /** Commande confirmée de 124,90 € TTC, port compris. */
    private function orderWithLine(User $customer, int $quantity): Order
    {
        $order = $this->withAddresses($this->createOrder($customer)->setStatus(OrderStatus::CONFIRMED));
        $order->addOrderLine((new OrderLine())
            ->setProductId('produit-test')
            ->setProductName('AMD Ryzen 7 7800X3D')
            ->setProductSlug('amd-ryzen-7-7800x3d')
            ->setQuantity($quantity)
            ->setUnitPrice('50.00')
            ->setTaxRate('0.2')
            ->setLineTotal('120.00'));
        $this->entityManager()->flush();

        return $order;
    }
}
