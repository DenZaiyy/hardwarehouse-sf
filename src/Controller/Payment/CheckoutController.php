<?php

declare(strict_types=1);

namespace App\Controller\Payment;

use App\Service\Analytics\EcommerceEventBuilder;
use App\Service\Analytics\EcommerceEventQueue;
use App\Service\CartService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/checkout', name: 'checkout.')]
final class CheckoutController extends AbstractController
{
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(CartService $cartService, EcommerceEventBuilder $ecommerce, EcommerceEventQueue $ecommerceQueue): Response
    {
        // Début de commande signalé une fois par tunnel : une action qui recharge la page ne le renvoie pas (GA4)
        $cart = $cartService->getCart();
        $events = [] !== $cart && $ecommerceQueue->beginCheckoutOnce() ? [$ecommerce->beginCheckout($cart)] : [];

        return $this->render('order/checkout/index.html.twig', [
            'ecommerce_page_events' => $events,
        ]);
    }
}
