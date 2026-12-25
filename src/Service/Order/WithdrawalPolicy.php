<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Order;
use App\Entity\Shipment;
use App\Enum\OrderStatus;
use App\Service\Calendar\FrenchPublicHolidays;

/**
 * Délai de rétractation d'une commande (articles L221-18 et L221-19 du Code de la consommation) : ouvert depuis la
 * commande payée, puis jusqu'à la fin du quatorzième jour après la livraison, heure de Paris, prorogé jusqu'au premier
 * jour ouvrable s'il expire un samedi, un dimanche ou un jour férié (quatre jours de plus au pire : un jeudi 7 mai de
 * l'Ascension, suivi du 8 mai et d'un week-end, comme en 2043). Une commande livrée sans date de livraison reste
 * ouverte : mieux vaut accepter une rétractation que la refuser à tort.
 */
final readonly class WithdrawalPolicy
{
    private const int DAYS = 14;

    private const string TIMEZONE = 'Europe/Paris';

    /** Statuts d'où le client peut se rétracter : ceux de la transition withdraw. */
    private const array OPEN_STATUSES = [OrderStatus::CONFIRMED, OrderStatus::PROCESSING, OrderStatus::SHIPPED, OrderStatus::DELIVERED];

    public function __construct(
        private FrenchPublicHolidays $holidays = new FrenchPublicHolidays(),
    ) {
    }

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

        while ((int) $deadline->format('N') >= 6 || $this->holidays->isHoliday($deadline)) {
            $deadline = $deadline->modify('+1 day');
        }

        return $deadline;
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
