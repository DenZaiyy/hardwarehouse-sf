<?php

declare(strict_types=1);

namespace App\Twig\Extension;

use App\Twig\Runtime\EcommerceExtensionRuntime;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class EcommerceExtension extends AbstractExtension
{
    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('ecommerce_events', [EcommerceExtensionRuntime::class, 'events']),
            new TwigFunction('ecommerce_view_item_list', [EcommerceExtensionRuntime::class, 'viewItemList']),
        ];
    }
}
