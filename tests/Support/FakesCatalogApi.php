<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tests\Http\ApiMockResponseFactory;
use PHPUnit\Framework\Attributes\After;

/**
 * Décrit, test par test, ce que répond l'API du catalogue simulée (voir ApiMockResponseFactory).
 */
trait FakesCatalogApi
{
    /** Slug aléatoire : les lignes de panier d'un test ne se mélangent pas à celles d'un autre. */
    private static function newProductSlug(): string
    {
        return 'ryzen-7-7800x3d-'.bin2hex(random_bytes(4));
    }

    /**
     * L'API renvoie cette fiche pour le slug donné. L'identifiant, dérivé du slug, est celui
     * que reprend la ligne de panier : une fiche enregistrée deux fois garde le même produit.
     * Les prix sont hors taxe, comme dans l'API ; une remise passe par $discountPrice.
     *
     * @param list<array{name: string, type: string, value: string}> $attributes caractéristiques techniques
     * @param string                                                 $category   slug de la catégorie de l'API
     */
    private function apiHasProduct(string $slug, bool $active = true, int $stock = 3, array $attributes = [], float $price = 449.9, ?float $discountPrice = null, ?float $discountAmount = null, string $category = 'processeurs'): string
    {
        ApiMockResponseFactory::respondWith('products/'.$slug, self::productPayload($slug, $active, $stock, $attributes, $price, $discountPrice, $discountAmount, $category));

        return self::productId($slug);
    }

    private static function productId(string $slug): string
    {
        return substr(hash('sha256', $slug), 0, 24);
    }

    /**
     * La liste des produits ne contient que ces fiches (voir productPayload()).
     *
     * @param list<array<string, mixed>> $products
     */
    private function apiListsProducts(array $products): void
    {
        ApiMockResponseFactory::respondWith('products', [
            'data' => $products,
            'total' => \count($products),
            'meta' => ['page' => 1, 'limit' => 20, 'totalPages' => 1, 'hasNext' => false, 'hasPrev' => false],
        ]);
    }

    /**
     * @param list<array{name: string, type: string, value: string}> $attributes
     *
     * @return array<string, mixed> fiche produit telle que l'API la renvoie
     */
    private static function productPayload(string $slug, bool $active = true, int $stock = 3, array $attributes = [], float $price = 449.9, ?float $discountPrice = null, ?float $discountAmount = null, string $category = 'processeurs'): array
    {
        return [
            'id' => self::productId($slug),
            'name' => 'AMD Ryzen 7 7800X3D',
            'slug' => $slug,
            'price' => $price,
            'discountPrice' => $discountPrice,
            'discountAmount' => $discountAmount,
            'promote' => null !== $discountPrice,
            'active' => $active,
            // Chemin relatif, comme l'API l'enregistre après un envoi depuis le back-office (ImageUploadService)
            'thumbnail' => '/images/products/'.$slug.'/thumbnail.webp',
            'images' => [],
            'shortDescription' => 'Processeur 8 cœurs pour le jeu',
            'description' => 'Fiche produit de test',
            'category' => ['id' => 'cat-'.$category, 'name' => ucfirst($category), 'slug' => $category, 'active' => true, 'productsCount' => 1],
            'brand' => ['id' => 'brand-amd', 'name' => 'AMD', 'slug' => 'amd', 'active' => true, 'productsCount' => 1],
            'stock' => ['quantity' => $stock],
            'productAttributeValues' => array_map(static fn (int $index, array $attribute): array => [
                'id' => 'valeur-'.$index,
                'value' => $attribute['value'],
                'categoryAttribute' => [
                    'id' => 'attribut-categorie-'.$index,
                    'displayOrder' => $index,
                    'attribute' => ['id' => 'attribut-'.$index, 'name' => $attribute['name'], 'type' => $attribute['type']],
                ],
            ], array_keys($attributes), $attributes),
        ];
    }

    /**
     * L'API renvoie ces catégories actives (menu, filtres, accueil). Les champs absents prennent une valeur neutre.
     *
     * @param list<array{slug: string, name?: string, logo?: string|null, productsCount?: int}> $categories
     */
    private function apiListsCategories(array $categories): void
    {
        ApiMockResponseFactory::respondWith('categories', ['data' => array_map(
            static fn (array $category): array => $category + [
                'id' => 'categorie-'.$category['slug'],
                'name' => ucfirst($category['slug']),
                'active' => true,
                'productsCount' => 0,
                'logo' => null,
            ],
            $categories,
        )]);
    }

    /**
     * L'API renvoie ces marques actives.
     *
     * @param list<string> $names
     */
    private function apiListsBrands(array $names): void
    {
        ApiMockResponseFactory::respondWith('brands', ['data' => array_map(
            static fn (string $name): array => ['id' => 'marque-'.strtolower($name), 'name' => $name, 'slug' => strtolower($name), 'active' => true, 'productsCount' => 0],
            $names,
        )]);
    }

    /**
     * L'API renvoie ces remises (GET /discounts), telles quelles.
     *
     * @param list<array<string, mixed>> $discounts
     */
    private function apiListsDiscounts(array $discounts): void
    {
        ApiMockResponseFactory::respondWith('discounts', ['data' => $discounts]);
    }

    private function apiFailsOn(string $path, int $status = 503): void
    {
        ApiMockResponseFactory::respondWith($path, ['error' => 'Service Unavailable'], $status);
    }

    /**
     * Paramètres de la dernière requête envoyée à l'API sur ce chemin.
     *
     * @return array<int|string, mixed>
     */
    private static function apiQueryOf(string $path): array
    {
        $sent = array_values(array_filter(
            ApiMockResponseFactory::requests(),
            static fn (array $request): bool => str_ends_with('/'.$request['path'], '/'.$path),
        ));
        self::assertNotEmpty($sent, "Aucune requête envoyée à l'API sur $path");
        parse_str($sent[\count($sent) - 1]['query'], $query);

        return $query;
    }

    #[After]
    protected function forgetApiResponses(): void
    {
        ApiMockResponseFactory::reset();
    }
}
