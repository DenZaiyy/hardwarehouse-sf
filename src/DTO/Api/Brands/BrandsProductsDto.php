<?php

namespace App\DTO\Api\Brands;

use App\DTO\Api\Products\ProductStockDto;

readonly class BrandsProductsDto
{
    public function __construct(
        public string $id,
        public string $name,
        public string $slug,
        public float $price,
        public bool $promote = false,
        public ?float $discountPrice = null,
        public ?float $discountAmount = null,
        public ?string $shortDescription = null,
        public ?string $thumbnail = null,
        public ?BrandDto $brand = null,
        public ?ProductStockDto $stock = null,
    ) {
    }
}
