<?php

namespace App\Repository;

use App\Entity\OrderLine;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrderLine>
 */
class OrderLineRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrderLine::class);
    }

    /**
     * Meilleures ventes des commandes payées depuis cette date : unités et chiffre d'affaires TTC par produit. Les lignes
     * gardent le nom et la marque du produit au moment de l'achat, sans lecture de l'API.
     *
     * @return list<array{productName: string, productBrand: ?string, units: int, revenue: float}>
     */
    public function bestSellersSince(\DateTimeImmutable $since, int $limit): array
    {
        /** @var list<array{productName: string, productBrand: ?string, units: int|string, revenue: string}> $rows */
        $rows = $this->createQueryBuilder('l')
            ->select('l.productName AS productName', 'l.productBrand AS productBrand', 'SUM(l.quantity) AS units', 'SUM(l.lineTotal) AS revenue')
            ->join('l.order', 'o')
            ->andWhere('o.status IN (:statuses)')
            ->andWhere('o.created_at >= :since')
            ->groupBy('l.productSlug')
            ->addGroupBy('l.productName')
            ->addGroupBy('l.productBrand')
            ->orderBy('units', 'DESC')
            ->addOrderBy('revenue', 'DESC')
            ->setParameter('statuses', OrderRepository::PAID_STATUSES)
            ->setParameter('since', $since)
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'productName' => $row['productName'],
            'productBrand' => $row['productBrand'],
            'units' => (int) $row['units'],
            'revenue' => (float) $row['revenue'],
        ], $rows);
    }
}
