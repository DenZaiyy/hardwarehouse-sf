<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Order;
use App\Service\MailerService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Rétractation en ligne (article L221-21 du Code de la consommation) : sous verrou, contrôle du délai et transition
 * withdraw, date de la déclaration enregistrée, puis l'accusé de réception au client, sur un support durable (e-mail),
 * et une alerte à l'administrateur, qui remboursera après le retour du colis.
 */
final readonly class OrderWithdrawal
{
    public const string TRANSITION = 'withdraw';

    /** La base enregistre l'heure de Paris, sans fuseau, comme TimestampTrait : PHP, lui, tourne en UTC. */
    private const string TIMEZONE = 'Europe/Paris';

    public function __construct(
        private WorkflowInterface $orderStateMachine,
        private EntityManagerInterface $entityManager,
        private WithdrawalPolicy $policy,
        private MailerService $mailer,
        private ClockInterface $clock,
    ) {
    }

    public function isOpen(Order $order): bool
    {
        return $this->policy->isOpen($order, $this->clock->now());
    }

    /**
     * @throws WithdrawalClosedException si le délai est passé ou si la commande ne se rétracte plus
     */
    public function withdraw(Order $order): bool
    {
        $refusal = null;
        $this->entityManager->wrapInTransaction(function () use ($order, &$refusal): void {
            $this->entityManager->lock($order, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($order);
            $now = $this->clock->now();
            if (!$this->policy->isOpen($order, $now)) {
                // Refus sorti de la transaction sans exception : wrapInTransaction() fermerait l'EntityManager
                $refusal = new WithdrawalClosedException(\sprintf('La commande %s ne se rétracte plus.', $order->getReference()));

                return;
            }

            try {
                $this->orderStateMachine->apply($order, self::TRANSITION);
            } catch (NotEnabledTransitionException $exception) {
                $refusal = new WithdrawalClosedException(\sprintf('La commande %s ne se rétracte plus.', $order->getReference()), 0, $exception);

                return;
            }

            $order->setWithdrawalRequestedAt($now->setTimezone(new \DateTimeZone(self::TIMEZONE)));
        });

        if (null !== $refusal) {
            throw $refusal;
        }

        // Un accusé non envoyé (adresse refusée, transport en échec) n'annule pas la rétractation : l'administrateur
        // le sait par l'alerte, et l'appelant le dit au client
        $acknowledged = $this->mailer->sendWithdrawalAcknowledgment($order);
        $this->mailer->sendAdminNotification(
            'Rétractation d\'une commande',
            \sprintf(
                'Le client de la commande %s s\'est rétracté le %s. À rembourser depuis la fiche de la commande, après le retour du colis s\'il est parti.%s',
                $order->getReference(),
                $order->getWithdrawalRequestedAt()?->format('d/m/Y à H:i'),
                $acknowledged ? '' : ' Attention : l\'accusé de réception n\'a pas pu être envoyé au client, à lui adresser par un autre moyen.',
            ),
            ['reference' => $order->getReference()],
        );

        return $acknowledged;
    }
}
