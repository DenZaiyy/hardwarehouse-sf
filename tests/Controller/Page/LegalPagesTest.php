<?php

declare(strict_types=1);

namespace App\Tests\Controller\Page;

use App\Entity\Carrier;
use App\Tests\Support\CreatesShopEntities;
use App\Tests\Support\FakesCatalogApi;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pages légales et d'information, en français et en anglais : chacune répond, porte les mentions qu'on attend d'elle et
 * son titre dans l'onglet, et le pied de page comme l'inscription y mènent.
 */
final class LegalPagesTest extends WebTestCase
{
    use CreatesShopEntities;
    use FakesCatalogApi;

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function pages(): iterable
    {
        yield 'fr : mentions légales' => ['/fr/mentions-legales', 'Mentions légales', ['Kevin Grischko', 'OVH SAS', '2 rue Kellermann', 'support@hardwarehouse.fr', 'boutique fictive', 'Twemoji', 'CC BY 4.0', 'SIL Open Font License']];
        yield 'fr : CGV' => ['/fr/cgv', 'Conditions générales de vente', ['quatorze jours', 'L221-18', 'L217-3', 'formulaire de rétractation', 'société fictive']];
        yield 'fr : CGU' => ['/fr/cgu', "Conditions générales d'utilisation", ['douze caractères', 'Avis clients']];
        yield 'fr : confidentialité' => ['/fr/confidentialite', 'Politique de confidentialité', ['Brevo', 'Stripe', 'CNIL', 'Gérer les cookies', 'L123-22']];
        yield 'fr : à propos' => ['/fr/a-propos', 'À propos', ['Concepteur Développeur']];
        yield 'fr : livraison' => ['/fr/livraison', 'Expédition et livraison', ['L216-4', 'statut Expédié']];
        yield 'fr : retours' => ['/fr/retours', 'Retours et échanges', ['quatorze jours', 'garantie légale de conformité']];
        yield 'en : legal notice' => ['/en/legal-notice', 'Legal notice', ['Kevin Grischko', 'OVH SAS', '2 rue Kellermann', 'support@hardwarehouse.fr', 'French version is authoritative', 'Twemoji', 'CC BY 4.0', 'SIL Open Font License']];
        yield 'en : terms of sale' => ['/en/terms-of-sale', 'Terms of sale', ['fourteen days', 'L221-18', 'L217-3', 'withdrawal form', 'company being fictitious']];
        yield 'en : terms of use' => ['/en/terms-of-use', 'Terms of use', ['twelve characters', 'Customer reviews']];
        yield 'en : privacy' => ['/en/privacy', 'Privacy policy', ['Brevo', 'Stripe', 'CNIL', 'Manage cookies', 'L123-22']];
        yield 'en : about' => ['/en/about', 'About', ['Concepteur Développeur']];
        yield 'en : shipping' => ['/en/shipping', 'Shipping and delivery', ['L216-4', 'Shipped status']];
        yield 'en : returns' => ['/en/returns', 'Returns and exchanges', ['fourteen days', 'legal guarantee of conformity']];
    }

    /**
     * @param list<string> $mentions
     */
    #[DataProvider('pages')]
    public function testPageAnswersWithItsTitleAndMentions(string $url, string $heading, array $mentions): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', $url);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('main h1', $heading);
        self::assertPageTitleSame($heading.' - HardWareHouse');
        $text = $crawler->filter('main')->text();
        foreach ($mentions as $mention) {
            self::assertStringContainsString($mention, $text);
        }
    }

    public function testShippingPageListsTheCarriersWithTheirDescriptionAndPriceIncludingTax(): void
    {
        $client = static::createClient();
        $carrier = (new Carrier())->setName('Transporteur '.bin2hex(random_bytes(3)))->setDescription('<div>Livré en 48 h</div>')->setPrice('5.90');
        $this->entityManager()->persist($carrier);
        $this->entityManager()->flush();

        $client->request('GET', '/fr/livraison');

        self::assertSelectorTextContains('main table', (string) $carrier->getName());
        self::assertSelectorTextContains('main table', '5,90');
        // La description vient de l'éditeur de texte de l'administration, en HTML : ses balises ne s'affichent pas
        self::assertSelectorTextContains('main table', 'Livré en 48 h');
        self::assertSelectorTextNotContains('main table', '<div>');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function footers(): iterable
    {
        yield 'fr' => ['/fr', ['/fr/mentions-legales', '/fr/cgv', '/fr/cgu', '/fr/confidentialite', '/fr/a-propos', '/fr/livraison', '/fr/retours', '/fr/retractation']];
        yield 'en' => ['/en', ['/en/legal-notice', '/en/terms-of-sale', '/en/terms-of-use', '/en/privacy', '/en/about', '/en/shipping', '/en/returns', '/en/withdrawal']];
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('footers')]
    public function testFooterLeadsToEveryLegalPage(string $home, array $paths): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', $home);

        self::assertCount(0, $crawler->filter('footer a[href=""]'));
        foreach ($paths as $path) {
            self::assertGreaterThan(0, $crawler->filter(\sprintf('footer a[href$="%s"]', $path))->count(), $path);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function withdrawalLinks(): iterable
    {
        yield 'CGV' => ['/fr/cgv', '/fr/retractation'];
        yield 'retours' => ['/fr/retours', '/fr/retractation'];
        yield 'terms of sale' => ['/en/terms-of-sale', '/en/withdrawal'];
        yield 'returns' => ['/en/returns', '/en/withdrawal'];
    }

    /** La fonction de rétractation en ligne (article L221-21) est liée là où le droit de rétractation est expliqué. */
    #[DataProvider('withdrawalLinks')]
    public function testLegalPageLinksTheWithdrawalFunction(string $page, string $withdrawal): void
    {
        $client = static::createClient();

        $crawler = $client->request('GET', $page);

        self::assertGreaterThan(0, $crawler->filter(\sprintf('main a[href$="%s"]', $withdrawal))->count());
    }

    /** @return iterable<string, array{string, string}> */
    public static function registrationPages(): iterable
    {
        yield 'fr' => ['/fr/inscription', '/fr/cgu'];
        yield 'en' => ['/en/register', '/en/terms-of-use'];
    }

    #[DataProvider('registrationPages')]
    public function testRegistrationCheckboxLinksToTheTermsOfUse(string $registration, string $termsOfUse): void
    {
        $client = static::createClient();

        $client->request('GET', $registration);

        self::assertSelectorExists(\sprintf('form label a[href$="%s"][target="_blank"]', $termsOfUse));
    }
}
