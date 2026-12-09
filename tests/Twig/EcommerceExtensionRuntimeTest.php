<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use App\Service\Analytics\EcommerceEventBuilder;
use App\Service\Analytics\EcommerceEventQueue;
use App\Twig\Runtime\EcommerceExtensionRuntime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class EcommerceExtensionRuntimeTest extends TestCase
{
    /**
     * Les événements en attente se sont produits avant la page : au retour de Stripe, add_payment_info doit précéder
     * purchase, sinon l'entonnoir de paiement de GA4 voit l'achat avant le paiement.
     */
    public function testQueuedEventsComeBeforeThoseOfThePage(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        $request->cookies->set($session->getName(), 'session-de-test');
        $stack = new RequestStack();
        $stack->push($request);
        $queue = new EcommerceEventQueue($stack);
        $queue->queue(['event' => 'add_payment_info', 'ecommerce' => []]);

        $events = (new EcommerceExtensionRuntime(new EcommerceEventBuilder(), $queue))->events([['event' => 'purchase', 'ecommerce' => []]]);

        self::assertSame(['add_payment_info', 'purchase'], array_column($events, 'event'));
    }
}
