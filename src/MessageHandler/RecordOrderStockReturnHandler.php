<?php

declare(strict_types=1);

namespace App\MessageHandler;

use App\Message\RecordOrderStockReturn;
use App\Repository\OrderRepository;
use App\Service\MailerService;
use App\Service\Stock\NothingToReturnException;
use App\Service\Stock\StockReturnClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

/**
 * Retour en stock d'une commande remboursée, envoyé à l'API par le worker : une API indisponible se réessaie, un retour
 * qui ne compense aucune sortie (sortie refusée faute de stock) prévient un administrateur, sans boucle de reprise.
 */
#[AsMessageHandler]
final readonly class RecordOrderStockReturnHandler
{
    public function __construct(
        private OrderRepository $orderRepository,
        private StockReturnClient $stockReturnClient,
        private MailerService $mailerService,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RecordOrderStockReturn $message): void
    {
        $order = $this->orderRepository->findOneByReference($message->orderReference)
            ?? throw new UnrecoverableMessageHandlingException(\sprintf('Order %s not found.', $message->orderReference));

        try {
            $this->stockReturnClient->record($order);
        } catch (NothingToReturnException $e) {
            $this->logger->error('Stock return refused for a refunded order', ['reference' => $message->orderReference, 'exception' => $e]);
            $this->mailerService->sendAdminNotification(
                'Retour de stock refusé pour une commande remboursée',
                \sprintf('La commande %s est remboursée, mais l\'API ne trouve aucune sortie de stock à compenser : stock à vérifier.', $message->orderReference),
                ['reference' => $message->orderReference],
            );

            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        } catch (\LogicException $e) {
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        }
    }
}
