<?php

declare(strict_types=1);

namespace App\Tests\Service;

use App\Service\RateLimiterService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * La recherche d'une commande à rétracter est limitée à cinq essais par quart d'heure et par adresse IP : assez pour un
 * client qui se trompe, pas pour deviner une référence. Testée sur le service, dans une seule exécution : entre deux
 * requêtes d'un test fonctionnel, Symfony vide le cache en mémoire de la limite.
 */
final class WithdrawalRateLimitTest extends KernelTestCase
{
    public function testSixthLookupFromTheSameAddressIsRefused(): void
    {
        $requestStack = static::getContainer()->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $requestStack);
        $requestStack->push(Request::create('/fr/retractation', 'POST', server: ['REMOTE_ADDR' => '203.0.113.'.random_int(1, 254)]));
        $rateLimiter = static::getContainer()->get(RateLimiterService::class);
        self::assertInstanceOf(RateLimiterService::class, $rateLimiter);

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            self::assertTrue($rateLimiter->checkWithdrawal(), 'Essai '.$attempt);
        }

        self::assertFalse($rateLimiter->checkWithdrawal());
        self::assertGreaterThan(0, $rateLimiter->getRetryAfter());
    }
}
