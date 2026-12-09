<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Support\CreatesShopEntities;
use App\Tests\Support\FakesCatalogApi;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Suivi e-commerce GA4 (docs/2026-12-09-conception-suivi-ecommerce.md) : chaque page rend ses événements, que le
 * contrôleur Stimulus ecommerce pousse dans la couche de données après l'accord pour la mesure d'audience.
 */
final class EcommerceEventsTest extends WebTestCase
{
    use CreatesShopEntities;
    use FakesCatalogApi;

    public function testProductPageReportsTheViewedItem(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $productId = $this->apiHasProduct($slug);

        $viewItem = self::only('view_item', self::eventsOnPage($client->request('GET', '/fr/produits/'.$slug)));

        self::assertSame(449.9, $viewItem['value']);
        self::assertSame([$productId], array_column(self::items($viewItem), 'item_id'));
        self::assertSame(['AMD'], array_column(self::items($viewItem), 'item_brand'));
    }

    public function testCatalogueReportsItsList(): void
    {
        $client = static::createClient();
        $this->apiListsProducts([self::productPayload(self::newProductSlug()), self::productPayload(self::newProductSlug())]);

        $list = self::only('view_item_list', self::eventsOnPage($client->request('GET', '/fr/produits')));

        self::assertSame('catalogue', $list['item_list_id']);
        self::assertSame([0, 1], array_column(self::items($list), 'index'));
    }

    public function testCartPageReportsTheCart(): void
    {
        $client = static::createClient();
        self::assertSame([], self::named('view_cart', self::eventsOnPage($client->request('GET', '/fr/cart'))));
        $slug = self::newProductSlug();
        $this->apiHasProduct($slug);
        $this->addToCart($client, $slug);

        $viewCart = self::only('view_cart', self::eventsOnPage($client->request('GET', '/fr/cart')));

        self::assertSame(449.9, $viewCart['value']);
    }

    public function testCheckoutIsBegunOnlyOnce(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $this->apiHasProduct($slug);
        $this->addToCart($client, $slug);

        self::only('begin_checkout', self::eventsOnPage($client->request('GET', '/fr/checkout')));

        // Une action du tunnel qui recharge la page ne recommence pas la commande
        self::assertSame([], self::named('begin_checkout', self::eventsOnPage($client->request('GET', '/fr/checkout'))));
    }

    public function testPurchaseIsReportedOnlyOnce(): void
    {
        $client = static::createClient();
        $customer = $this->createUser();
        $order = $this->createOrder($customer);
        $this->entityManager()->flush();
        $client->loginUser($customer);
        $url = '/fr/payment/success/'.$order->getReference();

        $purchase = self::only('purchase', self::eventsOnPage($client->request('GET', $url)));

        self::assertSame($order->getReference(), $purchase['transaction_id']);
        self::assertSame([], self::named('purchase', self::eventsOnPage($client->request('GET', $url))));
    }

    private function addToCart(KernelBrowser $client, string $slug): void
    {
        $client->submit($client->request('GET', '/fr/produits/'.$slug)->filter('form[action$="/cart/add"]')->form());
    }

    /** @return list<array{event: string, ecommerce: array<string, mixed>}> les événements rendus par la page */
    private static function eventsOnPage(Crawler $page): array
    {
        $events = [];
        foreach ($page->filter('[data-controller="ecommerce"]')->each(static fn (Crawler $node): string => (string) $node->attr('data-ecommerce-events-value')) as $json) {
            /** @var list<array{event: string, ecommerce: array<string, mixed>}> $decoded */
            $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
            array_push($events, ...$decoded);
        }

        return $events;
    }

    /**
     * @param list<array{event: string, ecommerce: array<string, mixed>}> $events
     *
     * @return list<array<string, mixed>> les données ecommerce des événements de ce nom
     */
    private static function named(string $name, array $events): array
    {
        $found = [];
        foreach ($events as $event) {
            if ($name === $event['event']) {
                $found[] = $event['ecommerce'];
            }
        }

        return $found;
    }

    /**
     * @param list<array{event: string, ecommerce: array<string, mixed>}> $events
     *
     * @return array<string, mixed>
     */
    private static function only(string $name, array $events): array
    {
        $found = self::named($name, $events);
        self::assertCount(1, $found, $name);

        return $found[0];
    }

    /**
     * @param array<string, mixed> $ecommerce
     *
     * @return list<array<string, mixed>>
     */
    private static function items(array $ecommerce): array
    {
        /** @var list<array<string, mixed>> $items */
        $items = $ecommerce['items'];

        return $items;
    }
}
