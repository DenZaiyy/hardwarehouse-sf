<?php

declare(strict_types=1);

namespace App\Controller\User\Profile;

use App\Controller\Page\WithdrawalController;
use App\Entity\Order;
use App\Entity\User;
use App\Repository\OrderRepository;
use App\Security\Voter\OrderVoter;
use App\Service\Invoice\CreditNoteGenerator;
use App\Service\Invoice\InvoiceGenerator;
use App\Service\Order\OrderWithdrawal;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/profile/orders', name: 'order.')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class OrderController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(OrderRepository $orders): Response
    {
        /** @var User $user */
        $user = $this->getUser();

        return $this->render('user/order/index.html.twig', [
            'orders' => $orders->findForCustomer($user),
        ]);
    }

    /** La commande d'un autre client est introuvable : son existence n'est pas révélée. */
    #[Route('/{reference}', name: 'show', methods: ['GET'])]
    #[IsGranted(OrderVoter::VIEW, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
    public function show(#[MapEntity(mapping: ['reference' => 'reference'])] Order $order, OrderWithdrawal $withdrawals): Response
    {
        return $this->render('user/order/show.html.twig', [
            'order' => $order,
            'withdrawalOpen' => $withdrawals->isOpen($order),
        ]);
    }

    /** Bouton Se rétracter : la commande attend la confirmation de la fonction de rétractation, commune à tous les clients. */
    #[Route('/{reference}/withdraw', name: 'withdraw', methods: ['GET'])]
    #[IsGranted(OrderVoter::VIEW, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
    public function withdraw(#[MapEntity(mapping: ['reference' => 'reference'])] Order $order, Request $request, OrderWithdrawal $withdrawals, TranslatorInterface $translator): Response
    {
        if (!$withdrawals->isOpen($order)) {
            $this->addFlash('danger', $translator->trans('withdrawal.lookup.closed'));

            return $this->redirectToRoute('order.show', ['reference' => $order->getReference()]);
        }

        $request->getSession()->set(WithdrawalController::SESSION_ORDER, $order->getId());

        return $this->redirectToRoute('withdrawal.confirm');
    }

    /** Une commande non payée n'a pas de facture, sauf si elle en a reçu une avant d'être remboursée. */
    #[Route('/{reference}/invoice', name: 'invoice', methods: ['GET'])]
    #[IsGranted(OrderVoter::VIEW, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
    public function invoice(#[MapEntity(mapping: ['reference' => 'reference'])] Order $order, InvoiceGenerator $invoiceGenerator): BinaryFileResponse
    {
        if (null === $order->getInvoice() && !$order->getStatus()->isPaid()) {
            throw $this->createNotFoundException();
        }

        $invoice = $invoiceGenerator->forOrder($order);

        return $this->file($invoiceGenerator->absolutePath($invoice), 'facture-'.$invoice->getReference().'.pdf');
    }

    /** L'avoir d'une commande remboursée, tel qu'émis au remboursement. */
    #[Route('/{reference}/credit-note', name: 'credit_note', methods: ['GET'])]
    #[IsGranted(OrderVoter::VIEW, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
    public function creditNote(#[MapEntity(mapping: ['reference' => 'reference'])] Order $order, CreditNoteGenerator $creditNoteGenerator): BinaryFileResponse
    {
        $creditNote = $order->getCreditNote() ?? throw $this->createNotFoundException();

        return $this->file($creditNoteGenerator->absolutePath($creditNote), 'avoir-'.$creditNote->getReference().'.pdf');
    }
}
