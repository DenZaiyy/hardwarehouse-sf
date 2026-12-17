<?php

namespace App\Service;

use App\Entity\CreditNote;
use App\Entity\Order;
use App\Entity\Shipment;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

readonly class MailerService
{
    public function __construct(
        private MailerInterface $mailer,
        private LoggerInterface $logger,
        private UrlGeneratorInterface $urlGenerator,
        #[Autowire('%env(ADMIN_EMAIL)%')]
        private string $adminEmail = 'grischko.kevin@gmail.com',
        #[Autowire('%env(FROM_EMAIL)%')]
        private string $fromEmail = 'noreply@hardwarehouse.fr',
    ) {
    }

    public function sendWelcomeMail(string $userEmail): bool
    {
        $validatedEmail = $this->validateEmail($userEmail);
        if (!$validatedEmail) {
            $this->logger->error("L'adresse e-mail n'est pas une adresse valide", [
                'email' => $userEmail,
            ]);

            return false;
        }

        $sent = $this->sendTemplatedEmail(
            $userEmail,
            'Bienvenue',
            'emails/welcome.html.twig',
            [
                'userEmail' => $userEmail,
                // Route localisée (/fr/connexion, /en/login) : l'ancien lien /login ne correspondait à aucune route
                'loginUrl' => $this->urlGenerator->generate('app.login', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]
        );

        if ($sent) {
            $this->logger->info('Email de bienvenue envoyé', [
                'recipient' => $userEmail,
            ]);
        }

        return $sent;
    }

    /**
     * Confirmation envoyée une fois la commande payée ; une commande sans compte passée avant
     * l'enregistrement de l'e-mail n'en reçoit pas.
     *
     * @param array<string, string> $attachments chemin du fichier => nom proposé au client
     */
    public function sendOrderConfirmation(Order $order, array $attachments = []): bool
    {
        return $this->sendToCustomer($order, 'Confirmation de votre commande %s', 'emails/order/confirmation.html.twig', attachments: $attachments);
    }

    public function sendOrderShipped(Order $order, Shipment $shipment): bool
    {
        return $this->sendToCustomer($order, 'Votre commande %s est expédiée', 'emails/order/shipped.html.twig', ['shipment' => $shipment]);
    }

    public function sendOrderDelivered(Order $order): bool
    {
        return $this->sendToCustomer($order, 'Votre commande %s est livrée', 'emails/order/delivered.html.twig');
    }

    /** Accusé de réception de la rétractation, sur un support durable (article L221-21) : la déclaration et sa date. */
    public function sendWithdrawalAcknowledgment(Order $order): bool
    {
        return $this->sendToCustomer($order, 'Votre rétractation pour la commande %s', 'emails/order/withdrawal.html.twig');
    }

    /** Avoir joint au remboursement, sous le nom proposé au client. */
    public function sendOrderRefunded(Order $order, CreditNote $creditNote, string $creditNotePath): bool
    {
        return $this->sendToCustomer($order, 'Votre commande %s est remboursée', 'emails/order/refunded.html.twig', ['credit_note' => $creditNote], [
            $creditNotePath => \sprintf('avoir-%s.pdf', $creditNote->getReference()),
        ]);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function sendAdminNotification(string $subject, string $message, array $context = [], ?string $adminMail = null): bool
    {
        $validatedEmail = $this->validateEmail($adminMail ?? $this->adminEmail);
        if (!$validatedEmail) {
            $this->logger->error("L'adresse e-mail n'est pas une adresse valide", [
                'email' => $adminMail ?? $this->adminEmail,
            ]);

            return false;
        }

        $sent = $this->sendTemplatedEmail(
            $this->adminEmail,
            '[ADMIN] '.$subject,
            'emails/admin/notification.html.twig',
            [
                'message' => $message,
                'context' => $context,
                'timestamp' => new \DateTime(),
            ]
        );

        if ($sent) {
            $this->logger->info('Notification admin envoyé', [
                'subject' => $subject,
                'context' => $context,
            ]);
        }

        return $sent;
    }

    /**
     * @param array<string, mixed>  $context
     * @param array<string, string> $attachments chemin du fichier => nom proposé au destinataire
     *
     * @return bool false si le transport a refusé l'envoi (l'erreur est journalisée)
     */
    public function sendTemplatedEmail(string $to, string $subject, string $template, array $context = [], ?string $replyTo = null, array $attachments = []): bool
    {
        try {
            // Toujours l'adresse de la boutique en expéditeur : le serveur d'envoi refuse de signer pour un autre domaine,
            // et un expéditeur étranger échoue aux contrôles SPF et DMARC du destinataire
            $email = new TemplatedEmail()
                ->from($this->fromEmail)
                ->to($to)
                ->subject($subject)
                ->htmlTemplate($template)
                ->context($context);
            foreach ($attachments as $path => $name) {
                $email->attachFromPath($path, $name);
            }
            if (null !== $replyTo) {
                $email->replyTo($replyTo);
            }
            $this->mailer->send($email);

            return true;
        } catch (TransportExceptionInterface $e) {
            // Journalisé et signalé à l'appelant : passé sous silence, un échec se lisait comme un envoi réussi
            $this->logger->error('Erreur lors de l\'envoi de l\'email template', [
                'error' => $e->getMessage(),
                'recipient' => $to,
                'subject' => $subject,
            ]);

            return false;
        }
    }

    /**
     * Les e-mails d'une commande partent en français : une commande n'enregistre pas la langue de son client.
     *
     * @param string               $subject     objet, avec %s pour la référence de la commande
     * @param array<string, mixed> $context
     * @param array<string, string> $attachments
     */
    private function sendToCustomer(Order $order, string $subject, string $template, array $context = [], array $attachments = []): bool
    {
        $email = $order->getCustomerEmail();
        if (null === $email || !$this->validateEmail($email)) {
            $this->logger->warning('Order email not sent: no valid customer email', [
                'reference' => $order->getReference(),
                'template' => $template,
            ]);

            return false;
        }

        return $this->sendTemplatedEmail(
            $email,
            sprintf($subject, $order->getReference()),
            $template,
            ['order' => $order, ...$context],
            attachments: $attachments,
        );
    }

    private function validateEmail(string $email): bool
    {
        // Validation native de PHP : l'expression maison refusait le + (prenom+boutique@…), adresse que l'inscription
        // et la commande acceptent, et ces clients ne recevaient plus aucun e-mail
        return false !== filter_var($email, \FILTER_VALIDATE_EMAIL);
    }
}
