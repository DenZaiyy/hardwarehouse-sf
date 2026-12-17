<?php

namespace App\Controller\Admin;

use App\DTO\Admin\ShipOrderData;
use App\Entity\Order;
use App\Entity\Shipment;
use App\Form\Admin\ShipOrderType;
use App\Repository\CarrierRepository;
use App\Service\Order\OrderFulfillment;
use App\Service\Order\OrderRefund;
use App\Service\Order\RefundNotOfferedException;
use App\Service\Order\RefundNotRecordedException;
use App\Service\Payment\RefundFailedException;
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
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\EmailField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\MoneyField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGenerator;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Workflow\Exception\NotEnabledTransitionException;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * @extends AbstractSecuredCrudController<Order>
 */
#[IsGranted('ROLE_ADMIN')]
class OrderCrudController extends AbstractSecuredCrudController
{
    /**
     * Jeton CSRF de session pour les étapes d'une commande, hors de la liste des jetons sans état (csrf.yaml) :
     * l'administration ne charge pas le JavaScript qui fait leur double soumission, et un jeton sans état y était
     * refusé dès que la session l'avait utilisée, par exemple après une connexion depuis le site. Les formulaires
     * d'EasyAdmin (édition, suppression) portent eux aussi des jetons de session.
     */
    private const string CSRF_TOKEN_ID = 'admin_order_transition';

    public function __construct(
        private readonly WorkflowInterface $orderStateMachine,
        private readonly OrderFulfillment $fulfillment,
        private readonly AdminUrlGenerator $adminUrlGenerator,
        private readonly CarrierRepository $carriers,
        private readonly OrderRefund $orderRefund,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return Order::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('entity.order.singular')
            ->setEntityLabelInPlural('entity.order.plural')
            ->setDefaultSort(['id' => 'DESC']);
    }

    /**
     * Une commande naît du tunnel et sa facture est une pièce comptable : ni création ni suppression ici. Son statut
     * n'avance que par les étapes de la machine à états (préparer, expédier, livrer), d'où l'édition désactivée.
     */
    public function configureActions(Actions $actions): Actions
    {
        // Le PDF de la facture, ouvert par l'action de l'écran Factures, dès que la commande payée en a une
        $invoice = Action::new('invoicePdf', 'invoice.open_pdf', 'fa-solid fa-file-pdf')
            ->linkToRoute(InvoiceCrudController::PDF_ROUTE, static fn (Order $order): array => ['entityId' => $order->getInvoice()?->getId()])
            ->displayIf(static fn (Order $order): bool => null !== $order->getInvoice())
            ->setHtmlAttributes(['target' => '_blank']);

        // Remboursement : commande payée pas encore partie, ou rétractation (OrderRefund::isOfferedFor)
        $refund = Action::new('refund', 'order.refund.action', 'fa-solid fa-rotate-left')
            ->linkToRoute('admin_order_refund', static fn (Order $order): array => ['entityId' => $order->getId()])
            ->displayIf(fn (Order $order): bool => $this->orderRefund->isOfferedFor($order));
        $creditNote = Action::new('creditNotePdf', 'credit_note.open_pdf', 'fa-solid fa-file-invoice-dollar')
            ->linkToRoute(CreditNoteCrudController::PDF_ROUTE, static fn (Order $order): array => ['entityId' => $order->getCreditNote()?->getId()])
            ->displayIf(static fn (Order $order): bool => null !== $order->getCreditNote())
            ->setHtmlAttributes(['target' => '_blank']);

        return $actions
            ->add(Crud::PAGE_INDEX, Action::DETAIL)
            ->add(Crud::PAGE_DETAIL, $invoice)
            ->add(Crud::PAGE_DETAIL, $this->transitionAction(OrderFulfillment::PREPARE, 'fa-solid fa-box-open'))
            ->add(Crud::PAGE_DETAIL, $this->transitionAction(OrderFulfillment::SHIP, 'fa-solid fa-truck'))
            ->add(Crud::PAGE_DETAIL, $this->transitionAction(OrderFulfillment::DELIVER, 'fa-solid fa-circle-check'))
            ->add(Crud::PAGE_DETAIL, $refund)
            ->add(Crud::PAGE_DETAIL, $creditNote)
            ->disable(Action::NEW, Action::EDIT, Action::DELETE);
    }

