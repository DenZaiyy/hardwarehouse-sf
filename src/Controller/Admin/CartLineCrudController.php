<?php

namespace App\Controller\Admin;

use App\Entity\CartLine;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractSecuredCrudController<CartLine>
 */
#[IsGranted('ROLE_ADMIN')]
class CartLineCrudController extends AbstractSecuredCrudController
{
    public static function getEntityFqcn(): string
    {
        return CartLine::class;
    }

    // Libellés traduits dans le domaine admin : sans eux, EasyAdmin affichait le nom de la classe
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.cart_line.singular')
            ->setEntityLabelInPlural('entity.cart_line.plural');
    }

    /*
    public function configureFields(string $pageName): iterable
    {
        return [
            IdField::new('id')->hideOnForm(),
            TextField::new('title'),
            TextEditorField::new('description'),
        ];
    }
    */
}
