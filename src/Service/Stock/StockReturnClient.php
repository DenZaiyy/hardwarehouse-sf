<?php

declare(strict_types=1);

namespace App\Service\Stock;

use App\Entity\Order;
use App\Entity\OrderLine;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Retour en stock d'une commande remboursée, symétrique de la sortie (StockExitClient) et authentifié par le même jeton
 * SHOP_API_TOKEN. L'API ne rend que ce qui est sorti pour cette commande, une seule fois.
 */
final readonly class StockReturnClient
{
    public function __construct(
        #[Autowire(service: 'api.client')]
        private HttpClientInterface $apiClient,
        #[Autowire('%env(SHOP_API_TOKEN)%')]
        private string $token,
    ) {
    }

    /**
     * @throws NothingToReturnException si l'API répond 422 : aucune sortie à compenser (inutile de réessayer)
     * @throws \LogicException          si le jeton manque ou si l'API rejette la requête (inutile de réessayer)
     * @throws \RuntimeException        si l'API ne répond pas, est en erreur ou en conflit passager (à réessayer)
     */
    public function record(Order $order): void
    {
        if ('' === $this->token) {
            throw new \LogicException('SHOP_API_TOKEN is not configured: the catalogue API refuses stock returns without it.');
        }

        $lines = array_values(array_map(
            static fn (OrderLine $line): array => ['productId' => (string) $line->getProductId(), 'quantity' => (int) $line->getQuantity()],
            $order->getOrderLines()->toArray(),
        ));

        try {
            $status = $this->apiClient->request('POST', 'stock-returns', [
                'auth_bearer' => $this->token,
                'json' => ['orderReference' => (string) $order->getReference(), 'lines' => $lines],
            ])->getStatusCode();
        } catch (TransportExceptionInterface $e) {
            throw new \RuntimeException(\sprintf('The catalogue API is unreachable for the stock return of %s.', $order->getReference()), 0, $e);
        }

        if (422 === $status) {
            throw new NothingToReturnException(\sprintf('The catalogue API refused the stock return of %s: no stock exit to compensate.', $order->getReference()));
        }

        // Deux écritures simultanées sur le même stock : l'API a annulé la sienne, un nouvel essai passera
        if (409 === $status) {
            throw new \RuntimeException(\sprintf('The catalogue API had a write conflict on the stock return of %s.', $order->getReference()));
        }

        // Jeton refusé, requête invalide : la même requête échouerait encore
        if ($status >= 400 && $status < 500 && 429 !== $status) {
            throw new \LogicException(\sprintf('The catalogue API rejected the stock return of %s with %d.', $order->getReference(), $status));
        }

        if ($status >= 300) {
            throw new \RuntimeException(\sprintf('The catalogue API answered %d to the stock return of %s.', $status, $order->getReference()));
        }
    }
}
