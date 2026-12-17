<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\CreditNote;
use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Message\RecordOrderStockReturn;
use App\Service\Invoice\CreditNoteGenerator;
use App\Service\MailerService;
use App\Service\Payment\RefundFailedException;
use App\Service\Payment\RefundGateway;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Remboursement d'une commande : depuis l'administration (refund()), ou reflété par le webhook Stripe quand il est fait
 * dans le tableau de bord (finalize() puis notify()). Les deux chemins finissent pareil : statut Remboursé, avoir, retour
 * du stock, puis l'e-mail au client, après l'enregistrement.
 */
final readonly class OrderRefund
{
    public const string TRANSITION = 'refund';

    /** La base enregistre l'heure de Paris, sans fuseau, comme TimestampTrait : PHP, lui, tourne en UTC. */
    private const string TIMEZONE = 'Europe/Paris';

    /** Commande payée pas encore partie (annulation) ou rétractation : les seuls remboursements de l'administration. */
    private const array OFFERED_STATUSES = [OrderStatus::CONFIRMED, OrderStatus::PROCESSING, OrderStatus::WITHDRAWAL_REQUESTED];

    public function __construct(
        private WorkflowInterface $orderStateMachine,
        private EntityManagerInterface $entityManager,
        private RefundGateway $refundGateway,
        private CreditNoteGenerator $creditNoteGenerator,
        private MessageBusInterface $bus,
        private MailerService $mailer,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function isOfferedFor(Order $order): bool
    {
        return \in_array($order->getStatus(), self::OFFERED_STATUSES, true) && $this->orderStateMachine->can($order, self::TRANSITION);
    }

    /** Le webhook peut-il refléter un remboursement total : commande payée, ni remboursée ni annulée. */
    public function canFinalize(Order $order): bool
    {
        return $this->orderStateMachine->can($order, self::TRANSITION);
    }

    /**
     * Rembourse depuis l'administration : sous verrou, Stripe d'abord, puis la finalisation. Le verrou sérialise ce
     * remboursement et le webhook charge.refunded qui le suit, qui trouve alors la commande déjà remboursée.
     *
     * @throws RefundNotOfferedException si l'administration ne rembourse pas une commande dans cet état
     * @throws RefundFailedException     si Stripe refuse : rien n'est enregistré
     */
    public function refund(Order $order): CreditNote
    {
        $refusal = null;
        $creditNote = null;
        $refundId = null;
        try {
            $this->entityManager->wrapInTransaction(function () use ($order, &$refusal, &$creditNote, &$refundId): void {
                $this->entityManager->lock($order, LockMode::PESSIMISTIC_WRITE);
                $this->entityManager->refresh($order);
                if (!$this->isOfferedFor($order)) {
                    $refusal = new RefundNotOfferedException(\sprintf('La commande %s ne se rembourse pas depuis l\'administration (statut %s).', $order->getReference(), $order->getStatus()->value));

                    return;
                }

                try {
                    $refundId = $this->refundGateway->refund((string) $order->getStripePaymentIntentId(), 'refund-'.$order->getReference());
                } catch (RefundFailedException $exception) {
                    // Refus sorti de la transaction sans exception : wrapInTransaction() fermerait l'EntityManager
                    $refusal = $exception;

                    return;
                }

                $creditNote = $this->finalize($order, $refundId);
            });
        } catch (\Throwable $exception) {
            if (null === $refundId) {
                throw $exception;
            }

            // Stripe a remboursé, mais rien n'est enregistré ici : l'identifiant du remboursement ne doit pas se perdre
            throw $this->notRecorded($order, $refundId, $exception);
        }

        if (null !== $refusal) {
            throw $refusal;
        }

        \assert($creditNote instanceof CreditNote);
        $this->notify($order);

        return $creditNote;
    }

    /** Journalise, prévient l'administrateur et rend l'erreur qui porte l'identifiant du remboursement Stripe. */
    private function notRecorded(Order $order, string $refundId, \Throwable $exception): RefundNotRecordedException
    {
        $this->logger->critical('Stripe refunded the order but the shop could not record it.', [
            'reference' => $order->getReference(),
            'refund' => $refundId,
            'exception' => $exception,
        ]);
        $this->mailer->sendAdminNotification(
            'Remboursement à enregistrer',
            \sprintf(
                'Stripe a remboursé la commande %s (remboursement %s), mais la boutique n\'a pas pu l\'enregistrer : %s. Le webhook de Stripe reprendra l\'enregistrement une fois la cause corrigée.',
                $order->getReference(),
                $refundId,
                $exception->getMessage(),
            ),
            ['reference' => $order->getReference()],
        );

        return new RefundNotRecordedException(
            $refundId,
            \sprintf('Stripe refunded order %s (%s), but the shop could not record it: %s', $order->getReference(), $refundId, $exception->getMessage()),
            $exception,
        );
    }

    /**
     * Statut Remboursé, avoir et retour du stock, sur une commande que l'appelant a verrouillée dans sa transaction.
     *
     * @param string|null $refundId remboursement Stripe, inconnu quand il vient du tableau de bord
     *
     * @throws NotEnabledTransitionException si la commande ne peut plus être remboursée
     */
    public function finalize(Order $order, ?string $refundId): CreditNote
    {
        $this->orderStateMachine->apply($order, self::TRANSITION);
        $order->setRefundedAt($this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE)))->setStripeRefundId($refundId);
        $creditNote = $this->creditNoteGenerator->forOrder($order);
        // Message écrit dans la même transaction : pas de retour de stock pour un remboursement annulé
        $this->bus->dispatch(new RecordOrderStockReturn((string) $order->getReference()));
        $this->entityManager->flush();

        return $creditNote;
    }

    /** E-mail au client avec l'avoir en pièce jointe, une fois le remboursement enregistré. */
    public function notify(Order $order): void
    {
        $creditNote = $order->getCreditNote();
        if (null !== $creditNote) {
            $this->mailer->sendOrderRefunded($order, $creditNote, $this->creditNoteGenerator->absolutePath($creditNote));
        }
    }
}
