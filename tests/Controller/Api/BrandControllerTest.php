<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Tests\Http\ApiMockResponseFactory;
use App\Tests\Support\FakesCatalogApi;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class BrandControllerTest extends WebTestCase
{
    use FakesCatalogApi;

    public function testBrandsPageSpeaksThePageLanguage(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('brands', ['data' => [], 'total' => 0, 'meta' => ['page' => 1, 'limit' => 20, 'totalPages' => 0, 'hasNext' => false, 'hasPrev' => false]]);

        $client->request('GET', '/fr/marques');
        self::assertSelectorTextContains('h1', 'Liste des marques');

        $client->request('GET', '/en/brands');
        self::assertSelectorTextContains('h1', 'Brands');
        self::assertPageTitleContains('Brands');
    }

    public function testBrandsAreListedAsCardsWithoutTheirTechnicalIdentifiers(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('brands', ['data' => [
            ['id' => '6650f0c2a1b2c3d4e5f60718', 'name' => 'AMD', 'slug' => 'amd', 'active' => true, 'productsCount' => 3, 'logo' => 'https://picsum.photos/200/200?random=1'],
            ['id' => '6650f0c2a1b2c3d4e5f60719', 'name' => 'Intel', 'slug' => 'intel', 'active' => true, 'productsCount' => 2, 'logo' => '/images/brands/intel/logo.webp'],
        ], 'total' => 2, 'meta' => ['page' => 1, 'limit' => 10, 'totalPages' => 1, 'hasNext' => false, 'hasPrev' => false]]);

        $crawler = $client->request('GET', '/fr/marques');

        self::assertSelectorNotExists('table');
        // Photo de démonstration externe écartée, logo téléversé dans l'API affiché
        self::assertSelectorNotExists('main a[href$="/marques/amd"] img');
        self::assertSelectorExists('main a[href$="/marques/intel"] img');
        self::assertSelectorTextContains('main a[href$="/marques/amd"]', 'AMD');
        self::assertSelectorTextContains('main a[href$="/marques/amd"]', '3 produits');
        self::assertStringNotContainsString('6650f0c2a1b2c3d4e5f60718', $crawler->filter('main')->text());
    }

    public function testBrandPageShowsProductCardsWithTheirPriceIncludingTax(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('brands/amd', ['id' => 'brand-amd', 'name' => 'AMD', 'slug' => 'amd', 'active' => true, 'productsCount' => 1]);
        $slug = self::newProductSlug();
        ApiMockResponseFactory::respondWith('brands/amd/products', [
            'data' => [self::productPayload($slug, price: 400.0)],
            'total' => 1,
            'meta' => ['page' => 1, 'limit' => 12, 'totalPages' => 1, 'hasNext' => false, 'hasPrev' => false],
        ]);

        $client->request('GET', '/fr/marques/amd');

        self::assertSelectorNotExists('table');
        self::assertSelectorExists(\sprintf('[data-filter-grid] a[href$="/produits/%s"]', $slug));
        self::assertSelectorTextContains('[data-filter-grid]', '480,00');
        self::assertSame('12', self::apiQueryOf('brands/amd/products')['limit'] ?? null);
    }

    public function testUnknownBrandPageIsNotFound(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/marques/marque-inconnue');

        self::assertResponseStatusCodeSame(404);
    }
}
