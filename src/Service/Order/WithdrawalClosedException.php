<?php

declare(strict_types=1);

namespace App\Service\Order;

/** Rétractation refusée : délai passé, commande non payée, déjà rétractée ou remboursée. Rien n'est enregistré. */
final class WithdrawalClosedException extends \DomainException
{
}
