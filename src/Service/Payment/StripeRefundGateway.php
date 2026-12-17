<?php

declare(strict_types=1);

namespace App\Service\Payment;

use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Remboursement intégral d'un PaymentIntent par l'API de Stripe, avec une clé d'idempotence par commande. */
final readonly class StripeRefundGateway implements RefundGateway
{
    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        private string $stripeSecretKey,
    ) {
    }

    public function refund(string $paymentIntentId, string $idempotencyKey): string
    {
        if ('' === $paymentIntentId) {
            throw new RefundFailedException('Commande sans paiement Stripe : rien à rembourser.');
        }

        try {
            $refund = new StripeClient($this->stripeSecretKey)->refunds->create(
                ['payment_intent' => $paymentIntentId],
                ['idempotency_key' => $idempotencyKey],
            );
        } catch (ApiErrorException $e) {
            throw new RefundFailedException($e->getMessage(), 0, $e);
        }

        if (\in_array($refund->status, ['failed', 'canceled'], true)) {
            throw new RefundFailedException(\sprintf('Stripe a refusé le remboursement %s (%s).', $refund->id, $refund->status));
        }

        return $refund->id;
    }
}