    /**
     * @param AdminContext<Order> $context
     */
    #[AdminRoute(path: '/{entityId}/prepare', name: 'prepare', options: ['methods' => ['GET', 'POST']])]
    public function prepare(AdminContext $context, Request $request): Response
    {
        return $this->transition(
            $request,
            $this->orderOf($context),
            OrderFulfillment::PREPARE,
            $this->transitionForm(),
            fn (Order $order) => $this->fulfillment->prepare($order)
        );
    }

    /**
     * @param AdminContext<Order> $context
     */
    #[AdminRoute(path: '/{entityId}/ship', name: 'ship', options: ['methods' => ['GET', 'POST']])]
    public function ship(AdminContext $context, Request $request): Response
    {
        $order = $this->orderOf($context);
        // Prérempli avec le transporteur payé par le client, s'il existe encore sous ce nom
        $data = new ShipOrderData($this->carriers->findOneBy(['name' => $order->getCarrierNameSnapshot()]));

        return $this->transition(
            $request,
            $order,
            OrderFulfillment::SHIP,
            $this->createForm(ShipOrderType::class, $data, ['csrf_token_id' => self::CSRF_TOKEN_ID]),
            fn (Order $order): Shipment => $this->fulfillment->ship(
                $order,
                $data->carrier ?? throw new \LogicException('Un formulaire valide porte un transporteur.'),
                (string) $data->trackingNumber,
            )
        );
    }

    /**
     * @param AdminContext<Order> $context
     */
    #[AdminRoute(path: '/{entityId}/deliver', name: 'deliver', options: ['methods' => ['GET', 'POST']])]
    public function deliver(AdminContext $context, Request $request): Response
    {
        return $this->transition(
            $request,
            $this->orderOf($context),
            OrderFulfillment::DELIVER,
            $this->transitionForm(),
            fn (Order $order) => $this->fulfillment->deliver($order)
        );
    }

    /**
     * Formulaire de confirmation d'une étape sans saisie : son seul champ est le jeton CSRF.
     *
     * @return FormInterface<mixed>
     */
    private function transitionForm(): FormInterface
    {
        return $this->createFormBuilder(null, ['csrf_token_id' => self::CSRF_TOKEN_ID])->getForm();
    }

    /**
     * Remboursement depuis la fiche : même page de confirmation que les étapes, puis OrderRefund (Stripe, avoir, retour
     * du stock, e-mail). Un refus de Stripe revient sur la fiche avec sa raison, sans rien enregistrer.
     *
     * @param AdminContext<Order> $context
     */
    #[AdminRoute(path: '/{entityId}/refund', name: 'refund', options: ['methods' => ['GET', 'POST']])]
    public function refund(AdminContext $context, Request $request): Response
    {
        $order = $this->orderOf($context);
        $detailUrl = $this->detailUrl($order);
        if (!$this->orderRefund->isOfferedFor($order)) {
            $this->addFlash('warning', $this->notAllowed($order));

            return $this->redirect($detailUrl);
        }

        $form = $this->transitionForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $creditNote = $this->orderRefund->refund($order);
                $this->addFlash('success', new TranslatableMessage('order.refund.done', ['%reference%' => $order->getReference(), '%credit_note%' => $creditNote->getReference()], 'admin'));
            } catch (RefundNotOfferedException) {
                $this->addFlash('warning', $this->notAllowed($order));
            } catch (RefundFailedException $exception) {
                $this->addFlash('danger', new TranslatableMessage('order.refund.failed', ['%reason%' => $exception->getMessage()], 'admin'));
            } catch (RefundNotRecordedException $exception) {
                $this->addFlash('danger', new TranslatableMessage('order.refund.not_recorded', ['%refund%' => $exception->refundId, '%reason%' => (string) $exception->getPrevious()?->getMessage()], 'admin'));
            }

