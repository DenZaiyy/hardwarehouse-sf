<?php

declare(strict_types=1);

namespace App\Service\Order;

/**
 * Stripe a remboursé, mais la boutique n'a pas pu l'enregistrer (statut, avoir, retour du stock) : l'identifiant du
 * remboursement accompagne l'erreur, pour que l'administrateur le retrouve dans Stripe. Le webhook charge.refunded
 * reprend l'enregistrement une fois la cause corrigée.
 */
final class RefundNotRecordedException extends \RuntimeException
{
    public function __construct(
        public readonly string $refundId,
        string $message,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
