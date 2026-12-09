<?php

namespace App\Controller\Payment;

use App\Entity\Order;
use App\Security\Voter\OrderVoter;
use App\Service\Analytics\EcommerceEventBuilder;
use App\Service\Analytics\EcommerceEventQueue;
use App\Service\CartService;
use App\Service\Checkout\CheckoutStateManager;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/payment', name: 'payment.')]
class PaymentController extends AbstractController
{
    #[Route('/success/{reference}', name: 'success')]
    #[IsGranted(OrderVoter::VIEW_CONFIRMATION, subject: 'order', statusCode: Response::HTTP_NOT_FOUND)]
    public function success(
        #[MapEntity(mapping: ['reference' => 'reference'])]
        Order $order,
        CartService $cartService,
        CheckoutStateManager $checkoutStateManager,
        EcommerceEventBuilder $ecommerce,
        EcommerceEventQueue $ecommerceQueue,
    ): Response {
        // Clear cart and checkout state after payment success
        $cartService->clear();
        $checkoutStateManager->reset();
        $ecommerceQueue->forgetCheckout();

        return $this->render('order/payment/success.html.twig', [
            'order' => $order,
            // Mesure du parcours d'achat (GA4) : l'achat, une seule fois même si la page est rechargée
            'ecommerce_page_events' => $ecommerceQueue->purchaseOnce((string) $order->getReference()) ? [$ecommerce->purchase($order)] : [],
        ]);
    }

    #[Route('/cancel', name: 'cancel')]
    public function cancel(): Response
    {
        return $this->render('order/payment/cancel.html.twig');
    }
}
