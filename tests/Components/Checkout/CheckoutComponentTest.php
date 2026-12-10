<?php

declare(strict_types=1);

namespace App\Tests\Components\Checkout;

use App\DTO\Checkout\CheckoutState;
use App\Entity\Carrier;
use App\Entity\Order;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Enum\PaymentMethod;
use App\Service\StripeService;
use App\Tests\Support\CreatesShopEntities;
use App\Tests\Support\FakesCatalogApi;
use App\Tests\Support\ReadsEcommerceEvents;
use Doctrine\ORM\EntityManagerInterface;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * Les contraintes des objets du tunnel s'appliquent bien aux actions du composant : une saisie
 * invalide est refusée (422) et le composant se réaffiche avec les erreurs au lieu d'enregistrer.
 */
final class CheckoutComponentTest extends WebTestCase
{
    use CreatesShopEntities;
    use FakesCatalogApi;
    use ReadsEcommerceEvents;
    use InteractsWithLiveComponents;

    private const array IDENTITY = ['firstName' => 'Jean', 'lastName' => 'Dupont', 'email' => 'jean.dupont@example.com'];
    private const array ADDRESS = [
        'label' => 'Domicile',
        'firstName' => 'Jean',
        'lastName' => 'Dupont',
        'address1' => '12 rue des Essais',
        'postcode' => '68100',
        'city' => 'Mulhouse',
        'country' => 'FR',
    ];

    public function testValidGuestIdentityIsAccepted(): void
    {
        $checkout = $this->guestCheckout();

        $checkout->submitForm(['checkout' => self::IDENTITY], 'saveGuest');

        self::assertTrue($checkout->response()->isSuccessful());
    }

