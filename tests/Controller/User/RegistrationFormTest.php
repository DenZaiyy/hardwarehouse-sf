<?php

declare(strict_types=1);

namespace App\Tests\Controller\User;

use App\Form\RegistrationFormType;
use App\Service\CspNonceService;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RegistrationFormTest extends WebTestCase
{
    public function testRegistrationPageUsesTheMockupWording(): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', '/fr/inscription');

        self::assertSelectorTextSame('h1', 'Créez votre compte');
        self::assertSelectorTextSame('label[for="registration_form_avatar"]', 'Image de profil (facultatif)');
        self::assertSelectorTextContains('#registration-form', '12 à 32 caractères, dont au moins une majuscule');
        self::assertSelectorExists('input[data-toggle-password-visible-label-value="Afficher"]');
        self::assertSelectorTextSame('#registration-form button[type="submit"]', 'Créer mon compte');
        // Formats acceptés dans la zone de dépôt, une seule fois, et liés au champ pour les lecteurs d'écran
        self::assertSelectorTextContains('.dropzone-placeholder', 'Formats acceptés : JPG, PNG ou WEBP');
        self::assertCount(1, $crawler->filter('#registration_form_avatar_help'));
        self::assertSelectorExists('#registration_form_avatar[aria-describedby="registration_form_avatar_help"]');
    }

    public function testRefusedTermsAreExplained(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr/inscription');

        $client->submitForm('Créer mon compte', [
            'registration_form[username]' => 'jdupont',
            'registration_form[email]' => 'jean.dupont@example.com',
            'registration_form[plainPassword][first]' => 'PasswordTest168!',
            'registration_form[plainPassword][second]' => 'PasswordTest168!',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#registration-form', "Vous devez accepter les conditions générales d'utilisation.");
    }

    public function testAvatarThatIsNotAnImageIsRefusedWithAMessage(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/fr/inscription');

        $form = $crawler->selectButton('Créer mon compte')->form([
            'registration_form[username]' => 'avatar-'.bin2hex(random_bytes(3)),
            'registration_form[email]' => 'avatar-'.bin2hex(random_bytes(3)).'@example.com',
            'registration_form[plainPassword][first]' => 'PasswordTest168!',
            'registration_form[plainPassword][second]' => 'PasswordTest168!',
        ]);
        $form['registration_form[agreeTerms]']->tick();
        $textFile = (string) tempnam(sys_get_temp_dir(), 'avatar');
        file_put_contents($textFile, "Ceci n'est pas une image.");
        $form['registration_form[avatar]']->upload($textFile);

        // Sans contrainte sur le champ, le service d'envoi levait une exception : erreur 500 au lieu d'un message
        $client->submit($form);
        unlink($textFile);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#registration-form', 'Choisissez une image au format JPG, PNG ou WEBP.');
    }

    public function testCaptchaScriptsCarryTheCspNonce(): void
    {
        static::createClient();
        // La CSP n'autorise que les scripts portant le nonce de la requête (script-src 'nonce-…' 'strict-dynamic')
        $nonce = static::getContainer()->get(CspNonceService::class)->generate();

        $form = static::getContainer()->get('form.factory')->create(RegistrationFormType::class);

        self::assertSame($nonce, $form->get('captcha')->getConfig()->getOption('script_nonce_csp'));
    }

    public function testPageDoesNotLoadAnUnsignedCaptchaScript(): void
    {
        $client = static::createClient();

        $client->request('GET', '/fr/inscription');

        self::assertStringNotContainsString('recaptcha/api.js?render=', (string) $client->getResponse()->getContent());
    }
}
