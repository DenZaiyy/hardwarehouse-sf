<?php

namespace App\Controller\Admin;

use App\Entity\Cart;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractSecuredCrudController<Cart>
 */
#[IsGranted('ROLE_ADMIN')]
class CartCrudController extends AbstractSecuredCrudController
{
    public static function getEntityFqcn(): string
    {
        return Cart::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.cart.singular')
            ->setEntityLabelInPlural('entity.cart.plural')
            ->setTimezone('Europe/Paris')
            ->setDefaultSort(['created_at' => 'DESC'])
            ->setTimezone('Europe/Paris')
        ;
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        return [
            IdField::new('id')->hideOnForm(),
            TextField::new('session_token')->onlyOnIndex(),
            AssociationField::new('user')->onlyOnIndex(),
            DateTimeField::new('created_at'),
            DateTimeField::new('updated_at'),
        ];
    }
}