            return $this->redirect($detailUrl);
        }

        return $this->render('admin/order/transition.html.twig', [
            'order' => $order,
            'transition' => OrderRefund::TRANSITION,
            'form' => $form,
            'detail_url' => $detailUrl,
        ]);
    }

    private function detailUrl(Order $order): string
    {
        return $this->adminUrlGenerator->setController(self::class)->setAction(Action::DETAIL)->setEntityId($order->getId())->generateUrl();
    }

    /** Bouton de la fiche, affiché seulement si la machine à états permet l'étape. */
    private function transitionAction(string $transition, string $icon): Action
    {
        return Action::new($transition, \sprintf('order.%s.action', $transition), $icon)
            ->linkToRoute('admin_order_'.$transition, static fn (Order $order): array => ['entityId' => $order->getId()])
            ->displayIf(fn (Order $order): bool => $this->orderStateMachine->can($order, $transition));
    }

    /**
     * Une étape passe toujours par un formulaire en POST, avec son jeton CSRF : le bouton POST d'EasyAdmin
     * (renderAsForm) n'en porte pas. Une étape qui n'est plus permise (double envoi, deux onglets) renvoie à la fiche.
     *
     * @param FormInterface<mixed>  $form
     * @param \Closure(Order): mixed $apply
     */
    private function transition(Request $request, Order $order, string $transition, FormInterface $form, \Closure $apply): Response
    {
        $detailUrl = $this->detailUrl($order);
        if (!$this->orderStateMachine->can($order, $transition)) {
            $this->addFlash('warning', $this->notAllowed($order));

            return $this->redirect($detailUrl);
        }

        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $apply($order);
                $this->addFlash('success', new TranslatableMessage(\sprintf('order.%s.done', $transition), ['%reference%' => $order->getReference()], 'admin'));
            } catch (NotEnabledTransitionException) {
                $this->addFlash('warning', $this->notAllowed($order));
            }

            return $this->redirect($detailUrl);
        }

        // render() répond 422 quand le formulaire envoyé est invalide
        return $this->render('admin/order/transition.html.twig', [
            'order' => $order,
            'transition' => $transition,
            'form' => $form,
            'detail_url' => $detailUrl,
        ]);
    }

    /**
     * @param AdminContext<Order> $context
     */
    private function orderOf(AdminContext $context): Order
    {
        $order = $context->getEntity()->getInstance();
        if (!$order instanceof Order) {
            throw $this->createNotFoundException();
        }

        return $order;
    }

    private function notAllowed(Order $order): TranslatableMessage
    {
        return new TranslatableMessage('order.transition.not_allowed', ['%reference%' => $order->getReference()], 'admin');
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
            'WITHDRAWAL_REQUESTED' => 'dark',
            'REFUNDED' => 'light',
        ]);
        yield ChoiceField::new('paymentMethod', 'Paiement')->hideOnForm();
        yield TextField::new('carrierNameSnapshot', 'Transporteur')->hideOnForm();
        // Une collection : un champ générique avec son gabarit, que TextField refuserait
        yield Field::new('shipment', 'Expédition')->onlyOnDetail()->setTemplatePath('admin/order/field_shipment.html.twig');
        yield MoneyField::new('totalAmount', 'Total TTC')->setCurrency('EUR')->setStoredAsCents(false)->hideOnForm();
    }

    // La facture et l'avoir sont les côtés inverses d'un un-à-un : Doctrine les chargeait commande par commande (N+1)
    public function createIndexQueryBuilder(SearchDto $searchDto, EntityDto $entityDto, FieldCollection $fields, FilterCollection $filters): QueryBuilder
    {
        return parent::createIndexQueryBuilder($searchDto, $entityDto, $fields, $filters)
            ->leftJoin('entity.invoice', 'orderInvoice')
            ->leftJoin('entity.creditNote', 'orderCreditNote')
            ->addSelect('orderInvoice', 'orderCreditNote');
    }
}
