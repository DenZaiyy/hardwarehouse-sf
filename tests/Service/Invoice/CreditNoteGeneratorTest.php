<?php

declare(strict_types=1);

namespace App\Tests\Service\Invoice;

use App\Entity\CreditNote;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Service\Invoice\CreditNoteGenerator;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Une facture émise ne se modifie pas : un remboursement produit un avoir, numéroté sans rupture dans sa propre suite
 * (AV-2026-000001), qui crédite la facture de la commande pour le montant remboursé.
 */
final class CreditNoteGeneratorTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CreatesShopEntities;

    public function testCreditNotesOfTheYearAreNumberedWithoutGaps(): void
    {
        $first = $this->generator()->forOrder($this->paidOrder());
        $second = $this->generator()->forOrder($this->paidOrder());

        self::assertMatchesRegularExpression(\sprintf('/^AV-%s-\d{6}$/', date('Y')), (string) $first->getReference());
        self::assertSame($this->number($first) + 1, $this->number($second));
    }

    public function testCreditNoteIssuedJustAfterMidnightInParisTakesTheParisDate(): void
    {
        // 23 h 30 à Greenwich le 31 décembre : 0 h 30 le 1er janvier à Paris, numéro et date de la nouvelle année
        self::mockTime('2031-12-31 23:30:00 UTC');

        $creditNote = $this->generator()->forOrder($this->paidOrder());

        self::assertStringStartsWith('AV-2032-', (string) $creditNote->getReference());
        self::assertSame('2032-01-01 00:30', $creditNote->getCreatedAt()?->format('Y-m-d H:i'));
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
        $generator = static::getContainer()->get(CreditNoteGenerator::class);
        self::assertInstanceOf(CreditNoteGenerator::class, $generator);

        return $generator;
    }
}
