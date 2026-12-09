<?php

declare(strict_types=1);

namespace App\Tests\Service\Analytics;

use App\DTO\Api\Brands\BrandDto;
use App\DTO\Api\Categories\CategoryDto;
use App\DTO\Api\Products\ProductDto;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Service\Analytics\EcommerceEventBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Événements e-commerce de GA4 (docs/2026-12-09-conception-suivi-ecommerce.md) : montants hors taxes, TVA et port à
 * part, aucune donnée personnelle.
 */
final class EcommerceEventBuilderTest extends TestCase
{
    public function testViewItemSendsThePriceWithoutTax(): void
    {
        $product = new ProductDto(
            id: 'prod-1',
            name: 'AMD Ryzen 7 7800X3D',
            slug: 'amd-ryzen-7-7800x3d',
            price: 449.9,
            discountPrice: 399.9,
            discountAmount: 50.0,
            promote: true,
            category: new CategoryDto('cat-1', 'Processeurs', 'processeurs', true, 1),
            brand: new BrandDto('brand-amd', 'AMD', 'amd', true, 1),
        );

        $event = (new EcommerceEventBuilder())->viewItem($product);

        self::assertSame('view_item', $event['event']);
        self::assertSame('EUR', $event['ecommerce']['currency']);
        self::assertSame(399.9, $event['ecommerce']['value']);
        self::assertEquals([[
            'item_id' => 'prod-1',
            'item_name' => 'AMD Ryzen 7 7800X3D',
            'item_brand' => 'AMD',
            'item_category' => 'Processeurs',
            'price' => 399.9,
            'discount' => 50.0,
            'quantity' => 1,
        ]], $event['ecommerce']['items']);
    }

    /** La remise de l'API peut être un pourcentage : l'événement envoie le montant déduit, en euros hors taxes. */
    public function testPercentageDiscountIsSentAsAnAmount(): void
    {
        $product = new ProductDto(id: 'prod-1', name: 'Processeur', slug: 'processeur', price: 449.9, discountPrice: 404.91, discountAmount: 10.0, promote: true);
        $line = ['price_ht' => 449.9, 'effective_ht' => 404.91, 'discount_amount' => 10.0, 'promote' => true] + self::cartLine('prod-1', 'Processeur', 404.91, 1);

        $builder = new EcommerceEventBuilder();

        self::assertSame([44.99], array_column($builder->viewItem($product)['ecommerce']['items'], 'discount'));
        self::assertSame([44.99], array_column($builder->viewCart(['prod-1' => $line])['ecommerce']['items'], 'discount'));
    }

    public function testCartEventsSumTheirItems(): void
    {
        $cart = [
            'p1' => self::cartLine('p1', 'Carte mère', 100.0, 2),
            'p2' => self::cartLine('p2', 'Ventirad', 50.0, 1),
        ];

        $event = (new EcommerceEventBuilder())->viewCart($cart);

        self::assertSame('view_cart', $event['event']);
        self::assertSame(250.0, $event['ecommerce']['value']);
        self::assertSame([2, 1], array_column($event['ecommerce']['items'], 'quantity'));
        self::assertSame(['ASUS', 'ASUS'], array_column($event['ecommerce']['items'], 'item_brand'));
    }

    public function testPurchaseKeepsTaxAndShippingApart(): void
    {
        $event = (new EcommerceEventBuilder())->purchase(self::order());

        self::assertSame('purchase', $event['event']);
        self::assertSame('HWH-TEST-0001', $event['ecommerce']['transaction_id']);
        self::assertSame(374.92, $event['ecommerce']['value']);
        self::assertSame(74.98, $event['ecommerce']['tax']);
        self::assertSame(9.9, $event['ecommerce']['shipping']);
        self::assertEquals([[
            'item_id' => 'prod-1',
            'item_name' => 'AMD Ryzen 7 7800X3D',
            'item_brand' => 'AMD',
            'item_category' => 'Processeurs',
            'price' => 374.92,
            'quantity' => 1,
        ]], $event['ecommerce']['items']);
    }

    public function testPurchaseSendsNoPersonalData(): void
    {
        $json = (string) json_encode((new EcommerceEventBuilder())->purchase(self::order()));

        foreach (['jean.dupont@example.com', 'Jean Dupont'] as $personal) {
            self::assertStringNotContainsString($personal, $json);
        }
    }

    private static function order(): Order
    {
        $order = (new Order())
            ->setReference('HWH-TEST-0001')
            ->setSubtotal('374.92')
            ->setTaxAmount('74.98')
            ->setShippingAmount('9.90')
            ->setCustomerEmail('jean.dupont@example.com')
            ->setUserFullNameSnapshot('Jean Dupont');
        $order->addOrderLine((new OrderLine())
            ->setProductId('prod-1')
            ->setProductName('AMD Ryzen 7 7800X3D')
            ->setProductBrand('AMD')
            ->setProductCategory('Processeurs')
            ->setUnitPrice('374.92')
            ->setQuantity(1));

        return $order;
    }

    /** @return array{productId: string, quantity: int, category: string, brand: ?string, name: string, price_ht: float, effective_ht: float, discount_amount: ?float, promote: bool} */
    private static function cartLine(string $productId, string $name, float $priceHt, int $quantity): array
    {
        return [
            'productId' => $productId,
            'quantity' => $quantity,
            'category' => 'Composants',
            'brand' => 'ASUS',
            'name' => $name,
            'price_ht' => $priceHt,
            'effective_ht' => $priceHt,
            'discount_amount' => null,
            'promote' => false,
        ];
    }
}
