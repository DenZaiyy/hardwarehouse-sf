<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Service\Payment\RefundFailedException;
use App\Service\Payment\RefundGateway;

/**
 * Passerelle de remboursement des tests : aucun appel à Stripe. Elle garde les remboursements demandés et peut refuser
 * le prochain. État statique, comme ApiMockResponseFactory : le noyau redémarre entre deux requêtes d'un test.
 */
final class FakeRefundGateway implements RefundGateway
{
    /** @var list<array{string, string}> paiement et clé d'idempotence de chaque remboursement demandé */
    public static array $refunds = [];

    private static ?string $failure = null;

    public static function reset(): void
    {
        self::$refunds = [];
        self::$failure = null;
    }

    public static function refuseNext(string $reason): void
    {
        self::$failure = $reason;
    }

    public function refund(string $paymentIntentId, string $idempotencyKey): string
    {
        if (null !== self::$failure) {
            $reason = self::$failure;
            self::$failure = null;

            throw new RefundFailedException($reason);
        }

        self::$refunds[] = [$paymentIntentId, $idempotencyKey];

        return 're_fake_'.\count(self::$refunds);
    }
}
