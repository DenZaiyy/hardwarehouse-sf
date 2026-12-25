<?php

declare(strict_types=1);

namespace App\Tests\Service\Order;

use App\Entity\Order;
use App\Entity\Shipment;
use App\Enum\OrderStatus;
use App\Enum\ShipmentStatus;
use App\Service\Order\WithdrawalPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Délai de rétractation : ouvert avant la livraison, puis jusqu'à la fin du quatorzième jour après la livraison (heure
 * de Paris), reporté au premier jour ouvrable s'il finit un samedi, un dimanche ou un jour férié (articles L221-18 et
 * L221-19 du Code de la consommation).
 */
final class WithdrawalPolicyTest extends TestCase
{
    public function testShippedOrderIsOpenWithoutDeadline(): void
    {
        $order = (new Order())->setStatus(OrderStatus::SHIPPED);

        self::assertNull(new WithdrawalPolicy()->deadline($order));
        self::assertTrue(new WithdrawalPolicy()->isOpen($order, new \DateTimeImmutable('2027-06-01 12:00:00', new \DateTimeZone('UTC'))));
    }

    public function testDeadlineIsTheEndOfTheFourteenthDayAfterDelivery(): void
    {
        $order = $this->delivered('2026-12-01 10:00:00');
        $policy = new WithdrawalPolicy();

        self::assertSame('2026-12-15 23:59:59 Europe/Paris', $policy->deadline($order)?->format('Y-m-d H:i:s e'));
        // 23 h à Paris le dernier jour : encore ouvert, 0 h 30 le lendemain : fermé
        self::assertTrue($policy->isOpen($order, new \DateTimeImmutable('2026-12-15 22:00:00', new \DateTimeZone('UTC'))));
        self::assertFalse($policy->isOpen($order, new \DateTimeImmutable('2026-12-15 23:30:00', new \DateTimeZone('UTC'))));
    }

    /** @return iterable<string, array{string, string}> */
    public static function weekendDeadlines(): iterable
    {
        yield 'livrée un samedi, délai du samedi reporté au lundi' => ['2026-12-05 10:00:00', '2026-12-21'];
        yield 'livrée un dimanche, délai du dimanche reporté au lundi' => ['2026-12-06 10:00:00', '2026-12-21'];
    }

    #[DataProvider('weekendDeadlines')]
    public function testDeadlineEndingOnAWeekendMovesToMonday(string $deliveredAt, string $deadline): void
    {
        self::assertSame($deadline, new WithdrawalPolicy()->deadline($this->delivered($deliveredAt))?->format('Y-m-d'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function holidayDeadlines(): iterable
    {
        yield 'délai du samedi avant le lundi de Pâques, reporté au mardi' => ['2027-03-13 10:00:00', '2027-03-30'];
        yield 'délai du vendredi 25 décembre, reporté au lundi' => ['2026-12-11 10:00:00', '2026-12-28'];
        yield "délai du jeudi de l'Ascension, reporté au vendredi" => ['2027-04-22 10:00:00', '2027-05-07'];
        yield 'délai du mercredi 14 juillet, reporté au jeudi' => ['2027-06-30 10:00:00', '2027-07-15'];
        // Le plus long report : un férié le jeudi et le vendredi, puis le week-end
        yield "délai du jeudi 7 mai de l'Ascension, suivi du 8 mai, reporté au lundi" => ['2043-04-23 10:00:00', '2043-05-11'];
    }

    #[DataProvider('holidayDeadlines')]
    public function testDeadlineEndingOnAPublicHolidayMovesToTheNextWorkingDay(string $deliveredAt, string $deadline): void
    {
        // Le report garde la fin de journée, heure de Paris
        self::assertSame($deadline.' 23:59:59', new WithdrawalPolicy()->deadline($this->delivered($deliveredAt))?->format('Y-m-d H:i:s'));
    }

    public function testDeliveredOrderWithoutDeliveryDateStaysOpen(): void
    {
        $order = (new Order())->setStatus(OrderStatus::DELIVERED);

        self::assertNull(new WithdrawalPolicy()->deadline($order));
        self::assertTrue(new WithdrawalPolicy()->isOpen($order, new \DateTimeImmutable()));
    }

    /** @return iterable<string, array{OrderStatus}> */
    public static function closedStatuses(): iterable
    {
        yield 'en attente de paiement' => [OrderStatus::PENDING];
        yield 'annulée' => [OrderStatus::CANCELLED];
        yield 'rétractation déjà demandée' => [OrderStatus::WITHDRAWAL_REQUESTED];
        yield 'remboursée' => [OrderStatus::REFUNDED];
    }

    #[DataProvider('closedStatuses')]
    public function testOnlyAPaidOrderCanBeWithdrawn(OrderStatus $status): void
    {
        self::assertFalse(new WithdrawalPolicy()->isOpen((new Order())->setStatus($status), new \DateTimeImmutable()));
    }

    /** Date de livraison telle qu'enregistrée : l'heure de Paris, sans fuseau, relue comme UTC par Doctrine. */
    private function delivered(string $deliveredAt): Order
    {
        $order = (new Order())->setStatus(OrderStatus::DELIVERED);
        $order->addShipment((new Shipment())
            ->setTrackingNumber('6A123456789FR')
            ->setStatus(ShipmentStatus::DELIVERED)
            ->setDeliveryDate(new \DateTimeImmutable($deliveredAt, new \DateTimeZone('UTC'))));

        return $order;
    }
}
