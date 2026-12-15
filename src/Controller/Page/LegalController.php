<?php

declare(strict_types=1);

namespace App\Controller\Page;

use App\Repository\CarrierRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pages légales et d'information. Chaque texte a un gabarit par langue (templates/legal/{fr,en}/), le français faisant
 * foi : ce sont des documents, pas des messages d'interface. Dans un catalogue de traduction, leurs liens et leur mise
 * en forme demanderaient |raw (le filtre trans échappe sa sortie) ou des phrases coupées autour de chaque lien,
 * intraduisibles. Les titres, eux, passent par le domaine title comme ceux des autres pages.
 */
final class LegalController extends AbstractController
{
    /**
     * @param array{name: string, address: string, siret: string, vat_number: string, notice: string} $seller
     */
    public function __construct(
        #[Autowire(param: 'app.invoice_seller')]
        private readonly array $seller,
    ) {
    }

    #[Route(path: ['fr' => '/mentions-legales', 'en' => '/legal-notice'], name: 'legal.notice', methods: ['GET'])]
    public function notice(Request $request): Response
    {
        return $this->renderLocalized($request, 'notice');
    }

    #[Route(path: ['fr' => '/cgv', 'en' => '/terms-of-sale'], name: 'legal.terms_of_sale', methods: ['GET'])]
    public function termsOfSale(Request $request): Response
    {
        return $this->renderLocalized($request, 'terms_of_sale', ['seller' => $this->seller]);
    }

    #[Route(path: ['fr' => '/cgu', 'en' => '/terms-of-use'], name: 'legal.terms_of_use', methods: ['GET'])]
    public function termsOfUse(Request $request): Response
    {
        return $this->renderLocalized($request, 'terms_of_use');
    }

    #[Route(path: ['fr' => '/confidentialite', 'en' => '/privacy'], name: 'legal.privacy', methods: ['GET'])]
    public function privacy(Request $request): Response
    {
        return $this->renderLocalized($request, 'privacy');
    }

    #[Route(path: ['fr' => '/a-propos', 'en' => '/about'], name: 'page.about', methods: ['GET'])]
    public function about(Request $request): Response
    {
        return $this->renderLocalized($request, 'about');
    }

    #[Route(path: ['fr' => '/livraison', 'en' => '/shipping'], name: 'page.shipping', methods: ['GET'])]
    public function shipping(Request $request, CarrierRepository $carriers): Response
    {
        return $this->renderLocalized($request, 'shipping', ['carriers' => $carriers->findBy([], ['price' => 'ASC'])]);
    }

    #[Route(path: ['fr' => '/retours', 'en' => '/returns'], name: 'page.returns', methods: ['GET'])]
    public function returns(Request $request): Response
    {
        return $this->renderLocalized($request, 'returns');
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function renderLocalized(Request $request, string $page, array $parameters = []): Response
    {
        // La locale vient de la route (fr ou en) : le gabarit existe toujours
        return $this->render(\sprintf('legal/%s/%s.html.twig', $request->getLocale(), $page), $parameters);
    }
}
