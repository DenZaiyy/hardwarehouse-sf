<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Carrier;
use App\Entity\Order;
use App\Entity\Shipment;
use App\Enum\ShipmentStatus;
use App\Service\MailerService;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * Fait avancer une commande payée : préparation, expédition, livraison. Chaque opération passe par la machine à états
 * `order` (config/packages/workflow.yaml), qui refuse une étape hors de son ordre avant toute modification. Chaque
 * opération verrouille et relit la commande, comme le webhook Stripe : un remboursement arrivé entre-temps n'est jamais
 * écrasé. L'état est enregistré avant l'e-mail : le client n'est jamais prévenu d'une étape qui n'a pas été enregistrée.
 */
final readonly class OrderFulfillment
{
    public const string PREPARE = 'prepare';
    public const string SHIP = 'ship';
    public const string DELIVER = 'deliver';

    /** La base enregistre l'heure de Paris, sans fuseau, comme TimestampTrait : PHP, lui, tourne en UTC. */
    private const string TIMEZONE = 'Europe/Paris';

    public function __construct(
        private WorkflowInterface $orderStateMachine,
        private EntityManagerInterface $entityManager,
        private MailerService $mailer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws NotEnabledTransitionException si la commande n'est pas payée
     */
    public function prepare(Order $order): void
    {
        $this->applyLocked($order, self::PREPARE);
    }

    /**
     * @throws \InvalidArgumentException     si le numéro de suivi est vide
     * @throws NotEnabledTransitionException si la commande n'est pas en préparation
     */
    public function ship(Order $order, Carrier $carrier, string $trackingNumber): Shipment
    {
        $trackingNumber = trim($trackingNumber);
        if ('' === $trackingNumber) {
            throw new \InvalidArgumentException('Une expédition demande un numéro de suivi.');
        }

        $shipment = (new Shipment())
            ->setCarrier($carrier)
            ->setTrackingNumber($trackingNumber)
            ->setStatus(ShipmentStatus::IN_TRANSIT);
        $this->applyLocked($order, self::SHIP, function () use ($order, $shipment): void {
            $order->addShipment($shipment->setExpeditionDate($this->now()));
        });

        $this->mailer->sendOrderShipped($order, $shipment);

        return $shipment;
    }

    /**
     * @throws NotEnabledTransitionException si la commande n'est pas expédiée
     */
    public function deliver(Order $order): void
    {
        $this->applyLocked($order, self::DELIVER, function () use ($order): void {
            // Une commande passée à Expédiée avant ce workflow, à la main, peut n'avoir aucune expédition à dater
            $shipment = $order->getShipment()->last();
            if ($shipment instanceof Shipment) {
                $shipment->setDeliveryDate($this->now())->setStatus(ShipmentStatus::DELIVERED);
            }
        });

        $this->mailer->sendOrderDelivered($order);
    }

    /**
     * Verrou sur la seule ligne de la commande (SELECT 1 … FOR UPDATE), puis relecture, comme StripePaymentEventHandler :
     * la transition se décide sur la commande telle qu'elle est en base, et le webhook attend la fin de l'étape. Un refus
     * sort de la transaction sans exception, puis est relancé : wrapInTransaction() fermerait l'EntityManager.
     *
     * @param (\Closure(): void)|null $change ce qui accompagne la transition (expédition créée ou datée)
     *
     * @throws NotEnabledTransitionException
     */
    private function applyLocked(Order $order, string $transition, ?\Closure $change = null): void
    {
        $refusal = null;
        $this->entityManager->wrapInTransaction(function () use ($order, $transition, $change, &$refusal): void {
            $this->entityManager->lock($order, LockMode::PESSIMISTIC_WRITE);
            $this->entityManager->refresh($order);
            try {
                $this->orderStateMachine->apply($order, $transition);
            } catch (NotEnabledTransitionException $exception) {
                $refusal = $exception;

                return;
            }

            if (null !== $change) {
                $change();
            }
        });

        if (null !== $refusal) {
            throw $refusal;
        }
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone(self::TIMEZONE));
    }
}
