<?php

declare(strict_types=1);

namespace App\Tests\Service\Order;

use App\Entity\Carrier;
use App\Entity\Order;
use App\Entity\Shipment;
use App\Enum\OrderStatus;
use App\Enum\ShipmentStatus;
use App\Service\Order\OrderWithdrawal;
use App\Service\Order\WithdrawalClosedException;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Rétractation en ligne (article L221-21) : la déclaration est enregistrée avec sa date, puis le client reçoit aussitôt
 * un accusé de réception et l'administrateur une alerte. Hors délai, rien ne change.
 */
final class OrderWithdrawalTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CreatesShopEntities;

    public function testWithdrawalIsRecordedAndAcknowledged(): void
    {
        self::mockTime('2026-12-16 14:42:00');
        $order = $this->deliveredOrder('2026-12-10 10:00:00');

        $this->withdrawals()->withdraw($order);

        $this->entityManager()->refresh($order);
        self::assertSame(OrderStatus::WITHDRAWAL_REQUESTED, $order->getStatus());
        self::assertSame('2026-12-16 15:42', $order->getWithdrawalRequestedAt()?->format('Y-m-d H:i'));

        // L'accusé de réception au client, puis l'alerte à l'administrateur
        self::assertEmailCount(2);
        $acknowledgment = self::getMailerMessage(0);
        self::assertNotNull($acknowledgment);
        self::assertEmailSubjectContains($acknowledgment, \sprintf('Votre rétractation pour la commande %s', $order->getReference()));
        self::assertEmailHtmlBodyContains($acknowledgment, '16/12/2026 à 15:42');
        self::assertEmailAddressContains($acknowledgment, 'To', (string) $order->getCustomerEmail());
    }

    public function testClosedWithdrawalChangesNothing(): void
    {
        self::mockTime('2026-12-16 14:42:00');
        $order = $this->deliveredOrder('2026-11-02 10:00:00');

        try {
            $this->withdrawals()->withdraw($order);
            self::fail('Une rétractation hors délai doit être refusée.');
        } catch (WithdrawalClosedException) {
        }

        $this->entityManager()->refresh($order);
        self::assertSame(OrderStatus::DELIVERED, $order->getStatus());
        self::assertNull($order->getWithdrawalRequestedAt());
        self::assertEmailCount(0);
    }

    public function testSecondWithdrawalIsRefused(): void
    {
        self::mockTime('2026-12-16 14:42:00');
        $order = $this->deliveredOrder('2026-12-10 10:00:00');
        $this->withdrawals()->withdraw($order);

        $this->expectException(WithdrawalClosedException::class);
        $this->withdrawals()->withdraw($order);
    }

    public function testAcknowledgmentRepeatsTheDeclaration(): void
    {
        self::mockTime('2026-12-16 14:42:00');
        $order = $this->withAddresses($this->deliveredOrder('2026-12-10 10:00:00'));

        $this->withdrawals()->withdraw($order);

        $acknowledgment = self::getMailerMessage(0);
        self::assertNotNull($acknowledgment);
        // Article 11 bis de la directive 2011/83 : l'accusé reprend le contenu de la déclaration, dont le nom
        self::assertEmailHtmlBodyContains($acknowledgment, 'Votre nom');
        self::assertEmailHtmlBodyContains($acknowledgment, 'Jean Dupont');
        // Article L221-24 : le remboursement peut attendre la récupération des produits
        self::assertEmailHtmlBodyContains($acknowledgment, 'preuve de leur expédition');
    }

    public function testUnsentAcknowledgmentIsReported(): void
    {
        self::mockTime('2026-12-16 14:42:00');
        $order = $this->deliveredOrder('2026-12-10 10:00:00')->setCustomerEmail(null);
        $this->entityManager()->flush();

        $acknowledged = $this->withdrawals()->withdraw($order);

        self::assertFalse($acknowledged);
        // Seule l'alerte part, et elle le dit à l'administrateur
        self::assertEmailCount(1);
        $alert = self::getMailerMessage(0);
        self::assertNotNull($alert);
        self::assertEmailHtmlBodyContains($alert, 'pas pu être envoyé au client');
    }

    private function deliveredOrder(string $deliveredAt): Order
    {
        $order = $this->createOrder($this->createUser())
            ->setStatus(OrderStatus::DELIVERED)
            ->setCustomerEmail(\sprintf('client-%s@example.com', bin2hex(random_bytes(3))));
        $carrier = (new Carrier())->setName('Transporteur '.bin2hex(random_bytes(3)))->setDescription('48 h')->setPrice('4.90');
        $this->entityManager()->persist($carrier);
        $order->addShipment((new Shipment())
            ->setCarrier($carrier)
            ->setTrackingNumber('6A123456789FR')
            ->setExpeditionDate(new \DateTimeImmutable('2026-11-01 10:00:00'))
            ->setDeliveryDate(new \DateTimeImmutable($deliveredAt))
            ->setStatus(ShipmentStatus::DELIVERED));
        $this->entityManager()->flush();

        return $order;
    }

    private function withdrawals(): OrderWithdrawal
    {
        $withdrawals = static::getContainer()->get(OrderWithdrawal::class);
        self::assertInstanceOf(OrderWithdrawal::class, $withdrawals);

        return $withdrawals;
    }
}
