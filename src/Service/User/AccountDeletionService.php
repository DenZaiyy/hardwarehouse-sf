<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\User;
use App\Repository\OrderRepository;
use App\Service\ImageUploadService;
use Doctrine\ORM\EntityManagerInterface;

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
    ) {
    }

    /** Clé de traduction du motif de refus, ou null si la suppression est permise. */
    public function refusal(User $user): ?string
    {
        if (array_intersect(['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'], $user->getRoles())) {
            // Un administrateur est d'abord rétrogradé : le dernier accès au back-office ne disparaît jamais ici
            return 'account.delete.refused.admin';
        }

        if ($this->orders->countUnderwayForCustomer($user) > 0) {
            // Sans e-mail, le client ne recevrait plus les avis d'expédition, et un paiement en attente
            // pourrait se confirmer sans destinataire
            return 'account.delete.refused.active_order';
        }

        return null;
    }

    public function delete(User $user): void
    {
        $refusal = $this->refusal($user);
        if (null !== $refusal) {
            throw new \LogicException($refusal);
        }

        $avatar = $user->getAvatar();
        $this->entityManager->wrapInTransaction(function () use ($user): void {
            $this->orders->forgetCustomerEmail($user);
            $this->entityManager->remove($user);
            $this->entityManager->flush();
        });

        // Après la transaction : un fichier supprimé ne se restaure pas si la base annule
        if (null !== $avatar) {
            $this->images->removeAvatar($avatar);
        }
    }
}
