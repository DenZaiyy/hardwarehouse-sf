<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\Carrier;
use App\Entity\Order;
use App\Entity\Shipment;
use App\Enum\OrderStatus;
use App\Enum\ShipmentStatus;
use App\Tests\Support\CreatesShopEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Préparation, expédition et livraison depuis la fiche d'une commande : chaque étape a sa page et son formulaire, et
 * n'apparaît que lorsqu'elle est permise.
 */
final class OrderFulfillmentPagesTest extends WebTestCase
{
    use CreatesShopEntities;

    private const string TRACKING_NUMBER = '6A123456789FR';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testDetailOffersOnlyTheNextStep(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $this->logInAsAdministrator();

        $page = $this->client->request('GET', $this->url($order));

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter(\sprintf('a[href$="%s"]', $this->url($order, 'prepare'))));
        self::assertCount(0, $page->filter(\sprintf('a[href$="%s"]', $this->url($order, 'ship'))));
        self::assertCount(0, $page->filter(\sprintf('a[href$="%s"]', $this->url($order, 'deliver'))));
    }

    public function testDetailShowsTheShipmentOfAShippedOrder(): void
    {
        $order = $this->order(OrderStatus::SHIPPED);
        $carrier = $this->createCarrier();
        $order->addShipment((new Shipment())
            ->setCarrier($carrier)
            ->setTrackingNumber(self::TRACKING_NUMBER)
            ->setExpeditionDate(new \DateTimeImmutable('2026-12-15 10:52:00'))
            ->setStatus(ShipmentStatus::IN_TRANSIT));
        $this->entityManager()->flush();
        $this->logInAsAdministrator();

        $page = $this->client->request('GET', $this->url($order));

        self::assertResponseIsSuccessful();
        $text = $page->filter('body')->text();
        self::assertStringContainsString(self::TRACKING_NUMBER, $text);
        self::assertStringContainsString((string) $carrier->getName(), $text);
        self::assertStringContainsString('15/12/2026', $text);
    }

    public function testAdministratorPreparesAPaidOrder(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $this->logInAsAdministrator();
        $this->client->request('GET', $this->url($order, 'prepare'));
        self::assertResponseIsSuccessful();

        $this->client->submitForm('Passer en préparation');

        self::assertResponseRedirects();
        self::assertStringEndsWith($this->url($order), (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame(OrderStatus::PROCESSING, $this->reload($order)->getStatus());
    }

    public function testShippingNeedsATrackingNumber(): void
    {
        $order = $this->order(OrderStatus::PROCESSING);
        $carrier = $this->createCarrier();
        $this->logInAsAdministrator();
        $this->client->request('GET', $this->url($order, 'ship'));

        $this->client->submitForm('Valider l\'expédition', [
            'ship_order[carrier]' => (string) $carrier->getId(),
            'ship_order[trackingNumber]' => '   ',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(OrderStatus::PROCESSING, $this->reload($order)->getStatus());
    }

    public function testAdministratorShipsWithATrackingNumber(): void
    {
        $order = $this->order(OrderStatus::PROCESSING);
        $carrier = $this->createCarrier();
        $this->logInAsAdministrator();
        $this->client->request('GET', $this->url($order, 'ship'));

        $this->client->submitForm('Valider l\'expédition', $this->shipmentFields($carrier));

        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $shipped = $this->reload($order);
        self::assertSame(OrderStatus::SHIPPED, $shipped->getStatus());
        self::assertCount(1, $shipped->getShipment());
        $shipment = $shipped->getShipment()->first();
        self::assertInstanceOf(Shipment::class, $shipment);
        self::assertSame(self::TRACKING_NUMBER, $shipment->getTrackingNumber());
    }

    public function testSecondShipmentSubmissionIsRefused(): void
    {
        $order = $this->order(OrderStatus::PROCESSING);
        $carrier = $this->createCarrier();
        $this->logInAsAdministrator();
        $form = $this->client->request('GET', $this->url($order, 'ship'))
            ->selectButton('Valider l\'expédition')
            ->form($this->shipmentFields($carrier));
        $this->client->submit($form);

        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertEmailCount(0);
        self::assertCount(1, $this->reload($order)->getShipment());
    }

    public function testShipPagePreselectsTheCarrierOfTheOrder(): void
    {
        $carrier = $this->createCarrier();
        $order = $this->order(OrderStatus::PROCESSING)->setCarrierNameSnapshot((string) $carrier->getName());
        $this->entityManager()->flush();
        $this->logInAsAdministrator();

        $this->client->request('GET', $this->url($order, 'ship'));

        self::assertSelectorExists(\sprintf('select[name="ship_order[carrier]"] option[value="%d"][selected]', $carrier->getId()));
    }

    public function testShipPageOpensWhenTheCarrierIsUnknown(): void
    {
        $order = $this->order(OrderStatus::PROCESSING);
        $this->logInAsAdministrator();

        $this->client->request('GET', $this->url($order, 'ship'));

        self::assertResponseIsSuccessful();
        // Seule l'option vide (Choisir un transporteur) est sélectionnée
        self::assertSelectorNotExists('select[name="ship_order[carrier]"] option[selected]:not([value=""])');
    }

    public function testAdministratorMarksAShippedOrderDelivered(): void
    {
        $order = $this->order(OrderStatus::SHIPPED);
        $this->logInAsAdministrator();
        $this->client->request('GET', $this->url($order, 'deliver'));

        $this->client->submitForm('Confirmer la livraison');

        self::assertResponseRedirects();
        self::assertSame(OrderStatus::DELIVERED, $this->reload($order)->getStatus());
    }

    public function testTransitionPageRedirectsWhenTheStepIsNotAllowed(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $this->logInAsAdministrator();

        $this->client->request('GET', $this->url($order, 'ship'));

        self::assertResponseRedirects();
        self::assertSame(OrderStatus::CONFIRMED, $this->reload($order)->getStatus());
    }

    public function testCustomerCannotOpenATransitionPage(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $this->client->loginUser($this->createUser());

        $this->client->request('GET', $this->url($order, 'prepare'));

        self::assertResponseStatusCodeSame(403);
    }

    public function testOrderCanNoLongerBeEditedByHand(): void
    {
        $order = $this->order(OrderStatus::CONFIRMED);
        $this->logInAsAdministrator();

        $this->client->request('GET', $this->url($order).'/edit');

        self::assertResponseStatusCodeSame(403);
    }

    public function testShipmentScreenIsReadOnly(): void
    {
        $this->logInAsAdministrator();

        $this->client->request('GET', '/fr/admin/shipment/new');

        self::assertResponseStatusCodeSame(403);
    }

    /** @return iterable<string, array{OrderStatus, string, string}> */
    public static function transitionForms(): iterable
    {
        yield 'préparation' => [OrderStatus::CONFIRMED, 'prepare', 'form'];
        yield 'expédition' => [OrderStatus::PROCESSING, 'ship', 'ship_order'];
        yield 'livraison' => [OrderStatus::SHIPPED, 'deliver', 'form'];
    }

    /**
     * L'administration ne charge pas le JavaScript qui fait la double soumission du jeton sans état : ses formulaires
     * prennent un jeton de session, comme ceux d'EasyAdmin, sinon ils sont refusés dès que la session l'a utilisée.
     */
    #[DataProvider('transitionForms')]
    public function testTransitionFormsCarryASessionCsrfToken(OrderStatus $status, string $transition, string $formName): void
    {
        $order = $this->order($status);
        $this->logInAsAdministrator();

        $page = $this->client->request('GET', $this->url($order, $transition));

        self::assertNotSame('csrf-token', $page->filter(\sprintf('input[name="%s[_token]"]', $formName))->attr('value'));
    }

    public function testForgedCsrfTokenIsRefusedWithAVisibleError(): void
    {
        $order = $this->order(OrderStatus::PROCESSING);
        $carrier = $this->createCarrier();
        $this->logInAsAdministrator();
        $this->client->request('GET', $this->url($order, 'ship'));

        $this->client->submitForm('Valider l\'expédition', [...$this->shipmentFields($carrier), 'ship_order[_token]' => 'jeton-forge']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="ship_order"]', 'CSRF');
        self::assertSame(OrderStatus::PROCESSING, $this->reload($order)->getStatus());
    }

    private function order(OrderStatus $status): Order
    {
        $order = $this->withAddresses($this->createOrder($this->createUser())
            ->setStatus($status)
            ->setCustomerEmail(\sprintf('client-%s@example.com', bin2hex(random_bytes(3)))));
        $this->entityManager()->flush();

        return $order;
    }

    private function createCarrier(): Carrier
    {
        $carrier = (new Carrier())->setName('Transporteur '.bin2hex(random_bytes(3)))->setDescription('Livré en 48 h')->setPrice('5.90');
        $this->entityManager()->persist($carrier);
        $this->entityManager()->flush();

        return $carrier;
    }

    private function logInAsAdministrator(): void
    {
        $this->client->loginUser($this->createUser('admin')->setRoles(['ROLE_ADMIN']));
        $this->entityManager()->flush();
    }

    private function url(Order $order, ?string $transition = null): string
    {
        return \sprintf('/fr/admin/order/%d', $order->getId()).(null === $transition ? '' : '/'.$transition);
    }

    /** @return array<string, string> */
    private function shipmentFields(Carrier $carrier): array
    {
        return ['ship_order[carrier]' => (string) $carrier->getId(), 'ship_order[trackingNumber]' => self::TRACKING_NUMBER];
    }

    private function reload(Order $order): Order
    {
        $this->entityManager()->clear();
        $reloaded = $this->entityManager()->find(Order::class, $order->getId());
        self::assertInstanceOf(Order::class, $reloaded);

        return $reloaded;
    }
}
