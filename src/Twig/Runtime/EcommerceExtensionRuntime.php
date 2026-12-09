<?php

declare(strict_types=1);

namespace App\Twig\Runtime;

use App\DTO\Api\Brands\BrandsProductsDto;
use App\DTO\Api\Categories\CategoryProductsDto;
use App\DTO\Api\Products\ProductDto;
use App\Service\Analytics\EcommerceEventBuilder;
use App\Service\Analytics\EcommerceEventQueue;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * Événements e-commerce rendus par les gabarits (docs/2026-12-09-conception-suivi-ecommerce.md).
 *
 * @phpstan-import-type EcommerceEvent from EcommerceEventBuilder
 */
final readonly class EcommerceExtensionRuntime implements RuntimeExtensionInterface
{
    public function __construct(
        private EcommerceEventBuilder $builder,
        private EcommerceEventQueue $queue,
    ) {
    }

    /**
     * Ceux qui attendaient dans la session, puis ceux de la page : les premiers se sont produits avant elle (au retour
     * de Stripe, add_payment_info précède purchase). La file est vidée.
     *
     * @param list<EcommerceEvent> $pageEvents
     *
     * @return list<EcommerceEvent>
     */
    public function events(array $pageEvents = []): array
    {
        return [...$this->queue->pull(), ...$pageEvents];
    }

    /**
     * @param iterable<ProductDto|CategoryProductsDto|BrandsProductsDto> $products
     *
     * @return EcommerceEvent
     */
    public function viewItemList(iterable $products, string $listId, string $listName, int $firstIndex = 0, ?string $category = null): array
    {
        return $this->builder->viewItemList(\is_array($products) ? array_values($products) : iterator_to_array($products, false), $listId, $listName, $firstIndex, $category);
    }
}
