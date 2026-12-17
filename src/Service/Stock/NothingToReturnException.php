<?php

declare(strict_types=1);

namespace App\Service\Stock;

/** L'API refuse un retour qui ne compense aucune sortie de stock de la commande (sortie refusée faute de stock). */
final class NothingToReturnException extends \RuntimeException
{
}
