<?php

declare(strict_types=1);

namespace App\Service\Newsletter;

/** La newsletter ne peut pas inscrire pour l'instant : clé absente (préproduction), Brevo injoignable ou en erreur. */
final class NewsletterUnavailableException extends \RuntimeException
{
}
