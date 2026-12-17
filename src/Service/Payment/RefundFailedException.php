<?php

declare(strict_types=1);

namespace App\Service\Payment;

/** Le prestataire de paiement refuse le remboursement : rien n'est enregistré côté boutique. */
final class RefundFailedException extends \RuntimeException
{
}
