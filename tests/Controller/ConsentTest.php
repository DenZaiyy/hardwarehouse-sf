<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Consentement aux traceurs (B35) : aucun script Google avant l'accord du visiteur. Le mode consentement de Google
 * est refusé par défaut, et seul le bandeau servi par la boutique (assets/consent.js) charge Tag Manager, après
 * l'accord pour la mesure d'audience.
 */
final class ConsentTest extends WebTestCase
{
    public function testGoogleConsentIsDeniedBeforeAnything(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/fr/connexion');

        self::assertResponseIsSuccessful();
        $first = $crawler->filter('head script')->first();
        self::assertNotEmpty($first->attr('nonce'));
        $script = $first->text();
        self::assertStringContainsString("gtag('consent', 'default'", $script);
        foreach (['analytics_storage', 'ad_storage', 'ad_user_data', 'ad_personalization'] as $signal) {
            self::assertStringContainsString($signal.": 'denied'", $script);
        }
        self::assertStringContainsString('wait_for_update: 500', $script);
    }

    public function testBannerTextsFollowThePageLanguage(): void
    {
        $client = static::createClient();

        $french = $this->config($client->request('GET', '/fr/connexion')->filter('#consent-config')->text());
        $english = $this->config($client->request('GET', '/en/login')->filter('#consent-config')->text());

        self::assertSame('fr', $french['locale']);
        self::assertSame('GTM-TEST', $french['gtmId']);
        self::assertSame('Nous respectons votre vie privée', $french['translation']['consentModal']['title']);
        self::assertSame('Tout refuser', $french['translation']['consentModal']['acceptNecessaryBtn']);
        self::assertSame('en', $english['locale']);
        self::assertSame('We respect your privacy', $english['translation']['consentModal']['title']);
    }

    public function testTagManagerWaitsForTheVisitorConsent(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/connexion');

        self::assertSelectorNotExists('script[src*="googletagmanager.com"]');
        self::assertStringNotContainsString('googletagmanager.com/gtm.js', (string) $client->getResponse()->getContent());
    }

    public function testFooterLetsTheVisitorChangeTheirChoice(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/connexion');

        self::assertSelectorTextContains('footer a[data-consent-preferences]', 'Gérer les cookies');
    }

    /** @return array{locale: string, gtmId: string, translation: array<string, array<string, mixed>>} */
    private function config(string $json): array
    {
        /** @var array{locale: string, gtmId: string, translation: array<string, array<string, mixed>>} $config */
        $config = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return $config;
    }
}
