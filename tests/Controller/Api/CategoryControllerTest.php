<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Tests\Http\ApiMockResponseFactory;
use App\Tests\Support\FakesCatalogApi;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CategoryControllerTest extends WebTestCase
{
    use FakesCatalogApi;

    public function testCategoriesPageIsDisplayedWhenTheApiFails(): void
    {
        $client = static::createClient();
        $this->apiFailsOn('categories');

        $client->request('GET', '/fr/categories');

        self::assertResponseIsSuccessful();
    }

    public function testUnknownCategoryPageIsNotFound(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/categories/categorie-inconnue');

        self::assertResponseStatusCodeSame(404);
    }

    public function testCategoriesPageSpeaksThePageLanguage(): void
    {
        $client = static::createClient();
        $this->apiListsCategories([['slug' => 'processeurs']]);

        $client->request('GET', '/fr/categories');
        self::assertSelectorTextContains('h1', 'Liste des catégories');
        self::assertPageTitleContains('Catégories');

        $client->request('GET', '/en/categories');
        self::assertSelectorTextContains('h1', 'Categories');
        self::assertPageTitleContains('Categories');
    }

    public function testCategoriesAreListedAsCardsWithoutTheirTechnicalIdentifiers(): void
    {
        $client = static::createClient();
        $this->apiListsCategories([['slug' => 'processeurs', 'productsCount' => 12]]);

        $crawler = $client->request('GET', '/fr/categories');

        self::assertSelectorNotExists('table');
        // Dans la page : la barre des catégories de l'en-tête a aussi un lien vers chacune
        self::assertSelectorTextContains('main a[href$="/categories/processeurs"]', 'Processeurs');
        self::assertSelectorTextContains('main a[href$="/categories/processeurs"]', '12 produits');
        self::assertStringNotContainsString('categorie-processeurs', $crawler->filter('main')->text());
    }

    public function testCategoryPageTitlesItsProductsInThePageLanguage(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('categories/processeurs', ['id' => 'cat-processeurs', 'name' => 'Processeurs', 'slug' => 'processeurs', 'active' => true, 'productsCount' => 0]);

        $client->request('GET', '/en/categories/processeurs');

        self::assertSelectorTextContains('h1', 'Products - Processeurs');
    }

    public function testInStockFilterIsSentToTheApiForACategory(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('categories/processeurs', ['id' => 'cat-processeurs', 'name' => 'Processeurs', 'slug' => 'processeurs', 'active' => true, 'productsCount' => 0]);

        $client->request('GET', '/fr/categories/processeurs?inStock=true');

        self::assertResponseIsSuccessful();
        self::assertSame('true', self::apiQueryOf('categories/processeurs/products')['inStock'] ?? null);
    }
}
