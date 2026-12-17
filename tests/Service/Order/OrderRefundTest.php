<?php

declare(strict_types=1);

namespace App\Tests\Service\Order;

use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Message\RecordOrderStockReturn;
use App\Service\Order\OrderRefund;
use App\Service\Order\RefundNotOfferedException;
use App\Service\Order\RefundNotRecordedException;
use App\Service\Payment\RefundFailedException;
use App\Tests\Support\CreatesShopEntities;
use App\Tests\Support\FakeRefundGateway;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Remboursement depuis l'administration : Stripe d'abord, puis, sous verrou, le statut Remboursé, l'avoir, le retour du
 * stock et l'e-mail. Un refus de Stripe ne laisse aucune trace, et une commande ne se rembourse qu'une fois.
 */
final class OrderRefundTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CreatesShopEntities;

    #[Before]
    #[After]
    public function forgetRefunds(): void
    {
        FakeRefundGateway::reset();
    }

    public function testRefundsAPaidOrderWithItsCreditNoteStockReturnAndEmail(): void
    {
        $order = $this->paidOrder(OrderStatus::CONFIRMED);

        $creditNote = $this->refunds()->refund($order);

        $refunded = $this->reload($order);
        self::assertSame(OrderStatus::REFUNDED, $refunded->getStatus());
        self::assertNotNull($refunded->getRefundedAt());
        self::assertSame('re_fake_1', $refunded->getStripeRefundId());
        self::assertSame($creditNote->getId(), $refunded->getCreditNote()?->getId());
        self::assertSame([[$order->getStripePaymentIntentId(), 'refund-'.$order->getReference()]], FakeRefundGateway::$refunds);
        self::assertEquals([new RecordOrderStockReturn((string) $order->getReference())], $this->sentMessages());

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailSubjectContains($email, \sprintf('Votre commande %s est remboursée', $order->getReference()));
        self::assertEmailHtmlBodyContains($email, (string) $creditNote->getReference());
        self::assertEmailAttachmentCount($email, 1);
    }

    public function testWithdrawnOrderIsRefunded(): void
    {
        $order = $this->paidOrder(OrderStatus::WITHDRAWAL_REQUESTED);

        $this->refunds()->refund($order);

        self::assertSame(OrderStatus::REFUNDED, $this->reload($order)->getStatus());
    }

    public function testStripeRefusalChangesNothing(): void
    {
        $order = $this->paidOrder(OrderStatus::CONFIRMED);
        FakeRefundGateway::refuseNext('No such payment_intent');

        try {
            $this->refunds()->refund($order);
            self::fail('Un remboursement refusé par Stripe ne doit rien enregistrer.');
        } catch (RefundFailedException) {
        }

        $unchanged = $this->reload($order);
        self::assertSame(OrderStatus::CONFIRMED, $unchanged->getStatus());
        self::assertNull($unchanged->getCreditNote());
        self::assertSame([], $this->sentMessages());
        self::assertEmailCount(0);
    }

    public function testOrderIsRefundedOnlyOnce(): void
    {
        $order = $this->paidOrder(OrderStatus::CONFIRMED);
        $this->refunds()->refund($order);

        try {
            $this->refunds()->refund($order);
            self::fail('Une commande remboursée ne se rembourse plus.');
        } catch (RefundNotOfferedException) {
        }

        self::assertCount(1, FakeRefundGateway::$refunds);
    }

    public function testShippedOrderIsNotOfferedARefund(): void
    {
        $order = $this->paidOrder(OrderStatus::SHIPPED);

        self::assertFalse($this->refunds()->isOfferedFor($order));
        $this->expectException(RefundNotOfferedException::class);
        $this->refunds()->refund($order);
    }

    public function testRefundNotRecordedKeepsTheStripeIdentifier(): void
    {
        // Une année sans avoir : un dossier occupe déjà le chemin du PDF du premier avoir, qui ne peut pas s'écrire
        self::mockTime('2031-06-15 10:00:00');
        $blocked = static::getContainer()->getParameter('kernel.project_dir').'/var/invoices/test/2031/AV-2031-000001.pdf';
        $filesystem = new Filesystem();
        $filesystem->mkdir($blocked);
        $order = $this->paidOrder(OrderStatus::CONFIRMED);

        try {
            $this->refunds()->refund($order);
            self::fail('Un enregistrement en échec après le remboursement Stripe doit le signaler.');
        } catch (RefundNotRecordedException $exception) {
            self::assertSame('re_fake_1', $exception->refundId);
        } finally {
            $filesystem->remove($blocked);
        }

        // Stripe a remboursé une fois, et l'administrateur reçoit l'identifiant du remboursement
        self::assertCount(1, FakeRefundGateway::$refunds);
        self::assertEmailCount(1);
        $alert = self::getMailerMessage(0);
        self::assertNotNull($alert);
        self::assertEmailHtmlBodyContains($alert, 're_fake_1');
    }

    private function paidOrder(OrderStatus $status): Order
    {
        $order = $this->createOrder($this->createUser())
            ->setStatus($status)
            ->setStripePaymentIntentId('pi_test_'.bin2hex(random_bytes(6)))
            ->setCustomerEmail(\sprintf('client-%s@example.com', bin2hex(random_bytes(3))));
        $order->addOrderLine((new OrderLine())
            ->setProductId('65f0c0ffee0000000000aa01')
            ->setProductName('AMD Ryzen 7 7800X3D')
            ->setProductSlug('amd-ryzen-7-7800x3d')
            ->setQuantity(1)
            ->setUnitPrice('100.00')
            ->setTaxRate('0.2')
            ->setLineTotal('120.00'));
        $this->entityManager()->flush();

        return $order;
    }

    private function refunds(): OrderRefund
    {
        $refunds = static::getContainer()->get(OrderRefund::class);
        self::assertInstanceOf(OrderRefund::class, $refunds);

        return $refunds;
    }

    /** @return list<object> */
    private function sentMessages(): array
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return array_values(array_map(static fn ($envelope): object => $envelope->getMessage(), $transport->getSent()));
    }

    private function reload(Order $order): Order
    {
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(Order::class, $order->getId());
        self::assertInstanceOf(Order::class, $reloaded);

        return $reloaded;
    }
}
