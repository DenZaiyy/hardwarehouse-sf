<?php

namespace App\Controller\Admin;

use App\Entity\Shipment;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractSecuredCrudController<Shipment>
 */
#[IsGranted('ROLE_ADMIN')]
class ShipmentCrudController extends AbstractSecuredCrudController
{
    public static function getEntityFqcn(): string
    {
        return Shipment::class;
    }

    // Libellés traduits dans le domaine admin : sans eux, EasyAdmin affichait le nom de la classe
    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.shipment.singular')
            ->setEntityLabelInPlural('entity.shipment.plural');
    }

    /** Une expédition naît de l'action Expédier d'une commande (OrderFulfillment) : cet écran ne fait que la montrer. */
    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->disable(Action::NEW, Action::EDIT, Action::DELETE);
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        return [
            IdField::new('id', 'ID')
                ->hideOnForm(),
            // Choix déduits de l'enumType du mapping
            ChoiceField::new('status', 'Statut'),
            DateTimeField::new('expedition_date', 'Date d\'expédition'),
            DateTimeField::new('delivery_date', 'Date de livraison'),
            TextField::new('tracking_number', 'Numéro de suivi'),
            DateTimeField::new('created_at', 'Créé le')
                ->hideOnForm(),
            DateTimeField::new('updated_at', 'Mise à jour le')
                ->hideOnForm(),
            AssociationField::new('carrier', 'Transporteur')
                ->onlyOnIndex()
                // La valeur reçue est le transporteur lui-même, pas une chaîne
                ->formatValue(static fn (mixed $value, Shipment $entity): string => $entity->getCarrier()?->getName() ?? '-'),
        ];
    }
}
