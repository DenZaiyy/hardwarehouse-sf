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

    public function testInStockFilterIsSentToTheApiForACategory(): void
    {
        $client = static::createClient();
        ApiMockResponseFactory::respondWith('categories/processeurs', ['id' => 'cat-processeurs', 'name' => 'Processeurs', 'slug' => 'processeurs', 'active' => true, 'productsCount' => 0]);

        $client->request('GET', '/fr/categories/processeurs?inStock=true');

        self::assertResponseIsSuccessful();
        self::assertSame('true', self::apiQueryOf('categories/processeurs/products')['inStock'] ?? null);
    }
}
