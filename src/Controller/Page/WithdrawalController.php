<?php

declare(strict_types=1);

namespace App\Controller\Page;

use App\DTO\Withdrawal\WithdrawalLookupData;
use App\Entity\Order;
use App\Entity\User;
use App\Form\WithdrawalLookupType;
use App\Repository\OrderRepository;
use App\Service\Order\OrderWithdrawal;
use App\Service\Order\WithdrawalClosedException;
use App\Service\RateLimiterService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fonction de rétractation en ligne (article L221-21 du Code de la consommation), ouverte à tout client, avec ou sans
 * compte : il retrouve sa commande par sa référence et l'e-mail utilisé, puis confirme. La commande retrouvée attend la
 * confirmation dans la session. Une recherche infructueuse ne dit rien de l'existence de la commande.
 */
final class WithdrawalController extends AbstractController
{
    /** Commande retrouvée, ou ouverte depuis l'espace client, en attente de confirmation. */
    public const string SESSION_ORDER = 'withdrawal_order';

    public function __construct(
        private readonly OrderRepository $orders,
        private readonly OrderWithdrawal $withdrawals,
        private readonly RateLimiterService $rateLimiter,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: ['fr' => '/retractation', 'en' => '/withdrawal'], name: 'withdrawal.lookup', methods: ['GET', 'POST'])]
    public function lookup(Request $request): Response
    {
        if (!$this->rateLimiter->checkWithdrawal()) {
            $this->addFlash('danger', $this->translator->trans('rate_limit.too_many', ['%seconds%' => $this->rateLimiter->getRetryAfter()]));

            return $this->redirectToRoute('withdrawal.lookup');
        }

        $lookup = new WithdrawalLookupData();
        $form = $this->createForm(WithdrawalLookupType::class, $lookup);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            // Les références sont en majuscules : une saisie en minuscules sur un téléphone les retrouve aussi
            $order = $this->orders->findOneByReference(strtoupper(trim((string) $lookup->reference)));
            if (!$order instanceof Order || !$this->sameEmail($order, (string) $lookup->email)) {
                // Même message pour une référence inconnue et un e-mail faux
                $form->addError(new FormError($this->translator->trans('withdrawal.lookup.not_found')));
            } elseif (!$this->withdrawals->isOpen($order)) {
                $form->addError(new FormError($this->translator->trans('withdrawal.lookup.closed')));
            } else {
                $request->getSession()->set(self::SESSION_ORDER, $order->getId());

                return $this->redirectToRoute('withdrawal.confirm');
            }
        }

        // render() répond 422 quand le formulaire envoyé est invalide
        return $this->render('withdrawal/lookup.html.twig', ['form' => $form]);
    }

    #[Route(path: ['fr' => '/retractation/confirmation', 'en' => '/withdrawal/confirmation'], name: 'withdrawal.confirm', methods: ['GET', 'POST'])]
    public function confirm(Request $request): Response
    {
        $session = $request->getSession();
        $orderId = $session->get(self::SESSION_ORDER);
        $order = \is_int($orderId) ? $this->orders->find($orderId) : null;
        if (!$order instanceof Order) {
            // Confirmation déjà faite (retour arrière, deuxième envoi) ou session expirée
            return $this->redirectToRoute('withdrawal.lookup');
        }

        // La page porte la référence qu'elle affiche : une recherche faite depuis dans un autre onglet remplace la
        // commande gardée en session, et le client ne doit jamais rétracter une autre commande que celle qu'il voit
        $form = $this->createFormBuilder(['reference' => $order->getReference()])
            ->add('reference', HiddenType::class)
            ->getForm();
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $session->remove(self::SESSION_ORDER);
            if ($form->get('reference')->getData() !== $order->getReference()) {
                $this->addFlash('danger', $this->translator->trans('withdrawal.confirm.outdated'));

                return $this->redirectToRoute('withdrawal.lookup');
            }

            try {
                $acknowledged = $this->withdrawals->withdraw($order);
            } catch (WithdrawalClosedException) {
                $this->addFlash('danger', $this->translator->trans('withdrawal.lookup.closed'));

                return $this->redirectToRoute('withdrawal.lookup');
            }

            $this->addFlash(
                $acknowledged ? 'success' : 'warning',
                $this->translator->trans($acknowledged ? 'withdrawal.done' : 'withdrawal.done_unacknowledged', ['%reference%' => $order->getReference()]),
            );
            $user = $this->getUser();
            if ($user instanceof User && $order->getUser()?->getId() === $user->getId()) {
                return $this->redirectToRoute('order.show', ['reference' => $order->getReference()]);
            }

            return $this->redirectToRoute('withdrawal.lookup');
        }

        return $this->render('withdrawal/confirm.html.twig', ['order' => $order, 'form' => $form]);
    }

    private function sameEmail(Order $order, string $email): bool
    {
        $orderEmail = $order->getCustomerEmail();

        return null !== $orderEmail && 0 === strcasecmp(trim($orderEmail), trim($email));
    }
}
