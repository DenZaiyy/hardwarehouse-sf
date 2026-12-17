<?php

declare(strict_types=1);

namespace App\Service\Newsletter;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Inscription à la newsletter par la double confirmation de Brevo : Brevo envoie l'e-mail de confirmation, garde la
 * preuve du consentement et n'ajoute le contact à la liste qu'après le clic, puis renvoie vers newsletter.confirmed.
 * La boutique ne garde aucune liste d'inscrits.
 */
final readonly class NewsletterSubscriber
{
    public function __construct(
        private HttpClientInterface $brevoClient,
        private UrlGeneratorInterface $urls,
        private LoggerInterface $logger,
        // Plafond de toute la boutique : les e-mails de confirmation partagent le quota quotidien de Brevo avec ceux
        // des commandes et des mots de passe
        #[Target]
        private RateLimiterFactoryInterface $newsletterGlobalLimiter,
        #[Autowire('%app.brevo.api_key%')]
        private string $apiKey,
        #[Autowire('%app.brevo.newsletter_list_id%')]
        private int $listId,
        #[Autowire('%app.brevo.doi_template_id%')]
        private int $templateId,
    ) {
    }

    /**
     * @throws InvalidSubscriberEmailException si Brevo refuse l'adresse
     * @throws NewsletterUnavailableException  sans clé, ou si Brevo ne répond pas ou répond par une autre erreur
     */
    public function subscribe(string $email): void
    {
        if ('' === $this->apiKey) {
            throw new NewsletterUnavailableException('BREVO_API_KEY is not configured: the newsletter is unavailable.');
        }

        if (!$this->newsletterGlobalLimiter->create('shop')->consume()->isAccepted()) {
            $this->logger->error('Daily cap of newsletter confirmation emails reached.');

            throw new NewsletterUnavailableException('The daily cap of newsletter confirmation emails is reached.');
        }

        try {
            $response = $this->brevoClient->request('POST', 'contacts/doubleOptinConfirmation', [
                'headers' => ['api-key' => $this->apiKey],
                'json' => [
                    'email' => $email,
                    'includeListIds' => [$this->listId],
                    'templateId' => $this->templateId,
                    'redirectionUrl' => $this->urls->generate('newsletter.confirmed', [], UrlGeneratorInterface::ABSOLUTE_URL),
                ],
            ]);
            $status = $response->getStatusCode();
            // 201 ou 204, parfois sans corps : le succès ne lit rien
            if ($status < 300) {
                return;
            }

            try {
                $error = $response->toArray(false);
            } catch (DecodingExceptionInterface) {
                $error = [];
            }
        } catch (TransportExceptionInterface $exception) {
            throw new NewsletterUnavailableException('Brevo is unreachable.', 0, $exception);
        }

        $code = \is_string($error['code'] ?? null) ? $error['code'] : '';
        $message = \is_string($error['message'] ?? null) ? $error['message'] : '';
        // Contact déjà connu de Brevo : la réponse reste neutre, comme pour une nouvelle adresse
        if (400 === $status && 'duplicate_parameter' === $code) {
            return;
        }

        // Repéré sur le message de Brevo, qui ne documente pas ses erreurs : journalisé, pour voir un refus qui ne
        // viendrait pas de l'adresse (error, car le journal de production n'écrit rien en dessous)
        if (400 === $status && 'invalid_parameter' === $code && str_contains(strtolower($message), 'email')) {
            $this->logger->error('Brevo refused the address of a newsletter subscription.', ['message' => $message]);

            throw new InvalidSubscriberEmailException($message);
        }

        $this->logger->error('Brevo refused the newsletter subscription.', ['status' => $status, 'code' => $code, 'message' => $message]);

        throw new NewsletterUnavailableException(\sprintf('Brevo answered %d (%s).', $status, $code));
    }
}
