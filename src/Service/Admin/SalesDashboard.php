<?php

declare(strict_types=1);

namespace App\Service\Admin;

use App\DTO\Admin\SalesOverview;
use App\Repository\OrderLineRepository;
use App\Repository\OrderRepository;
use Psr\Clock\ClockInterface;

/**
 * Chiffres des ventes du tableau de bord EasyAdmin. Le chiffre d'affaires vit dans la boutique : le tableau de bord de
 * l'API ne parle que du catalogue et du stock.
 */
final readonly class SalesDashboard
{
    public const int PERIOD_DAYS = 30;

    private const int LATEST_ORDERS = 8;

    private const int BEST_SELLERS = 5;

    public function __construct(
        private OrderRepository $orders,
        private OrderLineRepository $orderLines,
        private ClockInterface $clock,
    ) {
    }

    public function overview(): SalesOverview
    {
        $since = $this->clock->now()->sub(new \DateInterval(\sprintf('P%dD', self::PERIOD_DAYS)));
        $sales = $this->orders->paidSalesSince($since);

        return new SalesOverview(
            revenue: $sales['revenue'],
            paidOrders: $sales['orders'],
            averageBasket: $sales['orders'] > 0 ? round($sales['revenue'] / $sales['orders'], 2) : 0.0,
            toShip: $this->orders->countToShip(),
            latestOrders: $this->orders->findLatest(self::LATEST_ORDERS),
            bestSellers: $this->orderLines->bestSellersSince($since, self::BEST_SELLERS),
        );
    }
}
