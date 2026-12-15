<?php

declare(strict_types=1);

namespace App\DTO\Admin;

use App\Entity\Carrier;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Ce que l'administrateur saisit pour expédier une commande. Le numéro de suivi est fictif (boutique de démonstration),
 * mais obligatoire, et borné à la longueur de la colonne Shipment::$tracking_number.
 */
final class ShipOrderData
{
    public function __construct(
        #[Assert\NotNull]
        public ?Carrier $carrier = null,
        #[Assert\NotBlank]
        #[Assert\Length(max: 100)]
        public ?string $trackingNumber = null,
    ) {
    }
}
