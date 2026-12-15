<?php

declare(strict_types=1);

namespace App\Tests\Service\Order;

use App\Entity\Carrier;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Enum\ShipmentStatus;
use App\Service\MailerService;
use App\Service\Order\OrderFulfillment;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Préparation, expédition et livraison d'une commande payée : chaque étape enregistre son état avant de prévenir le
 * client, et une étape refusée ne laisse aucune trace.
 */
final class OrderFulfillmentTest extends KernelTestCase
{
    use CreatesShopEntities;

    /** 23 h 30 en UTC, soit 0 h 30 le lendemain à Paris : la base enregistre l'heure de Paris, comme TimestampTrait. */
    private const string NOW_UTC = '2026-12-15 23:30:00';

    private const string PARIS_WALL_TIME = '2026-12-16 00:30';

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testPrepareMovesAPaidOrderToPreparationWithoutEmail(): void
    {
        $order = $this->paidOrder(OrderStatus::CONFIRMED);

        $this->fulfillment()->prepare($order);

        $this->entityManager()->refresh($order);
        self::assertSame(OrderStatus::PROCESSING, $order->getStatus());
        self::assertEmailCount(0);
    }

    public function testShipRecordsTheShipmentAndEmailsTheTrackingNumber(): void
    {
        $order = $this->paidOrder(OrderStatus::PROCESSING);
        $carrier = $this->createCarrier();

        $shipment = $this->fulfillment()->ship($order, $carrier, '  6A123456789FR  ');

        $this->entityManager()->refresh($order);
        self::assertSame(OrderStatus::SHIPPED, $order->getStatus());
        self::assertNotNull($shipment->getId());
        self::assertSame('6A123456789FR', $shipment->getTrackingNumber());
        self::assertSame($carrier, $shipment->getCarrier());
        self::assertSame(ShipmentStatus::IN_TRANSIT, $shipment->getStatus());
        self::assertSame(self::PARIS_WALL_TIME, $shipment->getExpeditionDate()?->format('Y-m-d H:i'));
        self::assertCount(1, $order->getShipment());

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailSubjectContains($email, \sprintf('Votre commande %s est expédiée', $order->getReference()));
        self::assertEmailHtmlBodyContains($email, '6A123456789FR');
        self::assertEmailHtmlBodyContains($email, (string) $carrier->getName());
        // 0 h 30 à Paris : l'e-mail donne la date du 16, comme la page de la commande
        self::assertEmailHtmlBodyContains($email, '16/12/2026');
    }

    public function testDeliverDatesTheShipmentAndInvitesToReview(): void
    {
        $order = $this->withLine($this->paidOrder(OrderStatus::PROCESSING));
        $shipment = $this->fulfillment()->ship($order, $this->createCarrier(), '6A123456789FR');

        $this->fulfillment()->deliver($order);

        $this->entityManager()->refresh($order);
        $this->entityManager()->refresh($shipment);
        self::assertSame(OrderStatus::DELIVERED, $order->getStatus());
        self::assertSame(ShipmentStatus::DELIVERED, $shipment->getStatus());
        self::assertSame(self::PARIS_WALL_TIME, $shipment->getDeliveryDate()?->format('Y-m-d H:i'));

        self::assertEmailCount(2);
        $email = self::getMailerMessage(1);
        self::assertNotNull($email);
        self::assertEmailSubjectContains($email, \sprintf('Votre commande %s est livrée', $order->getReference()));
        self::assertEmailHtmlBodyContains($email, 'Carte graphique test');
        self::assertEmailHtmlBodyContains($email, '/fr/produits/carte-graphique-test');
    }

    public function testRefusesToShipBeforePreparation(): void
    {
        $order = $this->paidOrder(OrderStatus::CONFIRMED);

        try {
            $this->fulfillment()->ship($order, $this->createCarrier(), '6A123456789FR');
            self::fail('Une commande non préparée ne doit pas partir.');
        } catch (NotEnabledTransitionException) {
        }

        $this->entityManager()->refresh($order);
        self::assertSame(OrderStatus::CONFIRMED, $order->getStatus());
        self::assertCount(0, $order->getShipment());
        self::assertEmailCount(0);
    }

