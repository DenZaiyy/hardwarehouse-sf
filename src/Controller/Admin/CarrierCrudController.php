<?php

namespace App\Controller\Admin;

use App\Entity\Carrier;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ImageField;
use EasyCorp\Bundle\EasyAdminBundle\Field\NumberField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextEditorField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractSecuredCrudController<Carrier>
 */
#[IsGranted('ROLE_ADMIN')]
class CarrierCrudController extends AbstractSecuredCrudController
{
    public static function getEntityFqcn(): string
    {
        return Carrier::class;
    }

    // Libellés traduits dans le domaine admin : sans eux, EasyAdmin affichait le nom de la classe
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.carrier.singular')
            ->setEntityLabelInPlural('entity.carrier.plural');
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        return [
            IdField::new('id')->hideOnForm(),
            TextField::new('name'),
            // Prix vu par le client : la commande et la facture en extraient la TVA (B108), alors que les prix des
            // produits se saisissent hors taxe dans le back-office de l'API
            NumberField::new('price', 'Prix TTC')
                ->setHelp('Prix affiché au client, TVA de 20 % incluse')
                ->setDecimalSeparator(',')
                ->setNumDecimals(2),
            TextEditorField::new('description'),
            ImageField::new('logo', 'Logo')
                ->setBasePath('uploads/images/carriers/')
                ->setUploadDir('public/uploads/images/carriers/')
                ->setUploadedFileNamePattern('[randomhash].[extension]')
                ->setRequired(false),
        ];
    }
}
