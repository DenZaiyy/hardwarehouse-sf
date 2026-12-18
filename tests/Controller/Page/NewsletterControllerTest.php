<?php

declare(strict_types=1);

namespace App\Tests\Controller\Page;

use App\Tests\Http\ApiMockResponseFactory;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Form;

/**
 * Inscription à la newsletter depuis le pied de page : la double confirmation est confiée à Brevo, le même message
 * répond à toute adresse, et ni le champ piège ni une adresse invalide n'atteignent Brevo.
 */
final class NewsletterControllerTest extends WebTestCase
{
    private const string BREVO_PATH = 'v3/contacts/doubleOptinConfirmation';
    private const string SUBSCRIBED = "Si cette adresse n'est pas déjà inscrite, un e-mail de confirmation vient de partir.";

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    #[Before]
    #[After]
    public function forgetBrevo(): void
    {
        ApiMockResponseFactory::reset();
    }

    public function testDesktopFormAsksBrevoAndComesBack(): void
    {
        ApiMockResponseFactory::respondWith('contacts/doubleOptinConfirmation', [], 201);

        $this->client->submit($this->footerForm('desktop', ' client@example.com '));

        self::assertResponseRedirects('/fr');
        $requests = $this->brevoRequests();
        self::assertCount(1, $requests);
        $body = json_decode((string) ($requests[0]['options']['body'] ?? ''), true);
        self::assertIsArray($body);
        self::assertSame('client@example.com', $body['email'] ?? null);
        self::assertSame('http://localhost/fr/newsletter/confirmee', $body['redirectionUrl'] ?? null);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', self::SUBSCRIBED);
    }

    public function testMobileFormWorksToo(): void
    {
        ApiMockResponseFactory::respondWith('contacts/doubleOptinConfirmation', [], 201);

        $this->client->submit($this->footerForm('mobile', 'client@example.com'));

        self::assertResponseRedirects('/fr');
        self::assertCount(1, $this->brevoRequests());
    }

    public function testHoneypotNeverReachesBrevo(): void
    {
        $form = $this->footerForm('desktop', 'robot@example.com');
        $form['newsletter_desktop[website]'] = 'https://spam.example';

        $this->client->submit($form);

        self::assertResponseRedirects('/fr');
        self::assertCount(0, $this->brevoRequests());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', self::SUBSCRIBED);
    }

    public function testInvalidEmailIsRefused(): void
    {
        $this->client->submit($this->footerForm('desktop', 'pas-un-email'));

        self::assertCount(0, $this->brevoRequests());
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', "Cette adresse e-mail n'est pas valide.");
    }

    public function testUnavailableBrevoSaysSo(): void
    {
        ApiMockResponseFactory::respondWith('contacts/doubleOptinConfirmation', ['code' => 'internal_error', 'message' => 'Erreur'], 500);

        $this->client->submit($this->footerForm('desktop', 'client@example.com'));

        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'La newsletter est indisponible pour le moment.');
    }

    public function testRefererFromAnotherSiteComesBackHome(): void
    {
        $form = $this->footerForm('desktop', 'client@example.com');

        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), [], ['HTTP_REFERER' => 'https://exemple.test/']);

        self::assertResponseRedirects('/fr');
        self::assertCount(0, $this->brevoRequests());
    }

    public function testEnglishPageSendsTheEnglishConfirmationAddress(): void
    {
        ApiMockResponseFactory::respondWith('contacts/doubleOptinConfirmation', [], 201);
        $form = $this->client->request('GET', '/en')->filter('form[name="newsletter_desktop"]')->form();
        $form['newsletter_desktop[email]'] = 'client@example.com';

        $this->client->submit($form);

        $requests = $this->brevoRequests();
        self::assertCount(1, $requests);
        $body = json_decode((string) ($requests[0]['options']['body'] ?? ''), true);
        self::assertIsArray($body);
        self::assertSame('http://localhost/en/newsletter/confirmed', $body['redirectionUrl'] ?? null);
    }

    /** parse_url() lit l'hôte après la barre oblique inverse, un navigateur l'hôte avant : comparer l'origine entière. */
    public function testBackslashRefererComesBackHome(): void
    {
        $form = $this->footerForm('desktop', 'client@example.com');

        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), [], ['HTTP_REFERER' => 'https://evil.example\\@localhost/']);

        self::assertResponseRedirects('/fr');
    }

    /** Article 13 du RGPD : informer au moment de la collecte, avec un lien vers la politique de confidentialité. */
    public function testFormTellsHowTheAddressIsUsed(): void
    {
        $page = $this->client->request('GET', '/fr');

        foreach (['mobile', 'desktop'] as $variant) {
            // La couleur des liens du pied de page (text-blue-300) : la couleur globale des liens est celle de son fond
            self::assertCount(1, $page->filter(\sprintf('form[name="newsletter_%s"] a.text-blue-300[href$="/fr/confidentialite"]', $variant)), $variant);
        }
    }

    public function testMissingCsrfTokenIsRefused(): void
    {
        $form = $this->footerForm('desktop', 'client@example.com');
        $values = $form->getPhpValues();
        unset($values['newsletter_desktop']['_token']);

        $this->client->request('POST', $form->getUri(), $values);

        self::assertCount(0, $this->brevoRequests());
    }

    public function testFooterRendersBothFormsWithDistinctIds(): void
    {
        $page = $this->client->request('GET', '/fr');

        self::assertCount(1, $page->filter('#newsletter_mobile_email'));
        self::assertCount(1, $page->filter('#newsletter_desktop_email'));
    }

    public function testConfirmationPageInBothLanguages(): void
    {
        $this->client->request('GET', '/fr/newsletter/confirmee');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Inscription confirmée');

        $this->client->request('GET', '/en/newsletter/confirmed');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main h1', 'Subscription confirmed');
    }

    private function footerForm(string $variant, string $email): Form
    {
        $form = $this->client->request('GET', '/fr')->filter(\sprintf('form[name="newsletter_%s"]', $variant))->form();
        $form[\sprintf('newsletter_%s[email]', $variant)] = $email;

        return $form;
    }

    /** @return list<array{method: string, path: string, query: string, options: array<string, mixed>}> */
    private function brevoRequests(): array
    {
        return array_values(array_filter(ApiMockResponseFactory::requests(), static fn (array $request): bool => self::BREVO_PATH === $request['path']));
    }
}
