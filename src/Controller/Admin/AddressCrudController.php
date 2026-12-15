<?php

namespace App\Controller\Admin;

use App\Entity\Address;
use App\Entity\User;
use App\Enum\AddressType;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractSecuredCrudController<Address>
 */
#[IsGranted('ROLE_ADMIN')]
class AddressCrudController extends AbstractSecuredCrudController
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public static function getEntityFqcn(): string
    {
        return Address::class;
    }

    // Libellés traduits dans le domaine admin : sans eux, EasyAdmin affichait le nom de la classe
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.address.singular')
            ->setEntityLabelInPlural('entity.address.plural');
    }

    #[\Override]
    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('user')->autocomplete())
            ->add(ChoiceFilter::new('type')->setChoices([
                $this->translator->trans('addresstype.delivery.label') => AddressType::DELIVERY,
                $this->translator->trans('addresstype.billing.label') => AddressType::BILLING,
            ]));
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        return [
            IdField::new('id', 'ID')->hideOnForm(),
            // User n'a pas de __toString() : le formulaire affiche l'e-mail, comme la liste
            AssociationField::new('user')
                ->formatValue(static fn (User $user) => $user->getEmail())
                ->setFormTypeOption('choice_label', 'email')
                ->setSortProperty('email'),
            ChoiceField::new('type', 'Type')
                ->setChoices(AddressType::cases())
                ->formatValue(fn (?AddressType $value) => $value?->trans($this->translator)),
            TextField::new('label', 'Intitulé'),
            TextField::new('firstname', 'Prénom'),
            TextField::new('lastname', 'Nom'),
            TextField::new('address', 'Adresse'),
            TextField::new('city', 'Ville'),
            TextField::new('postalCode', 'Code postal'),
        ];
    }

    // Le client affiché sur chaque ligne était chargé adresse par adresse (N+1)
    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->leftJoin('entity.user', 'addressUser')
            ->addSelect('addressUser');
    }
}
