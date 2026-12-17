<?php

declare(strict_types=1);

namespace App\Tests\Service\Newsletter;

use App\Service\Newsletter\InvalidSubscriberEmailException;
use App\Service\Newsletter\NewsletterSubscriber;
use App\Service\Newsletter\NewsletterUnavailableException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Inscription à la newsletter par la double confirmation de Brevo : Brevo envoie l'e-mail, garde la preuve du
 * consentement et n'ajoute le contact à la liste qu'après le clic.
 */
final class NewsletterSubscriberTest extends TestCase
{
    private const string BREVO = 'https://api.brevo.com/v3/';
    private const string CONFIRMATION = 'https://hardwarehouse.fr/fr/newsletter/confirmee';

    public function testSubscriptionAsksBrevoForADoubleOptIn(): void
    {
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return new MockResponse('{}', ['http_code' => 201]);
        }, self::BREVO);

        $this->subscriber($client)->subscribe('client@example.com');

        self::assertCount(1, $requests);
        [$method, $url, $options] = $requests[0];
        self::assertSame('POST', $method);
        self::assertSame('https://api.brevo.com/v3/contacts/doubleOptinConfirmation', $url);
        self::assertSame(['api-key: cle'], $options['normalized_headers']['api-key'] ?? null);
        self::assertSame(
            ['email' => 'client@example.com', 'includeListIds' => [7], 'templateId' => 2, 'redirectionUrl' => self::CONFIRMATION],
            json_decode((string) $options['body'], true),
        );
    }

    public function testEmptySuccessResponseIsASuccess(): void
    {
        $this->subscriber(new MockHttpClient(new MockResponse('', ['http_code' => 204]), self::BREVO))->subscribe('client@example.com');

        $this->addToAssertionCount(1);
    }

    public function testMissingKeyIsUnavailableWithoutCallingBrevo(): void
    {
        $client = new MockHttpClient(static fn (): never => throw new \LogicException('Brevo ne doit pas être appelé sans clé.'), self::BREVO);

        $this->expectException(NewsletterUnavailableException::class);
        $this->subscriber($client, '')->subscribe('client@example.com');
    }

    #[TestWith([500])]
    #[TestWith([401])]
    public function testBrevoErrorIsUnavailable(int $status): void
    {
        $client = new MockHttpClient(new MockResponse('{"code":"unauthorized","message":"Key not found"}', ['http_code' => $status]), self::BREVO);

        $this->expectException(NewsletterUnavailableException::class);
        $this->subscriber($client)->subscribe('client@example.com');
    }

    public function testTransportFailureIsUnavailable(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['error' => 'Connexion refusée']), self::BREVO);

        $this->expectException(NewsletterUnavailableException::class);
        $this->subscriber($client)->subscribe('client@example.com');
    }

    public function testAddressRefusedByBrevoIsInvalid(): void
    {
        $client = new MockHttpClient(new MockResponse('{"code":"invalid_parameter","message":"Invalid email address"}', ['http_code' => 400]), self::BREVO);

        $this->expectException(InvalidSubscriberEmailException::class);
        $this->subscriber($client)->subscribe('client@example');
    }

    /** La branche repose sur le message de Brevo : la journaliser, pour voir un refus qui ne viendrait pas de l'adresse. */
    public function testAddressRefusedByBrevoIsLogged(): void
    {
        $logger = new class() extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->levels[] = (string) $level;
            }
        };
        $client = new MockHttpClient(new MockResponse('{"code":"invalid_parameter","message":"Invalid email address"}', ['http_code' => 400]), self::BREVO);

        try {
            $this->subscriber($client, logger: $logger)->subscribe('client@example');
            self::fail('Une adresse refusée par Brevo doit le signaler.');
        } catch (InvalidSubscriberEmailException) {
        }

        self::assertSame(['error'], $logger->levels);
    }

    /** Les e-mails de confirmation partagent le quota quotidien de Brevo avec ceux des commandes : un plafond les borne. */
    public function testConfirmationEmailsAreCappedForTheWholeShop(): void
    {
        $calls = 0;
        $client = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse('', ['http_code' => 204]);
        }, self::BREVO);
        $subscriber = $this->subscriber($client, dailyCap: 2);
        $subscriber->subscribe('un@example.com');
        $subscriber->subscribe('deux@example.com');

        try {
            $subscriber->subscribe('trois@example.com');
            self::fail('Le plafond quotidien doit arrêter les envois.');
        } catch (NewsletterUnavailableException) {
        }

        self::assertSame(2, $calls);
    }

    public function testAlreadyKnownContactLooksLikeASuccess(): void
    {
        $client = new MockHttpClient(new MockResponse('{"code":"duplicate_parameter","message":"Contact already exist"}', ['http_code' => 400]), self::BREVO);

        $this->subscriber($client)->subscribe('client@example.com');

        $this->addToAssertionCount(1);
    }

    private function subscriber(MockHttpClient $client, string $apiKey = 'cle', ?LoggerInterface $logger = null, int $dailyCap = 50): NewsletterSubscriber
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturn(self::CONFIRMATION);
        $cap = new RateLimiterFactory(['id' => 'newsletter_global', 'policy' => 'fixed_window', 'limit' => $dailyCap, 'interval' => '1 day'], new InMemoryStorage());

        return new NewsletterSubscriber($client, $urls, $logger ?? new NullLogger(), $cap, $apiKey, 7, 2);
    }
}
