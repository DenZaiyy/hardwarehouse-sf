<?php

namespace App\Controller\Admin;

use App\Entity\Invoice;
use App\Service\Invoice\InvoiceGenerator;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @extends AbstractSecuredCrudController<Invoice>
 */
#[IsGranted('ROLE_ADMIN')]
class InvoiceCrudController extends AbstractSecuredCrudController
{
    /** Route de l'action PDF, que la fiche d'une commande reprend */
    public const string PDF_ROUTE = 'admin_invoice_pdf';

    public static function getEntityFqcn(): string
    {
        return Invoice::class;
    }

    /** Les plus récentes d'abord, comme les commandes */
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.invoice.singular')
            ->setEntityLabelInPlural('entity.invoice.plural')
            ->setDefaultSort(['id' => 'DESC']);
    }

    /** Pièces comptables émises automatiquement au paiement : consultables, jamais créées ni modifiées ici. */
    public function configureActions(Actions $actions): Actions
    {
        $pdf = Action::new('pdf', 'invoice.open_pdf', 'fa-solid fa-file-pdf')
            ->linkToCrudAction('pdf')
            ->setHtmlAttributes(['target' => '_blank']);

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $pdf)
            ->add(Crud::PAGE_DETAIL, $pdf)
            ->disable(Action::NEW, Action::EDIT, Action::DELETE);
    }

    /**
     * Ouvre dans le navigateur le PDF enregistré au paiement, sans le régénérer : la facture fait foi telle qu'émise.
     * La garde ROLE_ADMIN vient d'AbstractSecuredCrudController, comme pour les autres écrans.
     *
     * @param AdminContext<Invoice> $context
     */
    #[AdminRoute(path: '/{entityId}/pdf', name: 'pdf', options: ['methods' => ['GET']])]
    public function pdf(AdminContext $context, InvoiceGenerator $invoiceGenerator): BinaryFileResponse
    {
        $invoice = $context->getEntity()->getInstance();
        if (!$invoice instanceof Invoice) {
            throw $this->createNotFoundException();
        }

        $path = $invoiceGenerator->absolutePath($invoice);
        if (!is_file($path)) {
            throw $this->createNotFoundException(\sprintf('Le PDF de la facture %s est introuvable.', $invoice->getReference()));
        }

        return $this->file($path, 'facture-'.$invoice->getReference().'.pdf', ResponseHeaderBag::DISPOSITION_INLINE);
    }
}
