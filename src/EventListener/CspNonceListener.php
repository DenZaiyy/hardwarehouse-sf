<?php

namespace App\EventListener;

use App\Service\Catalog\CatalogImageUrl;
use App\Service\CspNonceService;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

#[AsEventListener(event: 'kernel.request', priority: 10)]
#[AsEventListener(event: 'kernel.response')]
class CspNonceListener
{
    public function __construct(
        private readonly CspNonceService $nonceService,
        private readonly CatalogImageUrl $catalogImageUrl,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $this->nonceService->generate();
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $nonce = $this->nonceService->getNonce();
        if ('' === $nonce) {
            return;
        }

        // Origine des images du catalogue : https://api.hardwarehouse.fr en production, l'API locale en développement
        $catalogImages = $this->catalogImageUrl->origin();

        // Mesure d'audience : la liste de Google pour GA4 sans fonction publicitaire (region1.google-analytics.com
        // depuis l'Union européenne, www.google-analytics.com ailleurs). Les signaux Google et la publicité
        // (doubleclick, googlesyndication) restent bloqués : le bandeau ne demande que la mesure d'audience (B35)
        $response = $event->getResponse();
        $response->headers->set(
            'Content-Security-Policy',
            "default-src 'none'; ".
            "manifest-src 'self'; ".
            "script-src 'self' 'nonce-$nonce' 'strict-dynamic'; ".
            "style-src 'self' 'unsafe-inline' https://www.googletagmanager.com; ".
            "font-src 'self' data:; ".
            "img-src 'self' data: $catalogImages https://www.googletagmanager.com https://*.google-analytics.com; ".
            "connect-src 'self' https://www.googletagmanager.com https://*.google-analytics.com https://analytics.google.com https://*.analytics.google.com https://api.hardwarehouse.fr https://www.google.com/recaptcha/; ".
            'frame-src https://www.google.com/recaptcha/ https://recaptcha.google.com/recaptcha/; '.
            "form-action 'self'; ".
            "frame-ancestors 'none'; ".
            "base-uri 'self';"
        );
    }
}
