<?php

declare(strict_types=1);

namespace App\Twig\Runtime;

use App\Form\NewsletterSubscriptionType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\RuntimeExtensionInterface;

final readonly class NewsletterExtensionRuntime implements RuntimeExtensionInterface
{
    public function __construct(
        private FormFactoryInterface $formFactory,
        private UrlGeneratorInterface $urls,
    ) {
    }

    /** Le formulaire de la newsletter, nommé par variante du pied de page : des identifiants distincts dans la page. */
    public function newsletterForm(string $variant): FormView
    {
        return $this->formFactory
            ->createNamed('newsletter_'.$variant, NewsletterSubscriptionType::class, null, ['action' => $this->urls->generate('newsletter.subscribe')])
            ->createView();
    }
}
