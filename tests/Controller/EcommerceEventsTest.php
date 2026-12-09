<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Http\ApiMockResponseFactory;
use App\Tests\Support\CreatesShopEntities;
use App\Tests\Support\FakesCatalogApi;
use App\Tests\Support\ReadsEcommerceEvents;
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
    use ReadsEcommerceEvents;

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

    public function testCategoryPageReportsItsList(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('categories/processeurs', ['id' => 'cat-processeurs', 'name' => 'Processeurs', 'slug' => 'processeurs', 'active' => true, 'productsCount' => 1]);
        ApiMockResponseFactory::respondWith('categories/processeurs/products', self::page([self::productPayload(self::newProductSlug())], 1, 12));

        $list = self::only('view_item_list', self::eventsOnPage($client->request('GET', '/fr/categories/processeurs')));

        self::assertSame('categorie-processeurs', $list['item_list_id']);
        self::assertSame(['Processeurs'], array_column(self::items($list), 'item_category'));
    }

    public function testBrandPageReportsItsList(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('brands/amd', ['id' => 'brand-amd', 'name' => 'AMD', 'slug' => 'amd', 'active' => true, 'productsCount' => 1]);
        ApiMockResponseFactory::respondWith('brands/amd/products', self::page([self::productPayload(self::newProductSlug())], 1, 2));

        $list = self::only('view_item_list', self::eventsOnPage($client->request('GET', '/fr/marques/amd')));

        self::assertSame('marque-amd', $list['item_list_id']);
        self::assertSame(['AMD'], array_column(self::items($list), 'item_brand'));
    }

    /** Filtre ou page suivante : la grille renvoyée en AJAX porte sa liste, et les positions suivent la page. */
    public function testCatalogueRefreshedByAjaxReportsItsList(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('products', self::page([self::productPayload(self::newProductSlug())], 2, 12));

        $client->request('GET', '/fr/produits?page=2', server: ['HTTP_X-Requested-With' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json']);

        /** @var array{productsHtml: string} $json */
        $json = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        $list = self::only('view_item_list', self::eventsOnPage(new Crawler($json['productsHtml'])));
        self::assertSame('catalogue', $list['item_list_id']);
        self::assertSame([12], array_column(self::items($list), 'index'));
    }

    public function testEmptyListReportsNothing(): void
    {
        $client = static::createClient();
        $this->apiListsProducts([]);

        self::assertSame([], self::named('view_item_list', self::eventsOnPage($client->request('GET', '/fr/produits'))));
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

    public function testAddedProductIsReportedOnceOnTheNextPage(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $productId = $this->apiHasProduct($slug);
        $this->addToCart($client, $slug);

        $added = self::only('add_to_cart', self::eventsOnPage($client->request('GET', '/fr/cart')));

        self::assertSame([$productId], array_column(self::items($added), 'item_id'));
        self::assertSame([1], array_column(self::items($added), 'quantity'));
        self::assertSame([], self::named('add_to_cart', self::eventsOnPage($client->request('GET', '/fr/cart'))));
    }

    public function testRefusedAdditionReportsNothing(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $this->apiHasProduct($slug, stock: 1);

        $client->submit($client->request('GET', '/fr/produits/'.$slug)->filter('form[action$="/cart/add"]')->form(), ['quantity' => '5']);

        self::assertSame([], self::named('add_to_cart', self::eventsOnPage($client->request('GET', '/fr/cart'))));
    }

    /** Ligne retirée par la diminution : ses données sont lues avant, l'événement garde le nom et le prix. */
    public function testRemovedProductIsReportedWithItsData(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $this->apiHasProduct($slug);
        $this->addToCart($client, $slug);
        $cart = $client->request('GET', '/fr/cart');

        $client->submit($cart->filter('form[action*="/cart/decrease/"]')->form());

        $removed = self::only('remove_from_cart', self::eventsOnPage($client->request('GET', '/fr/cart')));
        self::assertSame([449.9], array_column(self::items($removed), 'price'));
        self::assertNotSame([''], array_column(self::items($removed), 'item_name'));
        self::assertSame([], self::named('view_cart', self::eventsOnPage($client->request('GET', '/fr/cart'))));
    }

    /**
     * @param list<array<string, mixed>> $products
     *
     * @return array<string, mixed>
     */
    private static function page(array $products, int $page, int $limit): array
    {
        return ['data' => $products, 'total' => \count($products), 'meta' => ['page' => $page, 'limit' => $limit, 'totalPages' => $page, 'hasNext' => false, 'hasPrev' => $page > 1]];
    }

    private function addToCart(KernelBrowser $client, string $slug): void
    {
        $client->submit($client->request('GET', '/fr/produits/'.$slug)->filter('form[action$="/cart/add"]')->form());
    }
}
