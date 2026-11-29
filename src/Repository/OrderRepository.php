<?php

namespace App\Repository;

use App\Entity\Order;
use App\Entity\User;
use App\Enum\OrderStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Order>
 */
class OrderRepository extends ServiceEntityRepository
{
    /** Statuts d'une commande payée : son client a reçu ou recevra le produit, il peut le noter */
    public const array PAID_STATUSES = [OrderStatus::CONFIRMED, OrderStatus::PROCESSING, OrderStatus::SHIPPED, OrderStatus::DELIVERED];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    /** Une commande payée du client contient-elle ce produit ? Règle des avis vérifiés. */
    public function hasBought(User $customer, string $productId): bool
    {
        $match = $this->createQueryBuilder('o')
            ->select('o.id')
            ->innerJoin('o.orderLines', 'line')
            ->where('o.user = :customer')
            ->andWhere('o.status IN (:statuses)')
            ->andWhere('line.productId = :productId')
            ->setParameter('customer', $customer)
            ->setParameter('statuses', self::PAID_STATUSES)
            ->setParameter('productId', $productId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return null !== $match;
    }

    /**
     * Commandes du client, la plus récente d'abord, avec leurs lignes : le nombre d'articles de chaque
     * commande est affiché sans une requête par commande.
     *
     * @return list<Order>
     */
    public function findForCustomer(User $customer): array
    {
        /** @var list<Order> */
        return $this->createQueryBuilder('o')
            ->addSelect('l')
            ->leftJoin('o.orderLines', 'l')
            ->andWhere('o.user = :customer')
            ->setParameter('customer', $customer)
            ->orderBy('o.created_at', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** Commande la plus récente du client, pour la carte Dernière commande du profil. */
    public function findLatestForCustomer(User $customer): ?Order
    {
        /** @var Order|null */
        return $this->createQueryBuilder('o')
            ->andWhere('o.user = :customer')
            ->setParameter('customer', $customer)
            ->orderBy('o.created_at', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOneByReference(string $reference): ?Order
    {
        return $this->findOneBy(['reference' => $reference]);
    }

    public function findOneByStripePaymentIntentId(string $stripePaymentIntentId): ?Order
    {
        return $this->findOneBy(['stripePaymentIntentId' => $stripePaymentIntentId]);
    }

    //    /**
    //     * @return Order[] Returns an array of Order objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('o')
    //            ->andWhere('o.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('o.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?Order
    //    {
    //        return $this->createQueryBuilder('o')
    //            ->andWhere('o.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }
}
