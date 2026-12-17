<?php

declare(strict_types=1);

namespace App\Tests\Service\Invoice;

use App\Entity\Invoice;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Service\Invoice\InvoiceGenerator;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Une facture française porte un numéro unique, chronologique et sans rupture : la numérotation
 * repart chaque année (FAC-2026-000001) et un échec ne consomme pas de numéro.
 */
final class InvoiceGeneratorTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CreatesShopEntities;

    public function testInvoicesOfTheYearAreNumberedWithoutGaps(): void
    {
        $first = $this->generator()->forOrder($this->confirmedOrder());
        $second = $this->generator()->forOrder($this->confirmedOrder());

        self::assertMatchesRegularExpression(\sprintf('/^FAC-%s-\d{6}$/', date('Y')), (string) $first->getReference());
        self::assertSame($this->number($first) + 1, $this->number($second));
    }

    public function testInvoiceIssuedJustAfterMidnightInParisTakesTheParisDate(): void
    {
        // 23 h 30 à Greenwich le 31 décembre : 0 h 30 le 1er janvier à Paris, numéro et date de la nouvelle année
        self::mockTime('2031-12-31 23:30:00 UTC');

        $invoice = $this->generator()->forOrder($this->confirmedOrder());

        self::assertStringStartsWith('FAC-2032-', (string) $invoice->getReference());
        self::assertSame('2032-01-01 00:30', $invoice->getCreatedAt()?->format('Y-m-d H:i'));
    }

    public function testAnOrderGetsASingleInvoice(): void
    {
        $order = $this->confirmedOrder();

        self::assertSame($this->generator()->forOrder($order), $this->generator()->forOrder($order));
    }

    public function testInvoiceIsAPdfKeptOutOfThePublicDirectory(): void
    {
        $path = $this->generator()->absolutePath($this->generator()->forOrder($this->confirmedOrder()));

        self::assertFileExists($path);
        self::assertSame('%PDF', file_get_contents($path, length: 4));
        self::assertStringNotContainsString('/public/', $path);
    }

    public function testDeliveryIsInvoicedExcludingTaxWithItsVat(): void
    {
        $order = $this->confirmedOrder()->setCarrierNameSnapshot('Colissimo');
        $crawler = new Crawler($this->generator()->html($this->generator()->forOrder($order), $order));

        $lines = $crawler->filter('table.lines tbody tr')->each(static fn (Crawler $row): string => self::plain($row->text()));
        $totals = $crawler->filter('table.totals tr')->each(static fn (Crawler $row): string => self::plain($row->text()));

        // Le port (4,90 € TTC) est imposé comme la vente (article 267 du CGI) : 4,08 € HT et 0,82 € de TVA. La TVA de la
        // facture est l'écart entre le TTC et le HT : juste aussi pour une commande enregistrée avant la correction,
        // dont la TVA (20,00 € ici) ne comptait que les produits
        self::assertSame('Frais de livraison (Colissimo) 1 4,08 € 20 % 4,08 €', end($lines));
        self::assertSame(['Total HT 104,08 €', 'TVA 20 % 20,82 €', 'Total TTC 124,90 €'], $totals);
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace(["\u{202F}", "\u{A0}"], ' ', $text)));
    }

    private function confirmedOrder(): Order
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

    private function number(Invoice $invoice): int
    {
        return (int) substr((string) $invoice->getReference(), -6);
    }

    private function generator(): InvoiceGenerator
    {
        return static::getContainer()->get(InvoiceGenerator::class);
    }
}
