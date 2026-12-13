<?php

declare(strict_types=1);

namespace App\DTO\Admin;

use App\Entity\Order;

/** Chiffres des ventes du tableau de bord EasyAdmin, sur les commandes payées de la période */
final readonly class SalesOverview
{
    /**
     * @param list<Order>                                                                         $latestOrders
     * @param list<array{productName: string, productBrand: ?string, units: int, revenue: float}> $bestSellers
     */
    public function __construct(
        public float $revenue,
        public int $paidOrders,
        public float $averageBasket,
        public int $toShip,
        public array $latestOrders,
        public array $bestSellers,
    ) {
    }
}
