<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Service\Invoice\InvoiceGenerator;
use App\Tests\Support\CreatesShopEntities;
use App\Tests\Support\FakeRefundGateway;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Remboursement depuis la fiche d'une commande : proposé pour une commande payée pas encore partie et pour une
 * rétractation, il produit un avoir dont le PDF s'ouvre depuis la fiche et depuis l'écran des avoirs.
 */
final class OrderRefundPagesTest extends WebTestCase
{
    use CreatesShopEntities;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    #[Before]
    #[After]
    public function forgetRefunds(): void
    {
        FakeRefundGateway::reset();
    }

    public function testRefundIsOfferedOnlyBeforeShippingOrAfterAWithdrawal(): void
    {
        $this->logInAsAdministrator();

        foreach ([[OrderStatus::CONFIRMED, 1], [OrderStatus::WITHDRAWAL_REQUESTED, 1], [OrderStatus::SHIPPED, 0]] as [$status, $links]) {
            $order = $this->order($status);
            $page = $this->client->request('GET', $this->url($order));

            self::assertCount($links, $page->filter(\sprintf('a[href$="%s"]', $this->url($order, 'refund'))), $status->value);
        }
    }

    public function testAdministratorRefundsAnOrder(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $this->logInAsAdministrator();
        $this->client->request('GET', $this->url($order, 'refund'));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '124,90');

        $this->client->submitForm('Rembourser la commande');

        self::assertResponseRedirects();
        self::assertCount(1, FakeRefundGateway::$refunds);
        $refunded = $this->reload($order);
        self::assertSame(OrderStatus::REFUNDED, $refunded->getStatus());
        self::assertNotNull($refunded->getCreditNote());
    }

    public function testRefundPageSaysTheRefundIsFinal(): void
    {
        $order = $this->order(OrderStatus::WITHDRAWAL_REQUESTED);
        $this->logInAsAdministrator();

        $page = $this->client->request('GET', $this->url($order, 'refund'));

        self::assertStringContainsString('Cette action est définitive.', $page->filter('body')->text());
        // Le transporteur payé sert aux étapes de suivi, pas au remboursement
        self::assertStringNotContainsString('Transporteur payé', $page->filter('body')->text());
    }

    public function testRefundPageShowsTheCreditedInvoice(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $invoices = static::getContainer()->get(InvoiceGenerator::class);
        self::assertInstanceOf(InvoiceGenerator::class, $invoices);
        $invoice = $invoices->forOrder($order);
        $this->logInAsAdministrator();

        $page = $this->client->request('GET', $this->url($order, 'refund'));

        self::assertStringContainsString((string) $invoice->getReference(), $page->filter('body')->text());
    }

    public function testStripeRefusalChangesNothing(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $this->logInAsAdministrator();
        $this->client->request('GET', $this->url($order, 'refund'));
        FakeRefundGateway::refuseNext('No such payment_intent');

        $this->client->submitForm('Rembourser la commande');

        self::assertResponseRedirects();
        self::assertSame(OrderStatus::CONFIRMED, $this->reload($order)->getStatus());
    }

    public function testCreditNotePdfOpensFromTheOrderAndTheCreditNotesScreen(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $this->logInAsAdministrator();
        $this->client->request('GET', $this->url($order, 'refund'));
        $this->client->submitForm('Rembourser la commande');
        $creditNote = $this->reload($order)->getCreditNote();
        self::assertNotNull($creditNote);
        $pdf = \sprintf('/fr/admin/credit-note/%d/pdf', $creditNote->getId());

        $page = $this->client->request('GET', $this->url($order));
        self::assertCount(1, $page->filter(\sprintf('a[href$="%s"]', $pdf)));
        $this->client->request('GET', $pdf);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('content-type', 'application/pdf');
    }

    public function testCreditNotesScreenIsReadOnly(): void
    {
        $this->logInAsAdministrator();

        $this->client->request('GET', '/fr/admin/credit-note');
        self::assertResponseIsSuccessful();
        self::assertPageTitleContains('Avoirs');
        $this->client->request('GET', '/fr/admin/credit-note/new');

        self::assertResponseStatusCodeSame(403);
    }

    private function order(OrderStatus $status): Order
    {
        $order = $this->withAddresses($this->createOrder($this->createUser())
            ->setStatus($status)
            ->setStripePaymentIntentId('pi_test_'.bin2hex(random_bytes(6)))
            ->setCustomerEmail(\sprintf('client-%s@example.com', bin2hex(random_bytes(3)))));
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

    private function logInAsAdministrator(): void
    {
        $this->client->loginUser($this->createUser('admin')->setRoles(['ROLE_ADMIN']));
        $this->entityManager()->flush();
    }

    private function url(Order $order, ?string $action = null): string
    {
        return \sprintf('/fr/admin/order/%d', $order->getId()).(null === $action ? '' : '/'.$action);
    }

    private function reload(Order $order): Order
    {
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(Order::class, $order->getId());
        self::assertInstanceOf(Order::class, $reloaded);

        return $reloaded;
    }
}
