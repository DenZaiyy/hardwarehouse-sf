<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\CreditNote;
use App\Service\Invoice\CreditNoteGenerator;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FieldCollection;
use EasyCorp\Bundle\EasyAdminBundle\Collection\FilterCollection;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Dto\EntityDto;
use EasyCorp\Bundle\EasyAdminBundle\Dto\SearchDto;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Avoirs des commandes remboursées : pièces comptables, ni créées ni modifiées ici. L'écran les liste et ouvre leur PDF,
 * tel qu'émis au remboursement.
 *
 * @extends AbstractSecuredCrudController<CreditNote>
 */
#[IsGranted('ROLE_ADMIN')]
class CreditNoteCrudController extends AbstractSecuredCrudController
{
    public const string PDF_ROUTE = 'admin_credit_note_pdf';

    public static function getEntityFqcn(): string
    {
        return CreditNote::class;
    }

    #[\Override]
    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.credit_note.singular')
            ->setEntityLabelInPlural('entity.credit_note.plural')
            ->setDefaultSort(['id' => 'DESC']);
    }

    #[\Override]
    public function configureActions(Actions $actions): Actions
    {
        $pdf = Action::new('pdf', 'credit_note.open_pdf', 'fa-solid fa-file-pdf')
            ->linkToRoute(self::PDF_ROUTE, static fn (CreditNote $creditNote): array => ['entityId' => $creditNote->getId()])
            ->setHtmlAttributes(['target' => '_blank']);

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_INDEX, $pdf)
            ->add(Crud::PAGE_DETAIL, $pdf)
            ->disable(Action::NEW, Action::EDIT, Action::DELETE);
    }

    // La commande et la facture de chaque avoir viennent avec la liste, et la facture de la commande aussi : côté inverse
    // d'un un-à-un, Doctrine la chargeait avoir par avoir (N+1)
    #[\Override]
    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->leftJoin('entity.order', 'creditNoteOrder')
            ->leftJoin('creditNoteOrder.invoice', 'creditNoteOrderInvoice')
            ->leftJoin('entity.invoice', 'creditNoteInvoice')
            ->addSelect('creditNoteOrder', 'creditNoteOrderInvoice', 'creditNoteInvoice');
    }

    #[\Override]
    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('reference', 'Référence');
        yield DateTimeField::new('created_at', 'Date');
        yield TextField::new('order.reference', 'Commande');
        yield TextField::new('invoice.reference', 'Facture créditée');
        yield MoneyField::new('amount', 'Montant TTC')->setCurrency('EUR')->setStoredAsCents(false);
    }

    /**
     * Ouvre dans le navigateur le PDF enregistré au remboursement, sans le régénérer : l'avoir fait foi tel qu'émis.
     *
     * @param AdminContext<CreditNote> $context
     */
    #[AdminRoute(path: '/{entityId}/pdf', name: 'pdf', options: ['methods' => ['GET']])]
    public function pdf(AdminContext $context, CreditNoteGenerator $creditNoteGenerator): BinaryFileResponse
    {
        $creditNote = $context->getEntity()->getInstance();
        if (!$creditNote instanceof CreditNote) {
            throw $this->createNotFoundException();
        }

        $path = $creditNoteGenerator->absolutePath($creditNote);
        if (!is_file($path)) {
            throw $this->createNotFoundException(\sprintf('Le PDF de l\'avoir %s est introuvable.', $creditNote->getReference()));
        }

        return $this->file($path, 'avoir-'.$creditNote->getReference().'.pdf', ResponseHeaderBag::DISPOSITION_INLINE);
    }
}
