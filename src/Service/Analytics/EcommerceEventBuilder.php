<?php

declare(strict_types=1);

namespace App\Service\Analytics;

use App\DTO\Api\Brands\BrandsProductsDto;
use App\DTO\Api\Categories\CategoryProductsDto;
use App\DTO\Api\Products\ProductDto;
use App\Entity\Order;
use App\Entity\OrderLine;

/**
 * Événements e-commerce recommandés par GA4, construits à partir des données de la boutique
 * (docs/2026-12-09-conception-suivi-ecommerce.md). Règles de Google : value est la somme de price × quantity, sans port
 * ni TVA, en euros. Les prix sont hors taxes, remise déduite. Aucune donnée personnelle : ni nom, ni e-mail, ni adresse.
 *
 * @phpstan-type EcommerceEvent array{event: string, ecommerce: array<string, mixed>}
 * @phpstan-type Item array{item_id: string, item_name: string, item_brand?: string, item_category?: string, price: float, discount?: float, quantity: int, index?: int}
 * @phpstan-type CartLine array{productId: string, quantity: int, category: string, brand: ?string, name: string, price_ht: float, effective_ht: float, discount_amount: ?float, promote: bool}
 */
final readonly class EcommerceEventBuilder
{
    private const string CURRENCY = 'EUR';

    /** @return EcommerceEvent */
    public function viewItem(ProductDto $product): array
    {
        return $this->event('view_item', [$this->productItem($product)]);
    }

    /**
     * @param list<ProductDto|CategoryProductsDto|BrandsProductsDto> $products produits du catalogue, d'une catégorie ou d'une marque
     * @param int                                                    $firstIndex position du premier produit (page suivante)
     * @param string|null                                            $category   catégorie de la liste, que ses produits ne portent pas
     *
     * @return EcommerceEvent
     */
    public function viewItemList(array $products, string $listId, string $listName, int $firstIndex = 0, ?string $category = null): array
    {
        $items = [];
        foreach ($products as $index => $product) {
            $items[] = $this->productItem($product, $category) + ['index' => $firstIndex + $index];
        }

        return $this->event('view_item_list', $items, ['item_list_id' => $listId, 'item_list_name' => $listName]);
    }

    /**
     * @param array<CartLine> $cart le panier de CartService::getCart()
     *
     * @return EcommerceEvent
     */
    public function viewCart(array $cart): array
    {
        return $this->event('view_cart', $this->cartItems($cart));
    }

    /**
     * @param array<CartLine> $cart
     *
     * @return EcommerceEvent
     */
    public function beginCheckout(array $cart): array
    {
        return $this->event('begin_checkout', $this->cartItems($cart));
    }

    /**
     * @param array<CartLine> $cart
     *
     * @return EcommerceEvent
     */
    public function addShippingInfo(array $cart, string $shippingTier): array
    {
        return $this->event('add_shipping_info', $this->cartItems($cart), ['shipping_tier' => $shippingTier]);
    }

    /**
     * @param array<CartLine> $cartLines lignes du panier, avec la quantité ajoutée
     *
     * @return EcommerceEvent
     */
    public function addToCart(array $cartLines): array
    {
        return $this->event('add_to_cart', $this->cartItems($cartLines));
    }

    /**
     * @param array<CartLine> $cartLines lignes du panier lues avant le retrait, avec la quantité retirée
     *
     * @return EcommerceEvent
     */
    public function removeFromCart(array $cartLines): array
    {
        return $this->event('remove_from_cart', $this->cartItems($cartLines));
    }

    /** @return EcommerceEvent */
    public function addPaymentInfo(Order $order): array
    {
        return $this->event('add_payment_info', $this->orderItems($order), ['payment_type' => $order->getPaymentMethod()->value]);
    }

    /**
     * La référence de la commande évite qu'un achat soit compté deux fois. value vaut le sous-total hors taxes.
     *
     * @return EcommerceEvent
     */
    public function purchase(Order $order): array
    {
        return [
            'event' => 'purchase',
            'ecommerce' => [
                'transaction_id' => (string) $order->getReference(),
                'currency' => self::CURRENCY,
                'value' => round((float) $order->getSubtotal(), 2),
                'tax' => round((float) $order->getTaxAmount(), 2),
                'shipping' => round((float) $order->getShippingAmount(), 2),
                'items' => $this->orderItems($order),
            ],
        ];
    }

    /**
     * @param list<Item>           $items
     * @param array<string, mixed> $parameters
     *
     * @return EcommerceEvent
     */
    private function event(string $name, array $items, array $parameters = []): array
    {
        $value = 0.0;
        foreach ($items as $item) {
            $value += $item['price'] * $item['quantity'];
        }

        return ['event' => $name, 'ecommerce' => ['currency' => self::CURRENCY, 'value' => round($value, 2)] + $parameters + ['items' => $items]];
    }

    /**
     * Même règle de prix que ProductSchemaBuilder : le prix remisé quand le produit est en promotion. La remise envoyée est
     * le montant déduit, car discountAmount de l'API peut être un pourcentage.
     *
     * @return Item
     */
    private function productItem(ProductDto|CategoryProductsDto|BrandsProductsDto $product, ?string $listCategory = null): array
    {
        $discountPrice = !$product instanceof BrandsProductsDto && $product->promote ? $product->discountPrice : null;

        return $this->item(
            $product->id,
            $product->name,
            $product->brand?->name,
            $product instanceof ProductDto ? ($product->category->name ?? $listCategory) : $listCategory,
            $discountPrice ?? $product->price,
            null !== $discountPrice ? $product->price - $discountPrice : null,
            1,
        );
    }

    /**
     * @param array<CartLine> $cartLines
     *
     * @return list<Item>
     */
    private function cartItems(array $cartLines): array
    {
        $items = [];
        foreach ($cartLines as $line) {
            $items[] = $this->item(
                $line['productId'],
                $line['name'],
                $line['brand'],
                $line['category'],
                $line['effective_ht'],
                $line['promote'] ? $line['price_ht'] - $line['effective_ht'] : null,
                $line['quantity'],
            );
        }

        return $items;
    }

    /** @return list<Item> */
    private function orderItems(Order $order): array
    {
        return array_values(array_map(fn (OrderLine $line): array => $this->item(
            (string) $line->getProductId(),
            (string) $line->getProductName(),
            $line->getProductBrand(),
            $line->getProductCategory(),
            (float) $line->getUnitPrice(),
            null,
            (int) $line->getQuantity(),
        ), $order->getOrderLines()->toArray()));
    }

    /** @return Item */
    private function item(string $id, string $name, ?string $brand, ?string $category, float $price, ?float $discount, int $quantity): array
    {
        $item = ['item_id' => $id, 'item_name' => $name];
        if (null !== $brand && '' !== $brand) {
            $item['item_brand'] = $brand;
        }
        if (null !== $category && '' !== $category) {
            $item['item_category'] = $category;
        }
        $item['price'] = round($price, 2);
        if (null !== $discount && $discount > 0) {
            $item['discount'] = round($discount, 2);
        }
        $item['quantity'] = $quantity;

        return $item;
    }
}
