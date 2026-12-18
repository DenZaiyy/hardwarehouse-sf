<?php

declare(strict_types=1);

namespace App\DTO\Newsletter;

use Symfony\Component\Validator\Constraints as Assert;

/** Inscription à la newsletter : l'adresse, et un champ piège que seul un robot remplit. */
final class NewsletterSubscriptionData
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Email]
        #[Assert\Length(max: 180)]
        public ?string $email = null,
        public ?string $website = null,
    ) {
    }
}
