<?php

declare(strict_types=1);

namespace App\Tests\Service\User;

use App\Entity\Carrier;
use App\Entity\Configuration;
use App\Entity\Order;
use App\Entity\Rating;
use App\Entity\ResetPasswordRequest;
use App\Entity\Shipment;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Enum\ShipmentStatus;
use App\Service\User\AccountDeletionService;
use App\Tests\Support\CreatesShopEntities;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Suppression d'un compte client (B9) : le compte disparaît, ses commandes et factures restent, sans lien vers
 * lui et sans son e-mail, comme le point 6 du dossier l'affirme (pièces comptables conservées dix ans).
 */
final class AccountDeletionServiceTest extends KernelTestCase
{
    use CreatesShopEntities;

    private const string AVATAR_DIRECTORY = '/public/uploads/images/avatar/';

    public function testDeletionKeepsOrdersWithoutTheAccount(): void
    {
        self::bootKernel();
        $customer = $this->createUser();
        $order = $this->createOrder($customer)->setStatus(OrderStatus::DELIVERED)->setCustomerEmail('client@example.com');
        $this->createAddress($customer);
        $review = (new Rating())->setUser($customer)->setProductId('produit-test')->setNote(4.5)->setCreatedAt(new \DateTimeImmutable());
        $configuration = (new Configuration())->setUser($customer)->setName('Ma configuration');
        $reset = new ResetPasswordRequest($customer, new \DateTimeImmutable('+1 hour'), 'selecteur-test', 'empreinte-test');
        foreach ([$review, $configuration, $reset] as $entity) {
            $this->entityManager()->persist($entity);
        }
        $this->entityManager()->flush();
        [$customerId, $orderId, $reviewId] = [$customer->getId(), $order->getId(), $review->getId()];

        $this->service()->delete($customer);
        $this->entityManager()->clear();

        self::assertNull($this->entityManager()->find(User::class, $customerId));
        $keptOrder = $this->entityManager()->find(Order::class, $orderId);
        self::assertNotNull($keptOrder);
        self::assertNull($keptOrder->getUser());
        self::assertNull($keptOrder->getCustomerEmail());
        self::assertSame('Jean Dupont', $keptOrder->getUserFullNameSnapshot());
        $keptReview = $this->entityManager()->find(Rating::class, $reviewId);
        self::assertNotNull($keptReview);
        self::assertNull($keptReview->getUser());
        $connection = $this->entityManager()->getConnection();
        foreach (['address', 'configuration', 'reset_password_request'] as $table) {
            self::assertSame(0, (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE user_id = ?', $table), [$customerId]), $table);
        }
    }

    /** @return iterable<string, array{OrderStatus}> */
    public static function ordersUnderway(): iterable
    {
        foreach ([OrderStatus::PENDING, OrderStatus::CONFIRMED, OrderStatus::PROCESSING, OrderStatus::SHIPPED] as $status) {
            yield $status->value => [$status];
        }
    }

    #[DataProvider('ordersUnderway')]
    public function testDeletionIsRefusedWhileAnOrderIsUnderway(OrderStatus $status): void
    {
        self::bootKernel();
        $customer = $this->createUser();
        $this->createOrder($customer)->setStatus($status);
        $this->entityManager()->flush();

        self::assertSame('account.delete.refused.active_order', $this->service()->refusal($customer));
        try {
            $this->service()->delete($customer);
            self::fail('La suppression aurait dû être refusée');
        } catch (\LogicException) {
        }
        $this->entityManager()->clear();
        self::assertNotNull($this->entityManager()->find(User::class, $customer->getId()));
    }

    public function testAdministratorAccountsAreRefused(): void
    {
        self::bootKernel();
        foreach (['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] as $role) {
            $administrator = $this->createUser('admin')->setRoles([$role]);

            self::assertSame('account.delete.refused.admin', $this->service()->refusal($administrator), $role);
        }
    }

    public function testAvatarFileIsRemoved(): void
    {
        self::bootKernel();
        $customer = $this->createUser();
        $avatar = $customer->getId().'.png';
        $path = self::getContainer()->getParameter('kernel.project_dir').self::AVATAR_DIRECTORY.$avatar;
        @mkdir(\dirname($path), 0o777, true);
        file_put_contents($path, 'image');
        $customer->setAvatar($avatar);
        $this->entityManager()->flush();

        $this->service()->delete($customer);

        self::assertFileDoesNotExist($path);
    }

    public function testMissingAvatarFileDoesNotBlockTheDeletion(): void
    {
        self::bootKernel();
        $customer = $this->createUser()->setAvatar('absent.png');
        $this->entityManager()->flush();
        $customerId = $customer->getId();

        $this->service()->delete($customer);
        $this->entityManager()->clear();

        self::assertNull($this->entityManager()->find(User::class, $customerId));
    }

    /**
     * Un avatar renvoyé dans un autre format laissait l'ancien fichier, public à une adresse devinable : la
     * suppression efface tous les fichiers du compte, et seulement les siens.
     */
    public function testEveryAvatarFileOfTheAccountIsRemoved(): void
    {
        self::bootKernel();
        $customer = $this->createUser();
        $directory = self::getContainer()->getParameter('kernel.project_dir').self::AVATAR_DIRECTORY;
        @mkdir($directory, 0o777, true);
        $files = [$customer->getId().'.png', $customer->getId().'.jpg'];
        $neighbour = $directory.$customer->getId().'0.png';
        self::assertFileDoesNotExist($neighbour);
        foreach ([...$files, basename($neighbour)] as $file) {
            file_put_contents($directory.$file, 'image');
        }
        $customer->setAvatar($files[1]);
        $this->entityManager()->flush();

        $this->service()->delete($customer);

        foreach ($files as $file) {
            self::assertFileDoesNotExist($directory.$file);
        }
        // Le compte dont l'identifiant commence par les mêmes chiffres garde son avatar
        self::assertFileExists($neighbour);
        unlink($neighbour);
    }

    /** Sans e-mail, le client ne pourrait plus se rétracter en ligne ni recevoir l'accusé de réception. */
    public function testDeletionWaitsForTheEndOfTheWithdrawalPeriod(): void
    {
        self::bootKernel();
        $customer = $this->createUser();
        $this->deliveredOrder($customer, '-3 days');

        self::assertSame('account.delete.refused.withdrawal_period', $this->service()->refusal($customer));
    }

    public function testDeletionIsAllowedOnceTheWithdrawalPeriodIsOver(): void
    {
        self::bootKernel();
        $customer = $this->createUser();
        $this->deliveredOrder($customer, '-30 days');

        self::assertNull($this->service()->refusal($customer));
    }

    private function deliveredOrder(User $customer, string $deliveredAt): Order
    {
        $order = $this->createOrder($customer)->setStatus(OrderStatus::DELIVERED);
        $carrier = (new Carrier())->setName('Transporteur '.bin2hex(random_bytes(3)))->setDescription('48 h')->setPrice('4.90');
        $this->entityManager()->persist($carrier);
        $order->addShipment((new Shipment())
            ->setCarrier($carrier)
            ->setTrackingNumber('6A123456789FR')
            ->setDeliveryDate(new \DateTimeImmutable($deliveredAt))
            ->setStatus(ShipmentStatus::DELIVERED));
        $this->entityManager()->flush();

        return $order;
    }

    private function service(): AccountDeletionService
    {
        $service = self::getContainer()->get(AccountDeletionService::class);
        self::assertInstanceOf(AccountDeletionService::class, $service);

        return $service;
    }
}
