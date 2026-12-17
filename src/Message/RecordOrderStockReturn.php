<?php

declare(strict_types=1);

namespace App\Message;

/** Retour en stock d'une commande remboursée, enregistré par l'API du catalogue et traité par le worker. */
final readonly class RecordOrderStockReturn
{
    public function __construct(
        public string $orderReference,
    ) {
    }
}
