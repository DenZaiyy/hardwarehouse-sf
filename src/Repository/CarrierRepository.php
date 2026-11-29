<?php

namespace App\Repository;

use App\Entity\Carrier;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Carrier>
 */
class CarrierRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Carrier::class);
    }

    /**
     * Prix de la livraison la moins chère, tel que le tunnel de commande l'affiche, ou null sans transporteur.
     */
    public function findCheapestPrice(): ?float
    {
        /** @var string|null $price */
        $price = $this->createQueryBuilder('carrier')
            ->select('MIN(carrier.price)')
            ->getQuery()
            ->getSingleScalarResult();

        return null === $price ? null : (float) $price;
    }
}
