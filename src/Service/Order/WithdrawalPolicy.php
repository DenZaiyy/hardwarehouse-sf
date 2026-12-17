<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Order;
use App\Entity\Shipment;
use App\Enum\OrderStatus;

/**
 * Délai de rétractation d'une commande (articles L221-18 et L221-19 du Code de la consommation) : ouvert depuis la
 * commande payée, puis jusqu'à la fin du quatorzième jour après la livraison, heure de Paris, reporté au lundi s'il finit
 * un samedi ou un dimanche. Les jours fériés ne sont pas comptés. Une commande livrée sans date de livraison reste
 * ouverte : mieux vaut accepter une rétractation que la refuser à tort.
 */
final readonly class WithdrawalPolicy
{
    private const int DAYS = 14;

    private const string TIMEZONE = 'Europe/Paris';

    /** Statuts d'où le client peut se rétracter : ceux de la transition withdraw. */
    private const array OPEN_STATUSES = [OrderStatus::CONFIRMED, OrderStatus::PROCESSING, OrderStatus::SHIPPED, OrderStatus::DELIVERED];

    /** Fin du délai, ou null tant que la commande n'est pas livrée (ou livrée sans date). */
    public function deadline(Order $order): ?\DateTimeImmutable
    {
        $shipment = $order->getShipment()->last();
        $deliveredAt = $shipment instanceof Shipment ? $shipment->getDeliveryDate() : null;
        if (null === $deliveredAt) {
            return null;
        }

        // La base enregistre l'heure de Paris sans fuseau : seule la date du jour de livraison compte
        $deadline = new \DateTimeImmutable($deliveredAt->format('Y-m-d').' 23:59:59', new \DateTimeZone(self::TIMEZONE))
            ->modify(\sprintf('+%d days', self::DAYS));

        return match ((int) $deadline->format('N')) {
            6 => $deadline->modify('+2 days'),
            7 => $deadline->modify('+1 day'),
            default => $deadline,
        };
    }

    public function isOpen(Order $order, \DateTimeImmutable $now): bool
    {
        if (!\in_array($order->getStatus(), self::OPEN_STATUSES, true)) {
            return false;
        }

        $deadline = $this->deadline($order);

        return null === $deadline || $now <= $deadline;
    }
}
