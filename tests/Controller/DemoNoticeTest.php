<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Projet d'examen : rien n'est vendu, aucun visiteur ne doit croire à une vraie boutique. */
final class DemoNoticeTest extends WebTestCase
{
    public function testEveryPageSaysItIsAnExamProjectAndStaysOutOfSearchEngines(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/connexion');

        self::assertSelectorTextContains('#demo-banner', 'Site de démonstration réalisé pour un examen');
        // Les moteurs de recherche y envoyaient de vrais visiteurs, qui s'inscrivaient
        self::assertSelectorExists('meta[name="robots"][content="noindex, nofollow"]');
    }

    public function testRegistrationSaysTheAccountIsOnlyForTesting(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/inscription');

        self::assertSelectorTextContains('#registration-demo-notice', 'votre compte sert uniquement à tester le site');
    }
}
