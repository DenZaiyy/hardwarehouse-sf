<?php

namespace App\Controller\Page;

use App\DTO\Form\Contact\ContactFormDto;
use App\Form\Contact\ContactFormType;
use App\Service\MailerService;
use App\Service\RateLimiterService;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ContactController extends AbstractController
{
    public function __construct(
        private readonly RateLimiterService $rateLimiter,
        private readonly MailerService $mailerService,
        private readonly TranslatorInterface $translator,
        private readonly LoggerInterface $logger,
        // La boîte de l'administrateur, et non l'adresse d'expédition, que personne ne lit
        #[Autowire('%env(ADMIN_EMAIL)%')]
        private readonly string $adminEmail,
    ) {
    }

    #[Route('/contact', name: 'app.contact')]
    public function index(Request $request): Response
    {
        if (!$this->rateLimiter->checkContact()) {
            $retryAfter = $this->rateLimiter->getRetryAfter();
            $this->addFlash('danger', $this->translator->trans('rate_limit.too_many', ['%seconds%' => $retryAfter]));

            return $this->redirectToRoute('app.contact');
        }

        $contact = new ContactFormDto();
        $form = $this->createForm(ContactFormType::class, $contact);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $email = $contact->email;
            $name = $contact->name;
            $subject = $contact->subject;
            $message = $contact->message;

            try {
                $sent = $this->mailerService->sendTemplatedEmail(
                    $this->adminEmail,
                    '[CONTACT] '.$name,
                    'emails/contact/contact.html.twig',
                    [
                        'name' => $name,
                        'contactEmail' => $email,
                        'subject' => $subject,
                        'message' => $message,
                        'timestamp' => new \DateTime(),
                    ],
                    // Le visiteur en adresse de réponse seulement, l'expéditeur reste la boutique
                    replyTo: $email,
                );
            } catch (\Exception $exception) {
                // Le détail (serveur de messagerie, adresse, identifiants) reste dans le journal, jamais à l'écran
                $this->logger->error('Envoi du message de contact impossible.', ['exception' => $exception]);
                $sent = false;
            }

            if (!$sent) {
                $this->addFlash('danger', $this->translator->trans('contact.flash.error'));

                return $this->redirectToRoute('app.contact');
            }

            $this->addFlash('success', $this->translator->trans('contact.flash.sent'));

            return $this->redirectToRoute('app.contact');
        }

        // Le formulaire et non sa vue : render() répond 422 s'il est invalide, sans quoi Turbo n'affiche pas les erreurs
        return $this->render('contact/index.html.twig', [
            'form' => $form,
        ]);
    }
}
