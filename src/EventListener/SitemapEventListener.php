<?php

namespace App\EventListener;

use App\DTO\Api\Brands\BrandDto;
use App\DTO\Api\Categories\CategoryDto;
use App\DTO\Api\Products\ProductDto;
use App\Service\ApiService;
use Presta\SitemapBundle\Event\SitemapPopulateEvent;
use Presta\SitemapBundle\Service\UrlContainerInterface;
use Presta\SitemapBundle\Sitemap\Url\GoogleMultilangUrlDecorator;
use Presta\SitemapBundle\Sitemap\Url\UrlConcrete;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AsEventListener(event: SitemapPopulateEvent::class, method: 'onSitemapPopulate')]
readonly class SitemapEventListener
{
    private const int PAGE_SIZE = 50;
    // Borne de sécurité : une API qui annoncerait toujours une page suivante ne bloque pas la génération
    private const int MAX_PAGES = 100;

    public function __construct(
        private ApiService $apiService,
    ) {
    }

    public function onSitemapPopulate(SitemapPopulateEvent $event): void
    {
        // Seule la section demandée est remplie (null pour toutes, comme presta:sitemaps:dump)
        $section = $event->getSection();
        $urls = $event->getUrlContainer();
        $router = $event->getUrlGenerator();

        if (null === $section || 'product' === $section) {
            foreach ($this->allPages('products', ProductDto::class) as $product) {
                $this->addLocalizedUrl($urls, $router, 'product.show', $product->getSlug(), 'product');
            }
        }

        if (null === $section || 'brand' === $section) {
            foreach ($this->allPages('brands', BrandDto::class) as $brand) {
                $this->addLocalizedUrl($urls, $router, 'brand.show', $brand->getSlug(), 'brand');
            }
        }

        if (null === $section || 'category' === $section) {
            foreach ($this->apiService->fetchAll('categories', CategoryDto::class) as $category) {
                $this->addLocalizedUrl($urls, $router, 'category.show', $category->getSlug(), 'category');
            }
        }
    }

    /**
     * Toutes les pages d'une liste de l'API : lire la première seule laissait hors du sitemap le catalogue au-delà
     * de 50 produits.
     *
     * @template T of object
     *
     * @param class-string<T> $dtoClass
     *
     * @return \Generator<int, T>
     */
    private function allPages(string $endpoint, string $dtoClass): \Generator
    {
        $page = 1;
        do {
            $result = $this->apiService->fetchPaginated($endpoint, $dtoClass, ['limit' => self::PAGE_SIZE, 'page' => $page]);
            foreach ($result['data'] as $item) {
                yield $item;
            }
            ++$page;
        } while ($result['meta']->hasNext && $page <= self::MAX_PAGES);
    }

    private function addLocalizedUrl(UrlContainerInterface $urls, UrlGeneratorInterface $router, string $route, string $slug, string $section): void
    {
        $url = new GoogleMultilangUrlDecorator(new UrlConcrete($router->generate($route, ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL)));
        $url->addLink($router->generate($route.'.en', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL), 'en');
        $url->addLink($router->generate($route.'.fr', ['slug' => $slug], UrlGeneratorInterface::ABSOLUTE_URL), 'fr');

        $urls->addUrl($url, $section);
    }
}
