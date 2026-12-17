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
    public const array PAID_STATUSES = [OrderStatus::CONFIRMED, OrderStatus::PROCESSING, OrderStatus::SHIPPED, OrderStatus::DELIVERED, OrderStatus::WITHDRAWAL_REQUESTED];

    /** Statuts d'une commande en cours, ni livrée ni annulée : elle bloque la suppression du compte de son client (B9) */
    private const array UNDERWAY_STATUSES = [OrderStatus::PENDING, OrderStatus::CONFIRMED, OrderStatus::PROCESSING, OrderStatus::SHIPPED, OrderStatus::WITHDRAWAL_REQUESTED];

    /** Statuts d'une commande payée qui n'est pas encore partie : elle attend l'équipe */
    private const array TO_SHIP_STATUSES = [OrderStatus::CONFIRMED, OrderStatus::PROCESSING];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Order::class);
    }

    /**
     * Chiffre d'affaires TTC et nombre des commandes payées depuis cette date, en une requête (tableau de bord).
     *
     * @return array{revenue: float, orders: int}
     */
    public function paidSalesSince(\DateTimeImmutable $since): array
    {
        /** @var array{revenue: string|null, orders: int|string} $sales */
        $sales = $this->createQueryBuilder('o')
            ->select('SUM(o.totalAmount) AS revenue', 'COUNT(o.id) AS orders')
            ->andWhere('o.status IN (:statuses)')
            ->andWhere('o.created_at >= :since')
            ->setParameter('statuses', self::PAID_STATUSES)
            ->setParameter('since', $since)
            ->getQuery()
            ->getSingleResult();

        return ['revenue' => (float) $sales['revenue'], 'orders' => (int) $sales['orders']];
    }

    /** Commandes payées qui attendent leur expédition. */
    public function countToShip(): int
    {
        return (int) $this->createQueryBuilder('o')
            ->select('COUNT(o.id)')
            ->andWhere('o.status IN (:statuses)')
            ->setParameter('statuses', self::TO_SHIP_STATUSES)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Dernières commandes, tous statuts confondus. Le nom du client est figé sur la commande : aucune jointure.
     *
     * @return list<Order>
     */
    public function findLatest(int $limit): array
    {
        /** @var list<Order> $orders */
        $orders = $this->createQueryBuilder('o')
            ->orderBy('o.created_at', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return $orders;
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
        // La facture et l'avoir sont les côtés inverses d'un un-à-un : sans jointure, Doctrine les chargeait commande par
        // commande
        return $this->createQueryBuilder('o')
            ->addSelect('l', 'invoice', 'creditNote')
            ->leftJoin('o.orderLines', 'l')
            ->leftJoin('o.invoice', 'invoice')
            ->leftJoin('o.creditNote', 'creditNote')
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

    /** Commandes ni livrées ni annulées du client : elles bloquent la suppression de son compte (B9). */
    /**
     * Commandes livrées d'un client depuis une date, avec leur expédition : celles dont le délai de rétractation peut
     * courir encore. OrderWithdrawal::isOpen() tranche ensuite, commande par commande.
     *
     * @return list<Order>
     */
    public function findDeliveredSinceForCustomer(User $customer, \DateTimeImmutable $since): array
    {
        /** @var list<Order> */
        return $this->createQueryBuilder('o')
            ->addSelect('s')
            ->innerJoin('o.shipment', 's')
            ->andWhere('o.user = :customer')
            ->andWhere('o.status = :delivered')
            ->andWhere('s.delivery_date >= :since')
            ->setParameter('customer', $customer)
            ->setParameter('delivered', OrderStatus::DELIVERED)
            ->setParameter('since', $since)
            ->getQuery()
            ->getResult();
    }

    public function countUnderwayForCustomer(User $customer): int
    {
        return (int) $this->createQueryBuilder('o')
            ->select('COUNT(o.id)')
            ->andWhere('o.user = :customer')
            ->andWhere('o.status IN (:statuses)')
            ->setParameter('customer', $customer)
            ->setParameter('statuses', self::UNDERWAY_STATUSES)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Comptes qui ont une commande en cours, en une seule requête : la liste des comptes du back-office masque leur
     * action Supprimer sans interroger la base ligne par ligne (B9).
     *
     * @return list<int>
     */
    public function findCustomerIdsWithAnOrderUnderway(): array
    {
        /** @var list<int|string> $customerIds */
        $customerIds = $this->createQueryBuilder('o')
            ->select('DISTINCT IDENTITY(o.user)')
            ->andWhere('o.user IS NOT NULL')
            ->andWhere('o.status IN (:statuses)')
            ->setParameter('statuses', self::UNDERWAY_STATUSES)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(intval(...), $customerIds);
    }

    /** Efface l'e-mail des commandes d'un compte supprimé : seuls le nom et les adresses figés restent (B9). */
    public function forgetCustomerEmail(User $customer): void
    {
        $this->createQueryBuilder('o')
            ->update()
            ->set('o.customerEmail', 'NULL')
            ->andWhere('o.user = :customer')
            ->setParameter('customer', $customer)
            ->getQuery()
            ->execute();
    }
}
