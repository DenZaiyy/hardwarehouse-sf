<?php

namespace App\Controller\Payment;

use App\Service\Analytics\EcommerceEventBuilder;
use App\Service\Analytics\EcommerceEventQueue;
use App\Service\CartService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @phpstan-import-type CartLine from EcommerceEventBuilder
 */
#[Route('/cart', name: 'cart.')]
class CartController extends AbstractController
{
    public function __construct(
        private readonly CartService $cartService,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly TranslatorInterface $translator,
        private readonly EcommerceEventBuilder $ecommerce,
        private readonly EcommerceEventQueue $ecommerceQueue,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $cart = $this->cartService->getCart();

        return $this->render('order/cart/index.html.twig', [
            'cart' => $cart,
            'totals' => $this->cartService->computeTotals(),
            'count' => $this->cartService->getCount(),
            // Mesure du parcours d'achat (GA4) : la vue du panier, s'il n'est pas vide
            'ecommerce_page_events' => [] === $cart ? [] : [$this->ecommerce->viewCart($cart)],
        ]);
    }

    #[Route('/add', name: 'add', methods: ['POST'])]
    public function add(Request $request): Response
    {
        if ($invalid = $this->checkCsrfToken($request)) {
            return $invalid;
        }

        $slug = $request->request->getString('slug');
        $quantity = $request->request->getInt('quantity', 1);

        try {
            $this->cartService->addProduct($slug, $quantity);
            $this->reportCartChange(true, $this->lineWithSlug($slug), $quantity);

            $this->addFlash('success', $this->translator->trans('cart.flash.added'));

            return $this->redirectToRoute('cart.index');
        } catch (\RuntimeException $e) {
            $this->addFlash('danger', $e->getMessage());

            $referer = $request->headers->get('referer');

            return $this->redirect($referer ?: $this->generateUrl('cart.index'));
        }
    }

    #[Route('/decrease/{productId}', name: 'decrease', methods: ['POST'])]
    public function decrease(string $productId, Request $request): Response
    {
        if ($invalid = $this->checkCsrfToken($request)) {
            return $invalid;
        }

        try {
            // Lue avant : la ligne disparaît quand la quantité tombe à zéro
            $line = $this->cartService->getCart()[$productId] ?? null;
            $this->cartService->decrease($productId);
            $this->reportCartChange(false, $line, 1);

            $this->addFlash('success', $this->translator->trans('cart.flash.quantity_updated'));

            return $this->redirectToRoute('cart.index');
        } catch (\RuntimeException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('cart.index');
        }
    }

    #[Route('/increase/{productId}', name: 'increase', methods: ['POST'])]
    public function increase(string $productId, Request $request): Response
    {
        if ($invalid = $this->checkCsrfToken($request)) {
            return $invalid;
        }

        try {
            $this->cartService->increase($productId);
            $this->reportCartChange(true, $this->cartService->getCart()[$productId] ?? null, 1);

            $this->addFlash('success', $this->translator->trans('cart.flash.quantity_updated'));

            return $this->redirectToRoute('cart.index');
        } catch (\RuntimeException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('cart.index');
        }
    }

    #[Route('/remove/{productId}', name: 'remove', methods: ['POST'])]
    public function remove(string $productId, Request $request): Response
    {
        if ($invalid = $this->checkCsrfToken($request)) {
            return $invalid;
        }

        try {
            $line = $this->cartService->getCart()[$productId] ?? null;
            $this->cartService->removeProduct($productId);
            $this->reportCartChange(false, $line, $line['quantity'] ?? 0);
            $this->addFlash('success', $this->translator->trans('cart.flash.removed'));

            return $this->redirectToRoute('cart.index');
        } catch (\RuntimeException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('cart.index');
        }
    }

    #[Route('/clear', name: 'clear', methods: ['POST'])]
    public function clear(Request $request): Response
    {
        if ($invalid = $this->checkCsrfToken($request)) {
            return $invalid;
        }

        try {
            $lines = $this->cartService->getCart();
            $this->cartService->clear();
            if ([] !== $lines) {
                $this->ecommerceQueue->queue($this->ecommerce->removeFromCart($lines));
            }
            $this->addFlash('success', $this->translator->trans('cart.flash.cleared'));

            return $this->redirectToRoute('cart.index');
        } catch (\RuntimeException $e) {
            $this->addFlash('danger', $e->getMessage());

            return $this->redirectToRoute('cart.index');
        }
    }

    /**
     * These routes are plain POST forms, not Symfony Forms, so the framework's own
     * form CSRF protection (config/packages/csrf.yaml) never runs for them.
     */
    private function checkCsrfToken(Request $request): ?Response
    {
        $token = $request->request->getString('_csrf_token');

        if ($this->csrfTokenManager->isTokenValid(new CsrfToken('cart', $token))) {
            return null;
        }

        $this->addFlash('danger', $this->translator->trans('cart.flash.invalid_token'));

        return $this->redirectToRoute('cart.index');
    }

    /**
     * Mesure du parcours d'achat (GA4) : l'ajout ou le retrait, rendu une seule fois sur la page suivante.
     *
     * @param CartLine|null $line ligne du panier, lue avant un retrait
     */
    private function reportCartChange(bool $added, ?array $line, int $quantity): void
    {
        if (null === $line || $quantity < 1) {
            return;
        }

        $line['quantity'] = $quantity;
        $this->ecommerceQueue->queue($added ? $this->ecommerce->addToCart([$line]) : $this->ecommerce->removeFromCart([$line]));
    }

    /** @return CartLine|null */
    private function lineWithSlug(string $slug): ?array
    {
        foreach ($this->cartService->getCart() as $line) {
            if ($slug === $line['slug']) {
                return $line;
            }
        }

        return null;
    }
}
