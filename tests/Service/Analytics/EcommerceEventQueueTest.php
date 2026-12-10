<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics;

use App\Service\Analytics\EcommerceEventQueue;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Événements qui suivent une action (ajout, retrait, transporteur, paiement) : gardés en session et rendus une seule
 * fois. Le début de commande et l'achat ne sont signalés qu'une fois.
 */
final class EcommerceEventQueueTest extends TestCase
{
    public function testQueuedEventsArePulledOnce(): void
    {
        $queue = self::queue();
        $queue->queue(['event' => 'add_to_cart', 'ecommerce' => ['value' => 10.0]]);
        $queue->queue(['event' => 'remove_from_cart', 'ecommerce' => ['value' => 5.0]]);

        self::assertSame(['add_to_cart', 'remove_from_cart'], array_column($queue->pull(), 'event'));
        self::assertSame([], $queue->pull());
    }

    public function testPurchaseIsReportedOncePerReference(): void
    {
        $queue = self::queue();

        self::assertTrue($queue->purchaseOnce('HWH-1'));
        self::assertFalse($queue->purchaseOnce('HWH-1'));
        self::assertTrue($queue->purchaseOnce('HWH-2'));
    }

    public function testCheckoutIsBegunOncePerTunnel(): void
    {
        $queue = self::queue();

        self::assertTrue($queue->beginCheckoutOnce());
        self::assertFalse($queue->beginCheckoutOnce());
        $queue->forgetCheckout();
        self::assertTrue($queue->beginCheckoutOnce());
    }

    /** Visiteur sans session (première page) : rien à rendre, et aucune session ouverte pour le vérifier. */
    public function testPullDoesNotStartASession(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        $stack = new RequestStack();
        $stack->push($request);

        self::assertSame([], (new EcommerceEventQueue($stack))->pull());
        self::assertFalse($session->isStarted());
    }

    private static function queue(): EcommerceEventQueue
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        // Le navigateur renvoie déjà le cookie de session : la file peut être relue
        $request->cookies->set($session->getName(), 'session-de-test');
        $stack = new RequestStack();
        $stack->push($request);

        return new EcommerceEventQueue($stack);
    }
}
