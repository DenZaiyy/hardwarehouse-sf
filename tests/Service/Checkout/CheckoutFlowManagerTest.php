<?php

declare(strict_types=1);

namespace App\Tests\Service\Checkout;

use App\DTO\Checkout\CheckoutState;
use App\Service\Checkout\CheckoutFlowManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutFlowManagerTest extends TestCase
{
    /**
     * Étapes complétées (identité, adresse, livraison), puis accès attendu (adresse, livraison, paiement).
     *
     * @return iterable<string, array{bool, bool, bool, bool, bool, bool}>
     */
    public static function progress(): iterable
    {
        yield 'rien de fait' => [false, false, false, false, false, false];
        yield 'identité' => [true, false, false, true, false, false];
        yield 'identité et adresse' => [true, true, false, true, true, false];
        yield 'tout' => [true, true, true, true, true, true];
        // Une livraison marquée sans adresse (action Live forgée) n'ouvre pas le paiement
        yield 'livraison sans adresse' => [true, false, true, true, false, false];
    }

    #[DataProvider('progress')]
    public function testEachStepNeedsThePreviousOnes(bool $identity, bool $address, bool $delivery, bool $toAddress, bool $toDelivery, bool $toPayment): void
    {
        $state = new CheckoutState(identityCompleted: $identity, addressCompleted: $address, deliveryCompleted: $delivery);
        $flow = new CheckoutFlowManager();

        self::assertTrue($flow->canAccessIdentityStep($state));
        self::assertSame($toAddress, $flow->canAccessAddressStep($state));
        self::assertSame($toDelivery, $flow->canAccessDeliveryStep($state));
        self::assertSame($toPayment, $flow->canAccessPaymentStep($state));
    }
}
