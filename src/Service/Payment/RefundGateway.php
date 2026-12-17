<?php

declare(strict_types=1);

namespace App\Service\Payment;

/** Remboursement d'un paiement chez le prestataire : Stripe en production, une passerelle factice dans les tests. */
interface RefundGateway
{
    /**
     * Rembourse intégralement un paiement.
     *
     * @param string $idempotencyKey une clé par commande : rejouée, la même demande ne rembourse pas deux fois
     *
     * @return string identifiant du remboursement chez le prestataire
     *
     * @throws RefundFailedException si le prestataire refuse le remboursement
     */
    public function refund(string $paymentIntentId, string $idempotencyKey): string;
}
