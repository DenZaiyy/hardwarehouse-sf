<?php

declare(strict_types=1);

namespace App\Tests\Workflow;

use App\Entity\Order;
use App\Enum\OrderStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Workflow\WorkflowInterface;

/**
 * La machine à états des commandes : une commande payée avance d'une étape à la fois (préparation, expédition,
 * livraison), et jamais depuis un autre statut.
 */
final class OrderStateMachineTest extends KernelTestCase
{
    /** @return iterable<string, array{OrderStatus, string, bool}> */
    public static function transitions(): iterable
    {
        yield 'une commande payée se prépare' => [OrderStatus::CONFIRMED, 'prepare', true];
        yield 'une commande impayée ne se prépare pas' => [OrderStatus::PENDING, 'prepare', false];
        yield 'une commande payée ne part pas sans préparation' => [OrderStatus::CONFIRMED, 'ship', false];
        yield 'une commande préparée s\'expédie' => [OrderStatus::PROCESSING, 'ship', true];
        yield 'une commande préparée n\'est pas encore livrée' => [OrderStatus::PROCESSING, 'deliver', false];
        yield 'une commande expédiée se livre' => [OrderStatus::SHIPPED, 'deliver', true];
        yield 'une commande livrée ne se prépare plus' => [OrderStatus::DELIVERED, 'prepare', false];
        yield 'une commande livrée ne repart pas' => [OrderStatus::DELIVERED, 'ship', false];
        yield 'une commande livrée ne se relivre pas' => [OrderStatus::DELIVERED, 'deliver', false];
        yield 'une commande annulée ne se prépare pas' => [OrderStatus::CANCELLED, 'prepare', false];
        yield 'une commande annulée ne s\'expédie pas' => [OrderStatus::CANCELLED, 'ship', false];
        yield 'une commande annulée ne se livre pas' => [OrderStatus::CANCELLED, 'deliver', false];
    }

    #[DataProvider('transitions')]
    public function testTransitionIsAllowedOnlyFromItsStatus(OrderStatus $status, string $transition, bool $allowed): void
    {
        self::assertSame($allowed, $this->workflow()->can((new Order())->setStatus($status), $transition));
    }

    public function testApplyingATransitionWritesTheEnum(): void
    {
        $order = (new Order())->setStatus(OrderStatus::CONFIRMED);

        $this->workflow()->apply($order, 'prepare');

        self::assertSame(OrderStatus::PROCESSING, $order->getStatus());
    }

    private function workflow(): WorkflowInterface
    {
        $workflow = self::getContainer()->get('state_machine.order');
        self::assertInstanceOf(WorkflowInterface::class, $workflow);

        return $workflow;
    }
}
