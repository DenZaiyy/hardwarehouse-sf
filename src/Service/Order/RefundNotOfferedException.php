<?php

declare(strict_types=1);

namespace App\Service\Order;

/**
 * L'administration ne rembourse qu'une commande payée pas encore partie, ou une rétractation : une commande expédiée ou
 * livrée passe d'abord par la rétractation du client, une commande remboursée ne se rembourse plus.
 */
final class RefundNotOfferedException extends \DomainException
{
}
