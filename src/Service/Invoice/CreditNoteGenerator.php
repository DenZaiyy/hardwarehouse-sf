<?php

declare(strict_types=1);

namespace App\Service\Invoice;

use App\Entity\CreditNote;
use App\Entity\Order;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * Avoir d'une commande remboursée : une facture émise ne se modifie pas, l'avoir la crédite du montant remboursé. Numéro
 * AV-AAAA-NNNNNN sans rupture, dans sa propre suite, PDF conservé à côté des factures.
 */
final readonly class CreditNoteGenerator
{
    // Heure de Paris : la date et l'année de l'avoir, donc son numéro, sont celles du client
    private const string TIMEZONE = 'Europe/Paris';

    public function __construct(
        private EntityManagerInterface $entityManager,
        private Environment $twig,
        private Filesystem $filesystem,
        private InvoiceGenerator $invoiceGenerator,
        private PdfRenderer $pdfRenderer,
        #[Autowire('%kernel.project_dir%/var/invoices/%kernel.environment%')]
        private string $directory,
        private ClockInterface $clock,
    ) {
    }

    /** Un seul avoir par commande : un second appel renvoie le premier. La facture est créée si elle manquait. */
    public function forOrder(Order $order): CreditNote
    {
        $existing = $order->getCreditNote();
        if (null !== $existing) {
            return $existing;
        }

        $invoice = $this->invoiceGenerator->forOrder($order);

        return $this->entityManager->wrapInTransaction(function () use ($order, $invoice): CreditNote {
            $issuedAt = $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE));
            $year = (int) $issuedAt->format('Y');
            $reference = \sprintf('AV-%d-%06d', $year, $this->nextNumber($year));

            $creditNote = (new CreditNote())
                ->setReference($reference)
                ->setFilePath(\sprintf('%d/%s.pdf', $year, $reference))
                ->setAmount((string) $order->getTotalAmount())
                ->setCreatedAt($issuedAt)
                ->setInvoice($invoice);
            $order->setCreditNote($creditNote);
            $this->entityManager->persist($creditNote);

            // Écrit avant la validation : si l'écriture échoue, le numéro n'est pas consommé
            $pdf = $this->pdfRenderer->render($this->html($creditNote, $order));
            $this->filesystem->dumpFile($this->absolutePath($creditNote), $pdf);

            return $creditNote;
        });
    }

    public function absolutePath(CreditNote $creditNote): string
    {
        return $this->directory.'/'.$creditNote->getFilePath();
    }

    public function html(CreditNote $creditNote, Order $order): string
    {
        return $this->twig->render('invoice/credit_note.html.twig', [
            'credit_note' => $creditNote,
            'invoice' => $creditNote->getInvoice(),
            ...$this->invoiceGenerator->documentVariables($order),
        ]);
    }

    private function nextNumber(int $year): int
    {
        $number = $this->entityManager->getConnection()->fetchOne(
            'INSERT INTO credit_note_counter (year, last_number) VALUES (:year, 1)
             ON CONFLICT (year) DO UPDATE SET last_number = credit_note_counter.last_number + 1
             RETURNING last_number',
            ['year' => $year],
        );

        if (!is_numeric($number)) {
            throw new \UnexpectedValueException(\sprintf('The credit note counter of %d returned no number.', $year));
        }

        return (int) $number;
    }
}
