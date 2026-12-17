<?php

declare(strict_types=1);

namespace App\Tests\Service\Invoice;

use App\Entity\CreditNote;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Service\Invoice\CreditNoteGenerator;
use App\Service\Invoice\InvoiceGenerator;
use App\Service\Invoice\PdfRenderer;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * Une facture émise ne se modifie pas : un remboursement produit un avoir, numéroté sans rupture dans sa propre suite
 * (AV-2026-000001), qui crédite la facture de la commande pour le montant remboursé.
 */
final class CreditNoteGeneratorTest extends KernelTestCase
{
    use CreatesShopEntities;

    public function testCreditNotesOfTheYearAreNumberedWithoutGaps(): void
    {
        $first = $this->generator()->forOrder($this->paidOrder());
        $second = $this->generator()->forOrder($this->paidOrder());

        self::assertMatchesRegularExpression(\sprintf('/^AV-%s-\d{6}$/', date('Y')), (string) $first->getReference());
        self::assertSame($this->number($first) + 1, $this->number($second));
    }

    public function testAnOrderGetsASingleCreditNote(): void
    {
        $order = $this->paidOrder();

        self::assertSame($this->generator()->forOrder($order), $this->generator()->forOrder($order));
    }

    public function testCreditNoteCreditsTheInvoiceOfTheOrderForItsTotal(): void
    {
        $order = $this->paidOrder();

        $creditNote = $this->generator()->forOrder($order);

        self::assertNotNull($order->getInvoice());
        self::assertSame($order->getInvoice(), $creditNote->getInvoice());
        self::assertSame($order, $creditNote->getOrder());
        self::assertSame('124.90', $creditNote->getAmount());
        $path = $this->generator()->absolutePath($creditNote);
        self::assertFileExists($path);
        self::assertSame('%PDF', file_get_contents($path, length: 4));
    }

    public function testCreditNoteNamesTheCreditedInvoice(): void
    {
        $order = $this->paidOrder();
        $creditNote = $this->generator()->forOrder($order);

        $crawler = new Crawler($this->generator()->html($creditNote, $order));

        self::assertSame('Avoir', $crawler->filter('h1')->text());
        self::assertStringContainsString((string) $creditNote->getReference(), $crawler->text());
        self::assertStringContainsString('Avoir sur la facture '.$order->getInvoice()?->getReference(), $crawler->text());
    }

    private function paidOrder(): Order
    {
        $order = $this->withAddresses($this->createOrder($this->createUser())->setStatus(OrderStatus::CONFIRMED));
        $order->addOrderLine((new OrderLine())
            ->setProductId('produit-test')
            ->setProductName('AMD Ryzen 7 7800X3D')
            ->setProductSlug('amd-ryzen-7-7800x3d')
            ->setQuantity(1)
            ->setUnitPrice('100.00')
            ->setTaxRate('0.2')
            ->setLineTotal('120.00'));
        $this->entityManager()->flush();

        return $order;
    }

    private function number(CreditNote $creditNote): int
    {
        return (int) substr((string) $creditNote->getReference(), -6);
    }

    /** Construit à la main : tant qu'aucun écran ne s'en sert, le conteneur de test ne garde pas ce service. */
    private function generator(): CreditNoteGenerator
    {
        $container = static::getContainer();
        $invoiceGenerator = $container->get(InvoiceGenerator::class);
        $twig = $container->get('twig');
        $seller = $container->getParameter('app.invoice_seller');
        self::assertInstanceOf(InvoiceGenerator::class, $invoiceGenerator);
        self::assertInstanceOf(Environment::class, $twig);
        self::assertIsArray($seller);

        return new CreditNoteGenerator(
            $this->entityManager(),
            $twig,
            new Filesystem(),
            $invoiceGenerator,
            new PdfRenderer(),
            $container->getParameter('kernel.project_dir').'/var/invoices/test',
        );
    }
}
