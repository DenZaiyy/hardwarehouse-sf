<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Entity\Order;
use App\Service\MailerService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class MailerServiceTest extends TestCase
{
    public function testRefusedTransportIsReportedInsteadOfASuccess(): void
    {
        $mailer = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willThrowException(new TransportException('Connection refused'));
        $service = $this->service($mailer);

        // L'échec était journalisé puis passé sous silence : les appelants croyaient l'e-mail parti
        self::assertFalse($service->sendTemplatedEmail('client@example.com', 'Sujet', 'emails/welcome.html.twig'));
        self::assertFalse($service->sendWelcomeMail('client@example.com'));
    }

    public function testPlusAddressReceivesTheOrderEmails(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send');
        $order = (new Order())->setCustomerEmail('prenom+boutique@example.com');

        // Adresse acceptée à l'inscription et à la commande : l'ancienne expression refusait le +, plus rien ne partait
        self::assertTrue($this->service($mailer)->sendWithdrawalAcknowledgment($order));
    }

    public function testWelcomeMailLinksToTheLoginPageFromTheShopAddress(): void
    {
        $sent = null;
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(static function (TemplatedEmail $email) use (&$sent): void {
            $sent = $email;
        });

        self::assertTrue($this->service($mailer)->sendWelcomeMail('client@example.com'));

        self::assertInstanceOf(TemplatedEmail::class, $sent);
        self::assertSame('noreply@shop.example', $sent->getFrom()[0]->getAddress());
        // L'ancien lien /login ne correspondait à aucune route : 404
        self::assertSame('https://shop.example/fr/connexion', $sent->getContext()['loginUrl']);
    }

    private function service(MailerInterface $mailer): MailerService
    {
        $router = $this->createStub(UrlGeneratorInterface::class);
        $router->method('generate')->willReturn('https://shop.example/fr/connexion');

        return new MailerService($mailer, new NullLogger(), $router, 'admin@shop.example', 'noreply@shop.example');
    }
}
