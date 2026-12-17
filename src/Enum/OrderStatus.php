<?php

namespace App\Enum;

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

enum OrderStatus: string implements TranslatableInterface
{
    case PENDING = 'PENDING';
    case CONFIRMED = 'CONFIRMED';
    case PROCESSING = 'PROCESSING';
    case SHIPPED = 'SHIPPED';
    case DELIVERED = 'DELIVERED';
    case CANCELLED = 'CANCELLED';
    // Le client s'est rétracté (article L221-21) : la commande attend son remboursement, après le retour du colis
    case WITHDRAWAL_REQUESTED = 'WITHDRAWAL_REQUESTED';
    case REFUNDED = 'REFUNDED';

    /** Payée : la facture existe ou peut être émise. Une rétractation reste payée jusqu'au remboursement. */
    public function isPaid(): bool
    {
        return \in_array($this, [self::CONFIRMED, self::PROCESSING, self::SHIPPED, self::DELIVERED, self::WITHDRAWAL_REQUESTED], true);
    }

    /** Étapes du suivi d'une commande payée (préparation, expédition, livraison), avant toute rétractation. */
    public function inFulfillment(): bool
    {
        return \in_array($this, [self::CONFIRMED, self::PROCESSING, self::SHIPPED, self::DELIVERED], true);
    }

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return match ($this) {
            self::PENDING => $translator->trans('orderStatus.pending.label', locale: $locale),
            self::CONFIRMED => $translator->trans('orderStatus.confirmed.label', locale: $locale),
            self::PROCESSING => $translator->trans('orderStatus.processing.label', locale: $locale),
            self::SHIPPED => $translator->trans('orderStatus.shipped.label', locale: $locale),
            self::DELIVERED => $translator->trans('orderStatus.delivered.label', locale: $locale),
            self::CANCELLED => $translator->trans('orderStatus.cancelled.label', locale: $locale),
            self::WITHDRAWAL_REQUESTED => $translator->trans('orderStatus.withdrawalRequested.label', locale: $locale),
            self::REFUNDED => $translator->trans('orderStatus.refunded.label', locale: $locale),
        };
    }
}
