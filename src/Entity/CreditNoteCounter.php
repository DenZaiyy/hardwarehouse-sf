<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Dernier numéro d'avoir attribué pour une année, comme InvoiceCounter pour les factures : incrémenté dans la
 * transaction qui crée l'avoir, la numérotation reste sans rupture.
 */
#[ORM\Entity]
#[ORM\Table(name: 'credit_note_counter')]
class CreditNoteCounter
{
    #[ORM\Column]
    private int $lastNumber = 0;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column]
        private int $year,
    ) {
    }

    public function getYear(): int
    {
        return $this->year;
    }

    public function getLastNumber(): int
    {
        return $this->lastNumber;
    }
}
