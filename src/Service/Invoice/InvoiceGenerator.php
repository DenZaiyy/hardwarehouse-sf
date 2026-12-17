<?php

declare(strict_types=1);

namespace App\Service\Invoice;

use App\Entity\Invoice;
use App\Entity\Order;
use App\Service\Pricing\PriceCalculator;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * Facture d'une commande payée : numéro FAC-AAAA-NNNNNN sans rupture, PDF conservé hors de public/.
 */
final readonly class InvoiceGenerator
{
    // Heure de Paris : la date et l'année de l'facture, donc son numéro, sont celles du client
    private const string TIMEZONE = 'Europe/Paris';

    /**
     * @param array{name: string, address: string, siret: string, vat_number: string, notice: string} $seller
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Environment $twig,
        private Filesystem $filesystem,
        private PriceCalculator $priceCalculator,
        private PdfRenderer $pdfRenderer,
        #[Autowire('%kernel.project_dir%/var/invoices/%kernel.environment%')]
        private string $directory,
        #[Autowire(param: 'app.invoice_seller')]
        private array $seller,
        private ClockInterface $clock,
    ) {
    }

    /** Une seule facture par commande : un second appel renvoie la première. */
    public function forOrder(Order $order): Invoice
    {
        $existing = $order->getInvoice();
        if (null !== $existing) {
            return $existing;
        }

        return $this->entityManager->wrapInTransaction(function () use ($order): Invoice {
            $issuedAt = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE));
            $year = (int) $issuedAt->format('Y');
            $reference = \sprintf('FAC-%d-%06d', $year, $this->nextNumber($year));

            $invoice = (new Invoice())
                ->setReference($reference)
                ->setFilePath(\sprintf('%d/%s.pdf', $year, $reference))
                ->setCreatedAt($issuedAt);
            $order->setInvoice($invoice);
            $this->entityManager->persist($invoice);

            // Écrit avant la validation : si l'écriture échoue, le numéro n'est pas consommé
            $pdf = $this->pdfRenderer->render($this->html($invoice, $order));
            $this->filesystem->dumpFile($this->absolutePath($invoice), $pdf);

            return $invoice;
        });
    }

    public function absolutePath(Invoice $invoice): string
    {
        return $this->directory.'/'.$invoice->getFilePath();
    }

    private function nextNumber(int $year): int
    {
        $number = $this->entityManager->getConnection()->fetchOne(
            'INSERT INTO invoice_counter (year, last_number) VALUES (:year, 1)
             ON CONFLICT (year) DO UPDATE SET last_number = invoice_counter.last_number + 1
             RETURNING last_number',
            ['year' => $year],
        );

        if (!is_numeric($number)) {
            throw new \UnexpectedValueException(\sprintf('The invoice counter of %d returned no number.', $year));
        }

        return (int) $number;
    }

    /**
     * Le port est une ligne de la vente, imposée comme elle (2° du I de l'article 267 du CGI, B108). La TVA de la
     * facture est l'écart entre le TTC encaissé et le HT des lignes : juste aussi pour une commande enregistrée avant
     * la correction, dont la TVA ne comptait que les produits.
     */
    public function html(Invoice $invoice, Order $order): string
    {
        return $this->twig->render('invoice/invoice.html.twig', ['invoice' => $invoice, ...$this->documentVariables($order)]);
    }

    /**
     * Vendeur et montants d'une pièce comptable de la commande, partagés par la facture et l'avoir (CreditNoteGenerator).
     *
     * @return array{order: Order, seller: array<string, string>, shipping_excluding_tax: string, total_excluding_tax: string, vat: string}
     */
    public function documentVariables(Order $order): array
    {
        $shipping = $this->priceCalculator->splitIncludingTax(self::cents($order->getShippingAmount()));
        $totalExcludingTax = self::cents($order->getSubtotal()) + $shipping['excluding_tax'];

        return [
            'order' => $order,
            'seller' => $this->seller,
            'shipping_excluding_tax' => PriceCalculator::toDecimal($shipping['excluding_tax']),
            'total_excluding_tax' => PriceCalculator::toDecimal($totalExcludingTax),
            'vat' => PriceCalculator::toDecimal(self::cents($order->getTotalAmount()) - $totalExcludingTax),
        ];
    }

    private static function cents(?string $amount): int
    {
        return (int) round((float) $amount * 100);
    }
}
