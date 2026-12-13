<?php

declare(strict_types=1);

namespace App\Tests\Service\Admin;

use App\Entity\Order;
use App\Entity\OrderLine;
use App\Enum\OrderStatus;
use App\Service\Admin\SalesDashboard;
use App\Tests\Support\CreatesShopEntities;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Chiffres du tableau de bord EasyAdmin. La base de test garde les commandes des autres tests : l'horloge est placée en
 * mars 2001, où la fenêtre des 30 derniers jours ne contient que les commandes de ce test, supprimées à la fin.
 */
final class SalesDashboardTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use CreatesShopEntities;

    /** @var list<Order> */
    private array $orders = [];

    protected function setUp(): void
    {
        self::bootKernel();
        static::mockTime('2001-03-15 12:00:00');
    }

    protected function tearDown(): void
    {
        foreach ($this->orders as $order) {
            $this->entityManager()->remove($order);
        }
        $this->entityManager()->flush();

        parent::tearDown();
    }

    public function testSalesAddUpThePaidOrdersOfTheLastThirtyDays(): void
    {
        $this->orderOn('2001-03-10 09:00', OrderStatus::CONFIRMED, '124.90');
        $this->orderOn('2001-02-20 09:00', OrderStatus::DELIVERED, '75.10');
        $this->orderOn('2001-03-12 09:00', OrderStatus::PENDING, '300.00');
        $this->orderOn('2001-03-12 10:00', OrderStatus::CANCELLED, '50.00');
        $this->orderOn('2001-02-10 09:00', OrderStatus::CONFIRMED, '999.00');

        $overview = $this->dashboard()->overview();

        self::assertSame(200.0, $overview->revenue);
        self::assertSame(2, $overview->paidOrders);
        self::assertSame(100.0, $overview->averageBasket);
    }

    public function testAverageBasketIsZeroWithoutPaidOrder(): void
    {
        self::assertSame(0.0, $this->dashboard()->overview()->averageBasket);
    }

    public function testBestSellersRankThePaidUnitsOfTheLastThirtyDays(): void
    {
        $this->orderOn('2001-03-10 09:00', OrderStatus::CONFIRMED, '678.80', [
            ['ryzen-7-9800x3d', 'Ryzen 7 9800X3D', 'AMD', 1, '479.00'],
            ['fury-beast-32', 'Fury Beast 32 Go', 'Kingston', 2, '199.80'],
        ]);
        $this->orderOn('2001-03-11 09:00', OrderStatus::SHIPPED, '99.90', [['fury-beast-32', 'Fury Beast 32 Go', 'Kingston', 1, '99.90']]);
        $this->orderOn('2001-03-12 09:00', OrderStatus::PENDING, '2395.00', [['ryzen-7-9800x3d', 'Ryzen 7 9800X3D', 'AMD', 5, '2395.00']]);

        self::assertSame([
            ['productName' => 'Fury Beast 32 Go', 'productBrand' => 'Kingston', 'units' => 3, 'revenue' => 299.7],
            ['productName' => 'Ryzen 7 9800X3D', 'productBrand' => 'AMD', 'units' => 1, 'revenue' => 479.0],
        ], $this->dashboard()->overview()->bestSellers);
    }

    public function testOrdersToShipArePaidButNotShippedYet(): void
    {
        $before = $this->dashboard()->overview()->toShip;

        foreach ([OrderStatus::CONFIRMED, OrderStatus::PROCESSING, OrderStatus::SHIPPED, OrderStatus::PENDING] as $status) {
            $this->orderOn('2001-03-10 09:00', $status, '10.00');
        }

        self::assertSame($before + 2, $this->dashboard()->overview()->toShip);
    }

    private function dashboard(): SalesDashboard
    {
        return static::getContainer()->get(SalesDashboard::class);
    }

    /**
     * @param list<array{string, string, string, int, string}> $lines slug, nom, marque, quantité et total TTC de chaque ligne
     */
    private function orderOn(string $date, OrderStatus $status, string $total, array $lines = []): Order
    {
        $order = $this->createOrder(null)->setStatus($status)->setTotalAmount($total);
        foreach ($lines as [$slug, $name, $brand, $quantity, $lineTotal]) {
            $order->addOrderLine((new OrderLine())
                ->setProductId('test-'.$slug)
                ->setProductSlug($slug)
                ->setProductName($name)
                ->setProductBrand($brand)
                ->setProductCategory('Tests')
                ->setQuantity($quantity)
                ->setUnitPrice($lineTotal)
                ->setTaxRate('20.00')
                ->setLineTotal($lineTotal));
        }
        $this->entityManager()->flush();

        // Après le premier enregistrement : onPrePersist() écrit la date du jour
        $order->setCreatedAt(new \DateTimeImmutable($date, new \DateTimeZone('Europe/Paris')));
        $this->entityManager()->flush();
        $this->orders[] = $order;

        return $order;
    }
}
