<?php

declare(strict_types=1);

namespace App\Tests\EventListener;

use App\Tests\Http\ApiMockResponseFactory;
use App\Tests\Support\FakesCatalogApi;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class SitemapTest extends WebTestCase
{
    use FakesCatalogApi;

    protected function tearDown(): void
    {
        $this->forgetApiResponses();
        parent::tearDown();
    }

    public function testProductSitemapCoversEveryPageOfTheCatalog(): void
    {
        $client = static::createClient();
        // Deux pages de produits : seule la première était lue
        ApiMockResponseFactory::respondWith('products', static function (array $query): array {
            $page = (int) ($query['page'] ?? 1);

            return [
                'data' => [self::productPayload('produit-page-'.$page)],
                'total' => 2,
                'meta' => ['page' => $page, 'limit' => 50, 'totalPages' => 2, 'hasNext' => 1 === $page, 'hasPrev' => 2 === $page],
            ];
        });

        $client->request('GET', '/sitemap.product.xml');

        self::assertResponseIsSuccessful();
        $sitemap = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('/fr/produits/produit-page-1', $sitemap);
        self::assertStringContainsString('/fr/produits/produit-page-2', $sitemap);
    }

    public function testPrivatePagesStayOutOfTheSitemap(): void
    {
        $client = static::createClient();

        $client->request('GET', '/sitemap.default.xml');

        self::assertResponseIsSuccessful();
        $sitemap = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('/fr/connexion', $sitemap);
        self::assertStringNotContainsString('/fr/deconnexion', $sitemap);
        self::assertStringNotContainsString('/fr/profile', $sitemap);
    }
}
