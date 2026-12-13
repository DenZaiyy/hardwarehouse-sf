<?php

namespace App\Controller\Admin;

use App\Entity\Order;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * @extends AbstractSecuredCrudController<Order>
 */
class OrderCrudController extends AbstractSecuredCrudController
{
    public static function getEntityFqcn(): string
    {
        return Order::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud->setDefaultSort(['id' => 'DESC']);
    }

    /**
     * Une commande naît du tunnel et sa facture est une pièce comptable : ni création ni suppression
     * ici, seul le statut se modifie.
     */
    public function configureActions(Actions $actions): Actions
    {
        // Le PDF de la facture, ouvert par l'action de l'écran Factures, dès que la commande payée en a une
        $invoice = Action::new('invoicePdf', 'invoice.open_pdf', 'fa-solid fa-file-pdf')
            ->linkToRoute(InvoiceCrudController::PDF_ROUTE, static fn (Order $order): array => ['entityId' => $order->getInvoice()?->getId()])
            ->displayIf(static fn (Order $order): bool => null !== $order->getInvoice())
            ->setHtmlAttributes(['target' => '_blank']);

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_DETAIL, $invoice)
            ->disable(Action::NEW, Action::DELETE);
    }

    /** Statut et moyen de paiement sont des enums : seul un ChoiceField sait les afficher. */
    public function configureFields(string $pageName): iterable
    {
        yield IdField::new('id')->hideOnForm();
        yield TextField::new('reference', 'Référence')->hideOnForm();
        yield DateTimeField::new('created_at', 'Date')->hideOnForm();
        yield TextField::new('userFullNameSnapshot', 'Client')->hideOnForm();
        yield EmailField::new('customerEmail', 'E-mail')->hideOnForm();
        yield ChoiceField::new('status', 'Statut')->renderAsBadges([
            'PENDING' => 'secondary',
            'CONFIRMED' => 'primary',
            'PROCESSING' => 'info',
            'SHIPPED' => 'warning',
            'DELIVERED' => 'success',
            'CANCELLED' => 'danger',
        ]);
        yield ChoiceField::new('paymentMethod', 'Paiement')->hideOnForm();
        yield TextField::new('carrierNameSnapshot', 'Transporteur')->hideOnForm();
        yield MoneyField::new('totalAmount', 'Total TTC')->setCurrency('EUR')->setStoredAsCents(false)->hideOnForm();
    }

    // La facture est le côté inverse d'un un-à-un : Doctrine la chargeait commande par commande (N+1)
    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->leftJoin('entity.invoice', 'orderInvoice')
            ->addSelect('orderInvoice');
    }
}
