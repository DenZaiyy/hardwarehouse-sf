<?php

namespace App\Controller\Admin;

use App\Entity\User;
use App\Enum\UserRoleType;
use App\Service\User\AccountDeletionService;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Field\AvatarField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * User management is reserved to super admins: it lets an operator grant
 * ROLE_SUPER_ADMIN to any account, so ROLE_ADMIN alone must not be enough.
 *
 * @extends AbstractSecuredCrudController<User>
 */
#[IsGranted('ROLE_SUPER_ADMIN')]
class UserCrudController extends AbstractSecuredCrudController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly AccountDeletionService $accountDeletion,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return User::class;
    }

    // Libellés traduits dans le domaine admin : sans eux, EasyAdmin affichait le nom de la classe
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.user.singular')
            ->setEntityLabelInPlural('entity.user.plural');
    }

    /**
     * Un compte se crée par l'inscription ou le tunnel de commande, avec la vérification de l'e-mail et la
     * politique de mot de passe : le back-office n'en gère que les rôles et le bannissement. Il supprime un compte
     * selon les règles de l'espace client (B9) : jamais un administrateur, ni pendant une commande en cours.
     */
    public function configureActions(Actions $actions): Actions
    {
        $deletable = $this->accountDeletion->deletableInList();

        return $actions
            ->disable(Action::NEW, Action::BATCH_DELETE)
            ->update(Crud::PAGE_INDEX, Action::DELETE, static fn (Action $action): Action => $action->displayIf($deletable))
            ->update(Crud::PAGE_DETAIL, Action::DELETE, static fn (Action $action): Action => $action->displayIf($deletable));
    }

    /**
     * Masquée, l'action reste exécutable (EasyAdmin ne contrôle que les droits) : une commande passée entre
     * l'affichage de la liste et la confirmation est refusée ici, avec son motif.
     */
    #[\Override]
    public function deleteEntity(EntityManagerInterface $entityManager, object $entityInstance): void
    {
        $refusal = $this->accountDeletion->refusal($entityInstance);
        if (null !== $refusal) {
            $this->addFlash('danger', $this->translator->trans($refusal));

            return;
        }

        $this->accountDeletion->delete($entityInstance);
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add('email')
            ->add('roles')
            ->add('is_verified')
            ->add('is_banned');
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        // roles stocke des chaînes : des cas d'enum feraient basculer EasyAdmin sur EnumType, sans classe d'enum
        $roleChoices = [];
        foreach (UserRoleType::cases() as $role) {
            $roleChoices[$role->trans($this->translator)] = $role->value;
        }

        $rolesField = ChoiceField::new('roles', 'Rôles')
            ->setChoices($roleChoices)
            ->formatValue(fn (array $values): string => implode(', ', array_map(
                function (mixed $role): string {
                    assert(is_string($role));

                    return UserRoleType::from($role)->trans($this->translator);
                },
                $values
            )))
            ->allowMultipleChoices()
            ->renderExpanded();

        if (Action::NEW === $pageName) {
            $rolesField->setFormTypeOption('data', [UserRoleType::USER->value]);
        }

        return [
            FormField::addTab('Information de base'),
            IdField::new('id')->onlyOnIndex(),
            TextField::new('username'),
            TextField::new('email'),

            FormField::addTab('Rôles'),
            $rolesField,

            FormField::addTab('Avatar'),
            AvatarField::new('avatar', 'Avatar')
                ->formatValue(fn (?string $avatar) => $avatar ? '/uploads/images/avatar/'.$avatar : '')->setHeight(50),

            FormField::addTab('Status'),
            BooleanField::new('is_banned')->renderAsSwitch(),
            BooleanField::new('is_verified'),

            FormField::addTab('Dates'),
            DateTimeField::new('created_at')->setTimezone('Europe/Paris')->setColumns(6),
            DateTimeField::new('updated_at')->setTimezone('Europe/Paris')->setColumns(6),
        ];
    }
}
