<?php

declare(strict_types=1);

namespace App\Tests\Service;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoApiTransport;
use Symfony\Component\Mailer\Transport;

/**
 * La production envoie ses e-mails par l'API de Brevo (MAILER_DSN=brevo+api://${BREVO_API_KEY}@default) : le pont doit
 * être installé, sinon le DSN serait refusé au premier envoi.
 */
final class BrevoMailerBridgeTest extends TestCase
{
    public function testBrevoApiDsnBuildsTheBrevoTransport(): void
    {
        self::assertInstanceOf(BrevoApiTransport::class, Transport::fromDsn('brevo+api://cle@default'));
    }
}