    public function testRefusesABlankTrackingNumber(): void
    {
        $order = $this->paidOrder(OrderStatus::PROCESSING);

        try {
            $this->fulfillment()->ship($order, $this->createCarrier(), '   ');
            self::fail('Un numéro de suivi vide doit être refusé.');
        } catch (\InvalidArgumentException) {
        }

        self::assertSame(OrderStatus::PROCESSING, $order->getStatus());
        self::assertCount(0, $order->getShipment());
        self::assertEmailCount(0);
    }

    public function testShipsAnOrderWithoutCustomerEmailWithoutSending(): void
    {
        $order = $this->paidOrder(OrderStatus::PROCESSING)->setCustomerEmail(null);
        $this->entityManager()->flush();

        $this->fulfillment()->ship($order, $this->createCarrier(), '6A123456789FR');

        self::assertSame(OrderStatus::SHIPPED, $order->getStatus());
        self::assertEmailCount(0);
    }

    public function testDeliveredEmailOfAGuestOrderInvitesNoReview(): void
    {
        // Un avis exige un compte qui a acheté le produit (ProductReviewVoter) : l'invité n'a pas où le déposer
        $order = $this->withLine($this->createOrder(null)
            ->setStatus(OrderStatus::SHIPPED)
            ->setCustomerEmail(\sprintf('invite-%s@example.com', bin2hex(random_bytes(3)))));

        $this->fulfillment()->deliver($order);

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailHtmlBodyNotContains($email, 'Donner mon avis');
    }

    public function testShipRefusesAnOrderCancelledMeanwhile(): void
    {
        $order = $this->paidOrder(OrderStatus::PROCESSING);
        $carrier = $this->createCarrier();
        // Le webhook Stripe annule la commande (remboursement total) pendant que l'administration la tient en mémoire
        $this->entityManager()->getConnection()->executeStatement(
            'UPDATE "order" SET status = ? WHERE id = ?',
            [OrderStatus::CANCELLED->value, $order->getId()],
        );

        try {
            $this->fulfillment()->ship($order, $carrier, '6A123456789FR');
            self::fail('Une commande annulée entre-temps ne doit pas partir.');
        } catch (NotEnabledTransitionException) {
        }

        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(Order::class, $order->getId());
        self::assertInstanceOf(Order::class, $reloaded);
        self::assertSame(OrderStatus::CANCELLED, $reloaded->getStatus());
        self::assertCount(0, $reloaded->getShipment());
        self::assertEmailCount(0);
    }

    private function paidOrder(OrderStatus $status): Order
    {
        $order = $this->createOrder($this->createUser())
            ->setStatus($status)
            ->setCustomerEmail(\sprintf('client-%s@example.com', bin2hex(random_bytes(3))));
        $this->entityManager()->flush();

        return $order;
    }

    private function withLine(Order $order): Order
    {
        $line = (new OrderLine())
            ->setProductId('produit-test')
            ->setProductSlug('carte-graphique-test')
            ->setProductName('Carte graphique test')
            ->setQuantity(1)
            ->setUnitPrice('100.00')
            ->setTaxRate('0.2')
            ->setLineTotal('120.00');
        $order->addOrderLine($line);
        $this->entityManager()->persist($line);
        $this->entityManager()->flush();

        return $order;
    }

    private function createCarrier(): Carrier
    {
        $carrier = (new Carrier())->setName('Transporteur '.bin2hex(random_bytes(3)))->setDescription('Livré en 48 h')->setPrice('5.90');
        $this->entityManager()->persist($carrier);
        $this->entityManager()->flush();

        return $carrier;
    }

    /** Construit à la main, avec une horloge figée en UTC : les dates d'expédition et de livraison se vérifient exactement. */
    private function fulfillment(): OrderFulfillment
    {
        $container = self::getContainer();
        $workflow = $container->get('state_machine.order');
        $mailer = $container->get(MailerService::class);
        self::assertInstanceOf(WorkflowInterface::class, $workflow);
        self::assertInstanceOf(MailerService::class, $mailer);

        return new OrderFulfillment($workflow, $this->entityManager(), $mailer, new MockClock(self::NOW_UTC, 'UTC'));
    }
}