    public function testGuestWithAPasswordGetsAnAccountAndIsLoggedIn(): void
    {
        $checkout = $this->guestCheckout();
        $email = 'nouveau-client-'.bin2hex(random_bytes(4)).'@example.com';

        $checkout->submitForm(['checkout' => ['email' => $email, 'password' => 'MotDePasse-2026!'] + self::IDENTITY], 'saveGuest');

        $user = $this->entityManager()->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);
        self::assertSame('Jean Dupont', $user->getUsername());
        self::assertFalse($user->isVerified());
        // Connecté dans la foulée, comme après l'inscription : la commande rejoindra son compte
        self::assertStringContainsString('Connecté', $checkout->render()->crawler()->text());
        self::assertEmailCount(1);
    }

    public function testGuestPasswordTypedBeforeTheOtherFieldsStillCreatesTheAccount(): void
    {
        $checkout = $this->guestCheckout();
        $email = 'nouveau-client-'.bin2hex(random_bytes(4)).'@example.com';

        // Saisie champ par champ, comme dans le navigateur : chaque changement relance un rendu du composant,
        // et un champ mot de passe revient vide au rendu. Le compte n'était pas créé, sans aucun message.
        $checkout->set('checkout.password', 'MotDePasse-2026!');
        foreach (['email' => $email] + self::IDENTITY as $field => $value) {
            $checkout->set('checkout.'.$field, $value);
        }
        $checkout->call('saveGuest');

        self::assertInstanceOf(User::class, $this->entityManager()->getRepository(User::class)->findOneBy(['email' => $email]));
    }

    public function testGuestAccountFollowsThePasswordPolicy(): void
    {
        $checkout = $this->guestCheckout();

        $this->expectException(UnprocessableEntityHttpException::class);
        $checkout->submitForm(['checkout' => ['password' => 'faible'] + self::IDENTITY], 'saveGuest');
    }

    public function testGuestCannotCreateASecondAccountForTheSameEmail(): void
    {
        $checkout = $this->guestCheckout();
        $existing = $this->createUser();

        $this->expectException(UnprocessableEntityHttpException::class);
        $checkout->submitForm(['checkout' => ['email' => $existing->getEmail(), 'password' => 'MotDePasse-2026!'] + self::IDENTITY], 'saveGuest');
    }

    public function testMalformedGuestEmailIsRejected(): void
    {
        $checkout = $this->guestCheckout();

        $this->expectException(UnprocessableEntityHttpException::class);
        $checkout->submitForm(['checkout' => ['email' => 'jean.dupont'] + self::IDENTITY], 'saveGuest');
    }

    public function testGuestAddressIsSaved(): void
    {
        $checkout = $this->guestCheckout();
        $checkout->submitForm(['checkout' => self::IDENTITY], 'saveGuest');

        // Les étapes changent de type de formulaire : sous des noms différents, les champs de l'adresse
        // n'étaient plus reliés au composant et l'adresse arrivait vide sur le serveur
        $checkout->submitForm(['checkout' => self::ADDRESS], 'saveAddress');

        $summary = $checkout->render()->crawler()->text();
        self::assertStringContainsString('12 rue des Essais', $summary);
        self::assertStringContainsString('68100 Mulhouse', $summary);
    }

    public function testOverlongPostcodeIsRejected(): void
    {
        $checkout = $this->guestCheckout();
        $checkout->submitForm(['checkout' => self::IDENTITY], 'saveGuest');

        $this->expectException(UnprocessableEntityHttpException::class);
        $checkout->submitForm(['checkout' => ['postcode' => '68100-68100'] + self::ADDRESS], 'saveAddress');
    }

    public function testGuestIdentityFormIsLabelledInFrench(): void
    {
        $form = $this->guestCheckout()->render()->crawler()->filter('form');

        self::assertSame('Prénom', $form->filter('label[for="checkout_firstName"]')->text());
        self::assertSame('Nom', $form->filter('label[for="checkout_lastName"]')->text());
        self::assertSame('E-mail', $form->filter('label[for="checkout_email"]')->text());
        // Civilité facultative : M. ou Mme, sans la case « None » qu'ajoute un choix non obligatoire
        self::assertSame(['M.', 'Mme'], $form->filter('input[name="checkout[title]"] + label')->each(static fn (Crawler $label): string => $label->text()));
    }

    public function testAddressFormListsCountriesByName(): void
    {
        $checkout = $this->guestCheckout();
        $checkout->submitForm(['checkout' => self::IDENTITY], 'saveGuest');

        $form = $checkout->render()->crawler()->filter('form');

        self::assertSame('Code postal', $form->filter('label[for="checkout_postcode"]')->text());
        $countries = $form->filter('#checkout_country option')->each(static fn (Crawler $option): string => $option->text());
        self::assertContains('France', $countries);
        self::assertContains('Royaume-Uni', $countries);
    }

    public function testDeliveryStepReopensWithTheChosenCarrier(): void
    {
        $checkout = $this->guestCheckout();
        $carrier = (new Carrier())->setName('Colissimo')->setPrice('4.90');
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($carrier);
        $entityManager->flush();

        $checkout->submitForm(['checkout' => self::IDENTITY], 'saveGuest');
        $checkout->submitForm(['checkout' => self::ADDRESS], 'saveAddress');
        $checkout->call('saveDeliveryChoice', ['carrierId' => $carrier->getId()]);
        $checkout->call('editDelivery');

        $radio = $checkout->render()->crawler()->filter(\sprintf('input[type="radio"][value="%d"]', $carrier->getId()));
        self::assertNotNull($radio->attr('checked'));
    }

    public function testPaymentStepOffersCardAndPaypal(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();

        $page = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug))->render()->crawler();

        $methods = $page->filter('button[data-live-action-param="selectPaymentMethod"]');
        self::assertSame(['card', 'paypal'], $methods->each(static fn (Crawler $button): string => (string) $button->attr('data-live-method-param')));
        self::assertSame(['Carte bancaire', 'PayPal'], $methods->each(static fn (Crawler $button): string => trim($button->text())));
        // Carte bancaire présélectionnée, comme sur la maquette
        self::assertSame(['true', 'false'], $methods->each(static fn (Crawler $button): string => (string) $button->attr('aria-pressed')));
        // 449,90 € HT, soit 539,88 € TTC, et 4,90 € de port
        self::assertStringContainsString('544,78', $page->filter('button[data-live-action-param="processPayment"]')->text());
        // Paiement en mode test : aucune vraie carte, et le jury peut aller jusqu'au bout
        self::assertStringContainsString('4242 4242 4242 4242', $page->filter('#payment-demo-notice')->text());
    }

    public function testStepsShowWhereTheCustomerIs(): void
    {
        $crawler = $this->guestCheckout()->render()->crawler();

        self::assertSame(['current', 'locked', 'locked', 'locked'], $this->stepStatuses($crawler));
        self::assertStringContainsString("Commander en tant qu'invité", $crawler->filter('[data-step-status="current"]')->text());
    }

    public function testCompletedStepsCanBeEditedFromTheirTitle(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();

        $crawler = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug))->render()->crawler();

        self::assertSame(['done', 'done', 'done', 'current'], $this->stepStatuses($crawler));
        foreach (['editIdentity', 'editAddress', 'editDelivery'] as $action) {
            self::assertCount(1, $crawler->filter('[data-step-status="done"] [data-live-action-param="'.$action.'"]'), $action);
        }
    }

    public function testDeliveryIsToBeChosenUntilACarrierIsPicked(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $cart = $this->cartWith($this->apiHasProduct($slug), $slug);

        $beforeChoice = $this->readyToPay($client, 0, $cart, step: 3)->render()->crawler()->text();
        self::assertStringContainsString('Livraison À choisir', self::plain($beforeChoice));

        $afterChoice = $this->readyToPay($client, $this->carrier('Colissimo'), $cart)->render()->crawler()->text();
        self::assertStringContainsString('Livraison 4,90', self::plain($afterChoice));
    }

    public function testDeliveryCostComesFromTheCarrierPrice(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();

        // Lu dans le libellé « … - 1 234,50 € », le prix devenait 234,50 € : l'espace des milliers coupait le nombre
        $summary = $this->readyToPay($client, $this->carrier('Transport lourd', '1234.50'), $this->cartWith($this->apiHasProduct($slug), $slug))->render()->crawler()->text();

        self::assertStringContainsString('Livraison 1 234,50 €', self::plain($summary));
    }

    public function testDeliveryStepShowsACardPerCarrier(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $this->carrier('Chronopost', '9.90', '<div>Livraison <strong>le lendemain</strong> avant 13 h</div>', 'chronopost.png');

        $crawler = $this->readyToPay($client, 0, $this->cartWith($this->apiHasProduct($slug), $slug), step: 3)->render()->crawler();

        $card = $crawler->filter('[data-step-status="current"] label')->reduce(static fn (Crawler $label): bool => str_contains($label->text(), 'Chronopost'));
        self::assertCount(1, $card);
        // Description de l'éditeur de l'admin affichée en texte : ses balises ne passent pas
        self::assertSame('Chronopost Livraison le lendemain avant 13 h 9,90 €', self::plain(trim($card->text())));
        self::assertCount(0, $card->filter('strong'));
        self::assertStringEndsWith('/uploads/images/carriers/chronopost.png', (string) $card->filter('img')->attr('src'));
        self::assertCount(1, $card->filter('input[type="radio"][data-live-action-param="saveDeliveryChoice"]'));
    }

    public function testEnglishCheckoutIsTranslated(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $this->prepareSession($client, ['cart_session_token' => $this->cartWith($this->apiHasProduct($slug), $slug)]);

        $client->request('GET', '/en/checkout');

        self::assertSelectorTextContains('h1', 'Order summary');
        self::assertSelectorTextContains('[data-step-status="current"]', '1. Personal details');
        self::assertSelectorTextContains('main', 'Total incl. VAT');
    }

    public function testSummaryShowsAmountsIncludingTax(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();

        $summary = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug))->render()->crawler()->text();

        // 449,90 € HT : 539,88 € de produits TTC, 4,90 € de port, 544,78 € au total, dont 90,80 € de TVA :
        // 89,98 € sur le produit et 0,82 € sur le port, qui entre dans la base de la TVA (article 267 du CGI)
        self::assertStringContainsString('Sous-total TTC', $summary);
        self::assertStringContainsString('539,88', $summary);
        self::assertStringContainsString('544,78', $summary);
        self::assertStringContainsString('Dont TVA', $summary);
        self::assertStringContainsString('90,80', $summary);
        self::assertDoesNotMatchRegularExpression('/\bHT\b/', $summary);
    }

    public function testPayButtonIsDisabledWhileTheRequestRuns(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();

        $page = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug))->render()->crawler();

        // Une action data-loading inconnue (« attr ») lève une erreur JavaScript qui bloque toutes les
        // actions du composant : ni « Payer » ni le choix de PayPal n'atteignaient le serveur
        self::assertSame('addAttribute(disabled)', $page->filter('button[data-live-action-param="processPayment"]')->attr('data-loading'));
    }

    public function testUnknownPaymentMethodIsIgnored(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug));

        $checkout->call('selectPaymentMethod', ['method' => 'paypal']);
        // Valeur envoyée par le navigateur, hors de la liste proposée
        $checkout->call('selectPaymentMethod', ['method' => 'virement']);

        self::assertSame('true', $checkout->render()->crawler()->filter('button[data-live-method-param="paypal"]')->attr('aria-pressed'));
    }

    public function testPaymentIsNotStartedWhenTheCartChangedSinceItWasFilled(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        // Produit désactivé depuis son ajout au panier
        $productId = $this->apiHasProduct($slug, active: false);

        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($productId, $slug));
        $checkout->call('processPayment');

        // Pas de redirection vers Stripe : le composant se réaffiche avec le message
        self::assertTrue($checkout->response()->isSuccessful());
        self::assertStringContainsString("n'est plus disponible et a été retiré de votre panier", $checkout->render()->crawler()->text());
    }

    public function testPaymentIsNotStartedWhenTheCarrierWasRemoved(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $productId = $this->apiHasProduct($slug);
        $remaining = $this->carrier('Colissimo');
        $removed = $this->carrier('Chronopost');
        $removedId = $removed->getId();
        $this->entityManager()->remove($removed);
        $this->entityManager()->flush();

        $checkout = $this->readyToPay($client, (int) $removedId, $this->cartWith($productId, $slug));
        $checkout->call('processPayment');

        self::assertTrue($checkout->response()->isSuccessful());
        $page = $checkout->render()->crawler();
        self::assertStringContainsString("Le transporteur choisi n'est plus disponible", $page->text());
        // L'étape de livraison est rouverte : le client choisit un autre transporteur
        self::assertCount(1, $page->filter(\sprintf('input[type="radio"][value="%d"]', $remaining->getId())));
    }

    public function testPaymentOfAnEmptyCartLeadsBackToTheCart(): void
    {
        $client = static::createClient();

        // Panier vidé entre-temps, depuis un autre onglet ou par la revérification précédente
        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), cartToken: null);
        $checkout->call('processPayment');

        self::assertTrue($checkout->response()->isRedirect());
        self::assertStringEndsWith('/cart', (string) $checkout->response()->headers->get('Location'));
    }

    public function testRefusedStripeSessionCancelsTheOrder(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug));

        // Sans clé (phpunit.dist.xml), Stripe refuse la session, comme pour un moyen de paiement non activé
        $checkout->call('processPayment');

        self::assertTrue($checkout->response()->isSuccessful());
        self::assertStringContainsString("Le paiement n'a pas pu démarrer", $checkout->render()->crawler()->text());
        // La commande ne sera jamais payée : elle ne reste pas en attente
        $orders = $this->entityManager()->getRepository(Order::class)->findBy(['userFullNameSnapshot' => 'Jean Dupont'], ['id' => 'DESC'], 1);
        self::assertSame(OrderStatus::CANCELLED, $orders[0]->getStatus());
    }

    public function testOrderRecordsThePaymentMethodChosenInTheShop(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug));

        $checkout->call('selectPaymentMethod', ['method' => 'paypal']);
        $checkout->call('processPayment');

        // La session Stripe ne propose que ce moyen : c'est celui avec lequel la commande est payée
        $orders = $this->entityManager()->getRepository(Order::class)->findBy(['userFullNameSnapshot' => 'Jean Dupont'], ['id' => 'DESC'], 1);
        self::assertSame(PaymentMethod::PAYPAL, $orders[0]->getPaymentMethod());
    }

    public function testOrderKeepsTheCarrierChosenInTheShop(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $checkout = $this->readyToPay($client, $this->carrier('Chronopost', '9.90'), $this->cartWith($this->apiHasProduct($slug), $slug));

        $checkout->call('processPayment');

        // Figé à la commande : l'admin sait quel transporteur le client a payé, même renommé ou supprimé depuis
        $orders = $this->entityManager()->getRepository(Order::class)->findBy(['userFullNameSnapshot' => 'Jean Dupont'], ['id' => 'DESC'], 1);
        self::assertSame(['Chronopost', '9.90'], [$orders[0]->getCarrierNameSnapshot(), $orders[0]->getShippingAmount()]);
    }

    public function testOrderTaxIncludesTheVatOfTheDelivery(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug));

        $checkout->call('processPayment');

        // 449,90 € HT : 89,98 € de TVA sur le produit et 0,82 € sur les 4,90 € de port. La facture, l'e-mail, le
        // compte client, Stripe et GA4 lisent ce montant
        $orders = $this->entityManager()->getRepository(Order::class)->findBy(['userFullNameSnapshot' => 'Jean Dupont'], ['id' => 'DESC'], 1);
        self::assertSame(['449.90', '90.80', '4.90', '544.78'], [$orders[0]->getSubtotal(), $orders[0]->getTaxAmount(), $orders[0]->getShippingAmount(), $orders[0]->getTotalAmount()]);
    }

    public function testOrderKeepsTheCustomerEmailForTheConfirmation(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug));

        $checkout->call('processPayment');

        // Commande sans compte : seule l'adresse saisie dans le tunnel permet d'envoyer la confirmation
        $orders = $this->entityManager()->getRepository(Order::class)->findBy(['userFullNameSnapshot' => 'Jean Dupont'], ['id' => 'DESC'], 1);
        self::assertSame('jean.dupont@example.com', $orders[0]->getCustomerEmail());
    }

    /** Ventes par marque et par catégorie : la commande fige celles du panier, comme le nom et le prix. */
    public function testOrderLinesKeepTheBrandAndCategory(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug));

        $checkout->call('processPayment');

        $orders = $this->entityManager()->getRepository(Order::class)->findBy(['userFullNameSnapshot' => 'Jean Dupont'], ['id' => 'DESC'], 1);
        $line = $orders[0]->getOrderLines()->first();
        self::assertNotFalse($line);
        self::assertSame(['AMD', 'Processeurs'], [$line->getProductBrand(), $line->getProductCategory()]);
    }

    public function testDeliveryChoiceIsReportedOnce(): void
    {
        $client = static::createClient();
        $slug = self::newProductSlug();
        $carrier = $this->carrier('Colissimo');
        $checkout = $this->readyToPay($client, $carrier, $this->cartWith($this->apiHasProduct($slug), $slug), step: 3);

        $checkout->call('saveDeliveryChoice', ['carrierId' => $carrier->getId()]);

        $shipping = self::only('add_shipping_info', self::eventsOnPage($checkout->render()->crawler()));
        // Le nom du transporteur, sans son prix : un changement de tarif ne crée pas une nouvelle valeur dans GA4
        self::assertSame('Colissimo', $shipping['shipping_tier']);
        // Le rendu suivant ne le renvoie pas
        self::assertSame([], self::named('add_shipping_info', self::eventsOnPage($checkout->refresh()->render()->crawler())));
    }

    /** Le paiement se lance chez Stripe : l'événement attend dans la session et part au retour sur la boutique. */
    public function testPaymentLaunchIsReportedOnReturn(): void
    {
        $client = static::createClient();
        $client->disableReboot();
        $stripe = $this->createStub(StripeService::class);
        $stripe->method('createCheckoutSession')->willReturn(StripeCheckoutSession::constructFrom(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']));
        static::getContainer()->set(StripeService::class, $stripe);
        $slug = self::newProductSlug();
        $checkout = $this->readyToPay($client, $this->carrier('Colissimo'), $this->cartWith($this->apiHasProduct($slug), $slug));

        $checkout->call('processPayment');

        self::assertSame('https://checkout.stripe.com/c/pay/cs_test_1', $checkout->response()->headers->get('Location'));
        $payment = self::only('add_payment_info', self::eventsOnPage($client->request('GET', '/fr/cart')));
        self::assertSame('card', $payment['payment_type']);
    }

    /** Tunnel rempli jusqu'au paiement par un visiteur, dont le panier est rangé sous ce jeton. */
    /** À l'étape 3 avec un transporteur à 0, le client n'a pas encore choisi sa livraison */
    private function readyToPay(KernelBrowser $client, Carrier|int $carrier, ?string $cartToken, int $step = 4): TestLiveComponent
    {
        $carrierId = $carrier instanceof Carrier ? $carrier->getId() : $carrier;
        $session = ['checkout_state' => (new CheckoutState(
            currentStep: $step,
            identityMode: 'guest',
            identity: self::IDENTITY,
            deliveryAddress: self::ADDRESS,
            carrierId: 0 === $carrierId ? null : $carrierId,
            identityCompleted: true,
            addressCompleted: true,
            deliveryCompleted: 4 === $step,
        ))->toArray()];
        if (null !== $cartToken) {
            $session['cart_session_token'] = $cartToken;
        }
        $this->prepareSession($client, $session);

        $checkout = $this->createLiveComponent('Checkout:CheckoutComponent', client: $client);
        $this->mountOutsideOfARequest();

        return $checkout;
    }

    /** @return string le jeton de session du panier */
    private function cartWith(string $productId, string $slug): string
    {
        $token = bin2hex(random_bytes(16));
        $this->createGuestCart($token, $productId, $slug, 1, '449.90');

        return $token;
    }

    private function carrier(string $name, string $price = '4.90', ?string $description = null, ?string $logo = null): Carrier
    {
        $carrier = (new Carrier())->setName($name)->setPrice($price)->setDescription($description)->setLogo($logo);
        $this->entityManager()->persist($carrier);
        $this->entityManager()->flush();

        return $carrier;
    }

    /** @param array<string, mixed> $values */
    private function prepareSession(KernelBrowser $client, array $values): void
    {
        /** @var SessionFactoryInterface $factory */
        $factory = static::getContainer()->get('session.factory');
        $session = $factory->createSession();
        foreach ($values as $key => $value) {
            $session->set($key, $value);
        }
        $session->save();

        $client->getCookieJar()->set(new Cookie($session->getName(), $session->getId()));
    }

    private function mountOutsideOfARequest(): void
    {
        $request = new Request();
        // Page de la boutique en français : le LocaleListener reprend la langue de cette requête pour les adresses
        // des actions du composant (/fr/_components), Request ayant l'anglais par défaut
        $request->setLocale('fr');
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get(RequestStack::class)->push($request);
    }

    /** @return list<string> état de chaque étape, dans l'ordre (current, done, locked) */
    private function stepStatuses(Crawler $crawler): array
    {
        return $crawler->filter('[data-step-status]')->each(static fn (Crawler $step): string => (string) $step->attr('data-step-status'));
    }

    private static function plain(string $text): string
    {
        return (string) preg_replace('/\s+/u', ' ', str_replace(["\u{a0}", "\u{202f}"], ' ', $text));
    }

    private function guestCheckout(): TestLiveComponent
    {
        $client = static::createClient();

        // Le premier montage du composant a lieu hors requête HTTP : mount() lit pourtant l'état du
        // tunnel en session. Les actions suivantes passent par le client et sa propre session.
        $request = new Request();
        $request->setLocale('fr');
        $request->setSession(new Session(new MockArraySessionStorage()));
        static::getContainer()->get(RequestStack::class)->push($request);

        $checkout = $this->createLiveComponent('Checkout:CheckoutComponent', client: $client);
        $checkout->call('chooseGuest');

        return $checkout;
    }
}
