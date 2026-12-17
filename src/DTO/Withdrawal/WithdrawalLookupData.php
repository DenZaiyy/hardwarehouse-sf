<?php

declare(strict_types=1);

namespace App\DTO\Withdrawal;

use Symfony\Component\Validator\Constraints as Assert;

/** Ce que le client donne pour retrouver sa commande, avec ou sans compte : sa référence et l'e-mail utilisé. */
final class WithdrawalLookupData
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 100)]
        public ?string $reference = null,
        #[Assert\NotBlank]
        #[Assert\Email]
        public ?string $email = null,
    ) {
    }
}
