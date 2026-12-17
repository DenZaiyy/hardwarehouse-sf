<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\User;
use App\Repository\OrderRepository;
use App\Service\ImageUploadService;
use App\Service\Order\OrderWithdrawal;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Suppression d'un compte client (B9, point 6 du dossier) : le compte, ses adresses, son panier, ses
 * configurations, son avatar et ses demandes de réinitialisation disparaissent. Ses commandes et factures restent,
 * sans lien vers lui et sans son e-mail, avec le nom et les adresses figés qu'impose une facture conservée dix ans.
 * Ses avis restent publiés sans nom. Les règles ON DELETE de la base font le reste (SET NULL ou CASCADE).
 */
final readonly class AccountDeletionService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private OrderRepository $orders,
        private ImageUploadService $images,
        private OrderWithdrawal $withdrawals,
        private ClockInterface $clock,
    ) {
    }

    /** Clé de traduction du motif de refus, ou null si la suppression est permise. */
    public function refusal(User $user): ?string
    {
        if ($this->isAdministrator($user)) {
            // Un administrateur est d'abord rétrogradé : le dernier accès au back-office ne disparaît jamais ici
            return 'account.delete.refused.admin';
        }

        if ($this->orders->countUnderwayForCustomer($user) > 0) {
            // Sans e-mail, le client ne recevrait plus les avis d'expédition, et un paiement en attente
            // pourrait se confirmer sans destinataire
            return 'account.delete.refused.active_order';
        }

        if ($this->inWithdrawalPeriod($user)) {
            // Sans e-mail, le client ne pourrait plus se rétracter en ligne, ni recevoir l'accusé de réception
            return 'account.delete.refused.withdrawal_period';
        }

        return null;
    }

    private function inWithdrawalPeriod(User $user): bool
    {
        // Quatorze jours après la livraison, plus un éventuel week-end : au-delà de vingt jours, aucun délai ne court
        $since = $this->clock->now()->modify('-20 days');
        foreach ($this->orders->findDeliveredSinceForCustomer($user, $since) as $order) {
            if ($this->withdrawals->isOpen($order)) {
                return true;
            }
        }

        return false;
    }

    /**
     * La règle de refusal() pour une liste de comptes, en une seule requête quel que soit le nombre de lignes (liste
     * des comptes du back-office). Le prédicat garde la liste lue le temps d'une page : la suppression elle-même
     * repasse par refusal(), qui relit la base.
     *
     * @return \Closure(User): bool
     */
    public function deletableInList(): \Closure
    {
        $customersWithAnOrderUnderway = null;

        return function (User $user) use (&$customersWithAnOrderUnderway): bool {
            if ($this->isAdministrator($user)) {
                return false;
            }

            $customersWithAnOrderUnderway ??= array_flip($this->orders->findCustomerIdsWithAnOrderUnderway());

            return !isset($customersWithAnOrderUnderway[$user->getId()]);
        };
    }

    public function delete(User $user): void
    {
        $refusal = $this->refusal($user);
        if (null !== $refusal) {
            throw new \LogicException($refusal);
        }

        // Lu avant la suppression : Doctrine remet l'identifiant à null une fois le compte supprimé
        $userId = $user->getId();
        $this->entityManager->wrapInTransaction(function () use ($user): void {
            $this->orders->forgetCustomerEmail($user);
            $this->entityManager->remove($user);
            $this->entityManager->flush();
        });

        // Après la transaction : un fichier supprimé ne se restaure pas si la base annule
        if (null !== $userId) {
            $this->images->removeAvatarsOf($userId);
        }
    }

    private function isAdministrator(User $user): bool
    {
        return [] !== array_intersect(['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'], $user->getRoles());
    }
}
