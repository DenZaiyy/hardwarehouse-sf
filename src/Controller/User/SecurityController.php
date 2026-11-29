<?php

namespace App\Controller\User;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

class SecurityController extends AbstractController
{
    #[Route(path: ['en' => '/login', 'fr' => '/connexion'], name: 'app.login', options: ['sitemap' => true])]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if ($this->isGranted('ROLE_USER')) {
            return $this->redirectToRoute('homepage');
        }

        // get the login error if there is one
        $error = $authenticationUtils->getLastAuthenticationError();

        // last username entered by the user
        $lastUsername = $authenticationUtils->getLastUsername();

        return $this->render('security/login.html.twig', [
            'last_username' => $lastUsername,
            'error' => $error,
        ]);
    }

    // Hors du sitemap : la déconnexion redirige toujours
    #[Route(path: ['en' => '/logout', 'fr' => '/deconnexion'], name: 'app.logout')]
    public function logout(): void
    {
        // Le pare-feu intercepte cette route avant le contrôleur : ce corps ne s'exécute jamais (un message ajouté ici
        // n'était donc jamais affiché)
        throw new \LogicException('Route interceptée par la clé logout du pare-feu.');
    }
}
