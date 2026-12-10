<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Tests\Support\FakesCatalogApi;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ContentSecurityPolicyTest extends WebTestCase
{
    use FakesCatalogApi;

    /**
     * Google Fonts recevait l'adresse IP de chaque visiteur avant tout choix (B35) : Montserrat et Exo 2 sont
     * servies par la boutique, et la politique n'autorise plus ni Google Fonts ni picsum.photos (B13).
     */
    public function testPagesLoadNoResourceFromGoogleFonts(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/connexion');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('link[href*="fonts.googleapis.com"]');
        self::assertSelectorNotExists('link[href*="fonts.gstatic.com"]');
        self::assertSelectorExists('link[rel="stylesheet"][href*="/assets/vendor/@fontsource-variable/montserrat/"]');
        $policy = (string) $client->getResponse()->headers->get('Content-Security-Policy');
        foreach (['fonts.googleapis.com', 'fonts.gstatic.com', 'picsum.photos'] as $host) {
            self::assertStringNotContainsString($host, $policy);
        }
    }

    /**
     * Montserrat, plus large que la police de secours, fait passer la barre des catégories sur deux lignes : arrivée
     * après le premier affichage, elle décalait toute la page (CLS de 0,403 mesuré par Lighthouse). Préchargées, les
     * deux polices principales sont là dès le premier affichage.
     */
    public function testMainFontsArePreloaded(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/connexion');

        foreach (['montserrat-latin-wght-normal', 'exo-2-latin-wght-normal'] as $font) {
            self::assertSelectorExists(sprintf('head link[rel="preload"][as="font"][type="font/woff2"][crossorigin][href*="%s"]', $font));
        }
    }

    /** Le bandeau de consentement est servi par la boutique : plus aucun domaine d'Axeptio dans la politique. */
    public function testConsentPlatformNeedsNoThirdPartyDomain(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/connexion');

        self::assertStringNotContainsString('axept', (string) $client->getResponse()->headers->get('Content-Security-Policy'));
    }

    /**
     * GA4 envoie ses mesures à region1.google-analytics.com depuis l'Union européenne, à www.google-analytics.com
     * ailleurs : la politique suit la liste de Google pour Analytics sans fonction publicitaire (B35). Les signaux
     * Google et la publicité (doubleclick, googlesyndication) restent bloqués, le bandeau ne les demande pas.
     */
    public function testAnalyticsMeasuresFromAnyRegionWithoutAdvertisingHosts(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/connexion');

        $policy = (string) $client->getResponse()->headers->get('Content-Security-Policy');
        foreach (['https://*.google-analytics.com', 'https://analytics.google.com', 'https://*.analytics.google.com'] as $host) {
            self::assertContains($host, self::sourcesOf($policy, 'connect-src'));
        }
        self::assertContains('https://*.google-analytics.com', self::sourcesOf($policy, 'img-src'));
        foreach (['doubleclick', 'googlesyndication'] as $advertising) {
            self::assertStringNotContainsString($advertising, $policy);
        }
    }

    /**
     * Les flux Turbo ajoutent des scripts, comme celui qui referme la fenêtre modale après l'ajout d'une
     * adresse. Leur réponse n'a pas le nonce de la page : Turbo les signe avec celui de la balise
     * <meta name="csp-nonce">. Chromium accepte déjà un script inséré par le DOM grâce à 'strict-dynamic',
     * mais la spécification CSP3 ne prévoit pas cette exception pour le code inline (vérifié le 7 octobre
     * 2026 sur une page servant la politique de production).
     */
    public function testPagesGiveTurboTheNonceOfTheirPolicy(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/fr/connexion');

        self::assertResponseIsSuccessful();
        preg_match("/'nonce-([^']+)'/", (string) $client->getResponse()->headers->get('Content-Security-Policy'), $policy);
        $meta = $crawler->filter('meta[name="csp-nonce"]');
        self::assertCount(1, $meta);
        self::assertSame($policy[1] ?? null, $meta->attr('content'));
    }

    /**
     * Une iframe que frame-src n'autorise pas est bloquée, avec une erreur dans la console, même dans un
     * <noscript> : Turbo analyse les pages qu'il charge sans JavaScript (DOMParser), et le contenu des
     * <noscript> devient de vrais éléments à chaque navigation (vérifié le 7 octobre 2026).
     */
    public function testFramesOfThePageAreAllowedByThePolicy(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/connexion');

        preg_match('/frame-src ([^;]*)/', (string) $client->getResponse()->headers->get('Content-Security-Policy'), $directive);
        $sources = preg_split('/\s+/', trim($directive[1] ?? ''), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        preg_match_all('/<iframe\b[^>]*\bsrc="([^"]+)"/', (string) $client->getResponse()->getContent(), $frames);

        $blocked = array_filter(
            $frames[1],
            static fn (string $src): bool => [] === array_filter($sources, static fn (string $source): bool => str_starts_with($src, $source)),
        );

        self::assertSame([], array_values($blocked));
    }

    /**
     * Les images du catalogue viennent de l'origine de l'API (CatalogImageUrl), celle de production comme celle
     * d'un poste de développement (http://localhost:3000) : img-src doit l'autoriser, sinon le navigateur les bloque.
     */
    public function testCatalogueImagesAreAllowedByThePolicy(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $this->apiHasProduct($slug);

        $client->request('GET', '/fr/produits/'.$slug);

        preg_match('/img-src ([^;]*)/', (string) $client->getResponse()->headers->get('Content-Security-Policy'), $directive);
        $sources = preg_split('/\s+/', trim($directive[1] ?? ''), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        preg_match_all('/<img\b[^>]*\bsrc="(https?:[^"]+)"/', (string) $client->getResponse()->getContent(), $images);

        $blocked = array_filter(
            $images[1],
            static fn (string $src): bool => [] === array_filter($sources, static fn (string $source): bool => str_starts_with($src, $source.'/')),
        );

        self::assertNotSame([], $images[1]);
        self::assertSame([], array_values($blocked));
    }

    /** @return list<string> les sources d'une directive de la politique */
    private static function sourcesOf(string $policy, string $directive): array
    {
        foreach (explode(';', $policy) as $part) {
            $sources = preg_split('/\s+/', trim($part)) ?: [];
            if ($directive === array_shift($sources)) {
                return $sources;
            }
        }

        return [];
    }
}
