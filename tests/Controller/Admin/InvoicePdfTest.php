<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Invoice;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Service\Invoice\InvoiceGenerator;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le back-office ouvre dans un nouvel onglet le PDF qu'InvoiceGenerator a enregistré au paiement, sans le régénérer :
 * la facture fait foi telle qu'elle a été émise.
 */
final class InvoicePdfTest extends WebTestCase
{
    use CreatesShopEntities;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testAdministratorOpensTheInvoicePdfInTheBrowser(): void
    {
        $invoice = $this->invoice();
        $this->logIn(['ROLE_ADMIN']);

        $this->client->request('GET', $this->pdfUrl($invoice));

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        $disposition = (string) $this->client->getResponse()->headers->get('Content-Disposition');
        self::assertStringStartsWith('inline;', $disposition);
        self::assertStringContainsString('facture-'.$invoice->getReference().'.pdf', $disposition);
    }

    public function testCustomerCannotOpenAnInvoiceFromTheBackOffice(): void
    {
        $invoice = $this->invoice();
        $this->logIn([]);

        $this->client->request('GET', $this->pdfUrl($invoice));

        self::assertResponseStatusCodeSame(403);
    }

    public function testMissingFileAnswersNotFound(): void
    {
        $invoice = $this->invoice();
        unlink(static::getContainer()->get(InvoiceGenerator::class)->absolutePath($invoice));
        $this->logIn(['ROLE_ADMIN']);

        $this->client->request('GET', $this->pdfUrl($invoice));

        self::assertResponseStatusCodeSame(404);
    }

    public function testInvoiceListAndDetailLinkToThePdfInANewTab(): void
    {
        $invoice = $this->invoice();
        $this->logIn(['ROLE_ADMIN']);
        $link = \sprintf('a[href$="%s"][target="_blank"]', $this->pdfUrl($invoice));

        $this->client->request('GET', '/fr/admin/invoice');
        self::assertSelectorExists($link);

        $this->client->request('GET', \sprintf('/fr/admin/invoice/%d', $invoice->getId()));
        self::assertSelectorExists($link);
    }

    public function testOrderDetailLinksToItsInvoiceOnlyOnceInvoiced(): void
    {
        $invoiced = $this->invoicedOrder();
        $unpaid = $this->withAddresses($this->createOrder(null));
        $this->logIn(['ROLE_ADMIN']);

        $this->client->request('GET', \sprintf('/fr/admin/order/%d', $invoiced->getId()));
        self::assertSelectorExists(\sprintf('a[href$="%s"][target="_blank"]', $this->pdfUrl($this->invoiceOf($invoiced))));

        $this->client->request('GET', \sprintf('/fr/admin/order/%d', $unpaid->getId()));
        self::assertSelectorNotExists('a[href$="/pdf"]');
    }

    private function pdfUrl(Invoice $invoice): string
    {
        return \sprintf('/fr/admin/invoice/%d/pdf', $invoice->getId());
    }

    private function invoice(): Invoice
    {
        return $this->invoiceOf($this->invoicedOrder());
    }

    private function invoiceOf(Order $order): Invoice
    {
        $invoice = $order->getInvoice();
        self::assertNotNull($invoice);

        return $invoice;
    }

    /** Commande payée, facturée comme au paiement : InvoiceGenerator enregistre son PDF */
    private function invoicedOrder(): Order
    {
        $order = $this->withAddresses($this->createOrder($this->createUser())->setStatus(OrderStatus::CONFIRMED));
        $order->addOrderLine((new OrderLine())
            ->setProductId('produit-test')
            ->setProductName('AMD Ryzen 7 7800X3D')
            ->setProductSlug('amd-ryzen-7-7800x3d')
            ->setQuantity(1)
            ->setUnitPrice('50.00')
            ->setTaxRate('0.2')
            ->setLineTotal('120.00'));
        $this->entityManager()->flush();
        static::getContainer()->get(InvoiceGenerator::class)->forOrder($order);

        return $order;
    }

    /** @param list<string> $roles */
    private function logIn(array $roles): void
    {
        $this->client->loginUser($this->createUser([] === $roles ? 'client' : 'admin')->setRoles($roles));
        $this->entityManager()->flush();
    }
}
