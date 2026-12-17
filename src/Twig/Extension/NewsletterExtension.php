<?php

declare(strict_types=1);

namespace App\Twig\Extension;

use App\Twig\Runtime\NewsletterExtensionRuntime;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

class NewsletterExtension extends AbstractExtension
{
    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('newsletter_form', [NewsletterExtensionRuntime::class, 'newsletterForm']),
        ];
    }
}
