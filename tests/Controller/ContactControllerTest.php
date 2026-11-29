<?php

namespace App\Tests\Controller;

use App\Form\Contact\ContactFormType;
use App\Service\CspNonceService;
use App\Service\MailerService;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Mime\Email;

final class ContactControllerTest extends WebTestCase
{
    private const array VALID_MESSAGE = [
        'contact_form[name]' => 'Jean Dupont',
        'contact_form[email]' => 'jean.dupont@example.com',
        'contact_form[subject]' => 'Suivi de ma commande',
        'contact_form[message]' => 'Bonjour, où en est ma commande ?',
    ];

    public function testIndex(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr/contact');

        self::assertResponseIsSuccessful();
    }

    public function testPageShowsTranslatedLabelsInBothLanguages(): void
    {
        $client = static::createClient();

        // Les clés contact.form.* n'existaient pas : la page affichait les clés brutes
        $client->request('GET', '/fr/contact');
        self::assertSelectorTextSame('label[for="contact_form_name"]', 'Nom');
        self::assertSelectorTextSame('form[name="contact_form"] button[type="submit"]', 'Envoyer le message');
        self::assertStringNotContainsString('contact.form.', (string) $client->getResponse()->getContent());

        $client->request('GET', '/en/contact');
        self::assertSelectorTextSame('label[for="contact_form_name"]', 'Name');
        self::assertStringNotContainsString('contact.form.', (string) $client->getResponse()->getContent());
    }

    public function testCaptchaScriptCarriesTheCspNonce(): void
    {
        static::createClient();
        // La CSP n'exécute que les scripts portant le nonce de la requête : sans lui, aucun jeton reCAPTCHA n'était
        // produit, et la contrainte Recaptcha3 refusait chaque message en production
        $nonce = static::getContainer()->get(CspNonceService::class)->generate();

        $form = static::getContainer()->get('form.factory')->create(ContactFormType::class);

        self::assertSame($nonce, $form->get('captcha')->getConfig()->getOption('script_nonce_csp'));
    }

    public function testPageDoesNotLoadASecondCaptchaScript(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/contact');

        // Le script ajouté à la main (clé du site en dur) doublait celui du formulaire
        self::assertStringNotContainsString('recaptcha/api.js?render=', (string) $client->getResponse()->getContent());
    }

    public function testInvalidMessageAnswers422WithTheErrors(): void
    {
        $client = static::createClient();
        $form = $this->contactForm($client);

        $client->submit($form);

        // Sans 422, Turbo n'affiche pas la réponse d'un formulaire invalide
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="contact_form"]', 'Cette valeur ne doit pas être vide.');
    }

    public function testMessageIsSentAndConfirmed(): void
    {
        $client = static::createClient();
        $form = $this->contactForm($client, self::VALID_MESSAGE);

        $client->submit($form);

        self::assertResponseRedirects('/fr/contact');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        // Vers la boîte de l'administrateur, et non vers l'adresse d'expédition
        self::assertEmailAddressContains($email, 'to', (string) $_SERVER['ADMIN_EMAIL']);
        // Le visiteur en adresse de réponse seulement : un expéditeur hors du domaine de la boutique est refusé
        // par le serveur d'envoi ou rejeté par les contrôles SPF et DMARC du destinataire
        self::assertEmailAddressContains($email, 'reply-to', 'jean.dupont@example.com');
        self::assertSame((string) $_SERVER['FROM_EMAIL'], $email->getFrom()[0]->getAddress());
        $client->followRedirect();
        self::assertSelectorTextContains('#flash-messages', 'Votre message a bien été envoyé.');
    }

    public function testRefusedSendingShowsAnErrorInsteadOfASuccess(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        // Le service d'envoi journalisait l'échec du transport sans le signaler : le visiteur lisait un succès
        $mailer = $this->createStub(MailerService::class);
        $mailer->method('sendTemplatedEmail')->willReturn(false);
        static::getContainer()->set(MailerService::class, $mailer);
        $form = $this->contactForm($client, self::VALID_MESSAGE);

        $client->submit($form);
        $client->followRedirect();

        self::assertSelectorTextContains('#flash-messages', "Votre message n'a pas pu être envoyé.");
    }

    public function testFailedSendingShowsAGenericMessageOnly(): void
    {
        $client = static::createClient();
        // Le double du service d'envoi doit survivre à la seconde requête
        $client->disableReboot();
        $mailer = $this->createStub(MailerService::class);
        $mailer->method('sendTemplatedEmail')->willThrowException(new \RuntimeException('Connexion refusée par smtp.interne.example:587'));
        static::getContainer()->set(MailerService::class, $mailer);
        $form = $this->contactForm($client, self::VALID_MESSAGE);

        $client->submit($form);
        $client->followRedirect();

        // Le message de l'exception était affiché au visiteur : il ne doit jamais sortir du journal
        self::assertSelectorTextContains('#flash-messages', "Votre message n'a pas pu être envoyé.");
        self::assertStringNotContainsString('smtp.interne.example', (string) $client->getResponse()->getContent());
    }

    /**
     * @param array<string, string> $values
     */
    private function contactForm(KernelBrowser $client, array $values = []): Form
    {
        return $client->request('GET', '/fr/contact')->filter('form[name="contact_form"]')->form($values);
    }
}
