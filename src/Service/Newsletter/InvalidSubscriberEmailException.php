<?php

declare(strict_types=1);

namespace App\Service\Newsletter;

/** Brevo refuse l'adresse : le client doit la corriger. */
final class InvalidSubscriberEmailException extends \RuntimeException
{
}
