<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Événements e-commerce qui suivent une action (ajout, retrait, transporteur, paiement) : gardés en session et rendus
 * une seule fois sur la page suivante. Marque aussi le début de commande et les achats déjà signalés, pour qu'un
 * rechargement ne les renvoie pas.
 *
 * @phpstan-import-type EcommerceEvent from EcommerceEventBuilder
 */
final readonly class EcommerceEventQueue
{
    private const string QUEUE = '_ecommerce.queue';
    private const string CHECKOUT_BEGUN = '_ecommerce.checkout_begun';
    private const string PURCHASES = '_ecommerce.purchases';

    public function __construct(private RequestStack $requestStack)
    {
    }

    /** @param EcommerceEvent $event */
    public function queue(array $event): void
    {
        $session = $this->session();
        if (null === $session) {
            return;
        }

        $session->set(self::QUEUE, [...$this->queued($session), $event]);
    }

    /**
     * Renvoie puis vide la file. Sans session déjà ouverte, il n'y a rien à rendre : aucune n'est ouverte pour le vérifier.
     *
     * @return list<EcommerceEvent>
     */
    public function pull(): array
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || !$request->hasPreviousSession()) {
            return [];
        }

        $session = $request->getSession();
        $events = $this->queued($session);
        $session->remove(self::QUEUE);

        return $events;
    }

    /** Vrai une seule fois par tunnel : une action qui recharge la page du tunnel ne renvoie pas begin_checkout. */
    public function beginCheckoutOnce(): bool
    {
        $session = $this->session();
        if (null === $session || true === $session->get(self::CHECKOUT_BEGUN)) {
            return false;
        }
        $session->set(self::CHECKOUT_BEGUN, true);

        return true;
    }

    public function forgetCheckout(): void
    {
        $this->session()?->remove(self::CHECKOUT_BEGUN);
    }

    /** Vrai une seule fois par commande : un rechargement de la page de succès ne compte pas l'achat deux fois. */
    public function purchaseOnce(string $reference): bool
    {
        $session = $this->session();
        if (null === $session) {
            return false;
        }

        $reported = $session->get(self::PURCHASES, []);
        $reported = \is_array($reported) ? $reported : [];
        if (\in_array($reference, $reported, true)) {
            return false;
        }
        $session->set(self::PURCHASES, [...$reported, $reference]);

        return true;
    }

    private function session(): ?SessionInterface
    {
        $request = $this->requestStack->getCurrentRequest();

        return null !== $request && $request->hasSession() ? $request->getSession() : null;
    }

    /** @return list<EcommerceEvent> */
    private function queued(SessionInterface $session): array
    {
        /** @var list<EcommerceEvent> $events */
        $events = $session->get(self::QUEUE, []);

        return $events;
    }
}
