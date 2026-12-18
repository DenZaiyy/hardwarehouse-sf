<?php

declare(strict_types=1);

namespace App\Controller\Page;

use App\DTO\Newsletter\NewsletterSubscriptionData;
use App\Form\NewsletterSubscriptionType;
use App\Service\Newsletter\InvalidSubscriberEmailException;
use App\Service\Newsletter\NewsletterSubscriber;
use App\Service\Newsletter\NewsletterUnavailableException;
use App\Service\RateLimiterService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Newsletter du pied de page : la double confirmation est confiée à Brevo, qui renvoie ensuite vers la page de
 * confirmation. Le même message répond à toute adresse, déjà inscrite ou non.
 */
final class NewsletterController extends AbstractController
{
    /** Les deux variantes du pied de page (mobile, ordinateur), chacune avec son propre formulaire. */
    private const array VARIANTS = ['mobile', 'desktop'];

    public function __construct(
        private readonly NewsletterSubscriber $subscriber,
        private readonly RateLimiterService $rateLimiter,
        private readonly FormFactoryInterface $formFactory,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: ['fr' => '/newsletter', 'en' => '/newsletter'], name: 'newsletter.subscribe', methods: ['POST'])]
    public function subscribe(Request $request): RedirectResponse
    {
        $form = $this->submittedForm($request);
        if (!$form instanceof FormInterface) {
            return $this->back($request);
        }

        if (!$this->rateLimiter->checkNewsletter()) {
            $this->addFlash('danger', $this->translator->trans('rate_limit.too_many', ['%seconds%' => $this->rateLimiter->getRetryAfter()]));

            return $this->back($request);
        }

        // Adresse invalide ou jeton CSRF refusé
        if (!$form->isValid()) {
            $this->addFlash('danger', $this->translator->trans('newsletter.invalid'));

            return $this->back($request);
        }

        $data = $form->getData();
        \assert($data instanceof NewsletterSubscriptionData);
        // Champ piège rempli : un robot. Même réponse qu'une inscription, sans appeler Brevo
        if ('' !== trim((string) $data->website)) {
            $this->addFlash('success', $this->translator->trans('newsletter.subscribed'));

            return $this->back($request);
        }

        try {
            $this->subscriber->subscribe((string) $data->email);
            $this->addFlash('success', $this->translator->trans('newsletter.subscribed'));
        } catch (InvalidSubscriberEmailException) {
            $this->addFlash('danger', $this->translator->trans('newsletter.invalid'));
        } catch (NewsletterUnavailableException) {
            $this->addFlash('warning', $this->translator->trans('newsletter.unavailable'));
        }

        return $this->back($request);
    }

    /** Page vers laquelle Brevo renvoie après le clic dans l'e-mail de confirmation. */
    #[Route(path: ['fr' => '/newsletter/confirmee', 'en' => '/newsletter/confirmed'], name: 'newsletter.confirmed', methods: ['GET'])]
    public function confirmed(): Response
    {
        return $this->render('newsletter/confirmed.html.twig');
    }

    /** @return FormInterface<NewsletterSubscriptionData>|null */
    private function submittedForm(Request $request): ?FormInterface
    {
        foreach (self::VARIANTS as $variant) {
            $form = $this->formFactory->createNamed('newsletter_'.$variant, NewsletterSubscriptionType::class);
            $form->handleRequest($request);
            if ($form->isSubmitted()) {
                return $form;
            }
        }

        return null;
    }

    /** Retour à la page d'origine, du même site seulement : jamais de redirection vers un autre domaine. */
    private function back(Request $request): RedirectResponse
    {
        // L'origine entière (schéma, hôte, port), comme le contrôle CSRF : parse_url() se laisse tromper par une barre
        // oblique inverse avant l'hôte
        $referer = (string) $request->headers->get('referer');
        if (str_starts_with($referer, $request->getSchemeAndHttpHost().'/')) {
            return $this->redirect($referer);
        }

        return $this->redirectToRoute('homepage');
    }
}
