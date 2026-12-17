<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\RateLimiterService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/** Trois inscriptions à la newsletter par heure et par adresse IP : la quatrième attend. */
final class NewsletterRateLimitTest extends KernelTestCase
{
    public function testFourthSubmissionWithinTheHourIsRefused(): void
    {
        $requestStack = static::getContainer()->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $requestStack->push(Request::create('/fr/newsletter', 'POST', server: ['REMOTE_ADDR' => '198.51.100.'.random_int(1, 254)]));
        $rateLimiter = static::getContainer()->get(RateLimiterService::class);
        self::assertInstanceOf(RateLimiterService::class, $rateLimiter);

        for ($attempt = 1; $attempt <= 3; ++$attempt) {
            self::assertTrue($rateLimiter->checkNewsletter(), 'Essai '.$attempt);
        }

        self::assertFalse($rateLimiter->checkNewsletter());
    }
}
