<?php

declare(strict_types=1);

namespace App\Controller\User\Profile;

use App\Entity\Address;
use App\Entity\User;
use App\Enum\AddressType;
use App\Form\User\ChangePasswordFormType;
use App\Form\User\DeleteAccountFormType;
use App\Form\User\UpdateInfosFormType;
use App\Repository\OrderRepository;
use App\Service\ImageUploadService;
use App\Service\User\AccountDeletionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route('/profile', name: 'profile.')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class ProfileController extends AbstractController
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly EntityManagerInterface $em,
        private readonly ImageUploadService $uploadService,
    ) {
    }

    // Hors du sitemap : la page exige une connexion, un robot n'y trouverait qu'une redirection
    #[Route('', name: 'index')]
    public function index(OrderRepository $orders): Response
    {
        $user = $this->checkCurrentUser($this->getUser());

        return $this->render('user/profile/index.html.twig', [
            'user' => $user,
            'deliveryDefaultAddress' => $this->em->getRepository(Address::class)->findOneBy(['user' => $user, 'is_default' => true, 'type' => AddressType::DELIVERY]),
            'lastOrder' => $orders->findLatestForCustomer($user),
        ]);
    }

    #[Route('/infos', name: 'infos')]
    public function updateInfos(Request $request): Response
    {
        $user = $this->checkCurrentUser($this->getUser());

        $form = $this->createForm(UpdateInfosFormType::class, $user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var User $data */
            $data = $form->getData();

            /** @var ?UploadedFile $avatar */
            $avatar = $form->get('avatar')->getData();
            if ($avatar instanceof UploadedFile) {
                $uploadedAvatar = $this->uploadService->uploadAvatar($avatar, $user);

                $user->setAvatar($uploadedAvatar);
            }

            $email = $data->getEmail();

            if ($email !== $user->getEmail()) {
                // check if email not exists
                if ($this->em->getRepository(User::class)->findOneBy(['email' => $email])) {
                    $this->addFlash('danger', $this->translator->trans('user.update.infos.email.already_exists'));
                }

                if (null !== $email) {
                    $user->setEmail($email);
                }
            }

            $this->em->flush();
            $this->addFlash('success', $this->translator->trans('user.update.infos.success'));

            // Si requête Turbo, retourne des streams
            if ($request->headers->has('Turbo-Frame') || 'turbo_stream' === $request->getPreferredFormat()) {
                $defaultAddress = $this->em->getRepository(Address::class)->findOneBy(['user' => $user, 'is_default' => true]);

                return $this->render('user/profile/_infos_stream.html.twig', [
                    'user' => $user,
                    'defaultAddress' => $defaultAddress,
                ], new Response('', Response::HTTP_OK, [
                    'Content-Type' => 'text/vnd.turbo-stream.html',
                ]));
            }

            return $this->redirectToRoute('profile.index', [], Response::HTTP_SEE_OTHER);
        }

        // Le formulaire et non sa vue : render() répond 422 s'il est invalide, sans quoi Turbo n'affiche pas les erreurs
        return $this->render('user/profile/infos.html.twig', [
            'user' => $user,
            'form' => $form,
        ]);
    }

    #[Route('/password', name: 'password')]
    public function updatePassword(Request $request, UserPasswordHasherInterface $hasher, EntityManagerInterface $entityManager): Response
    {
        $user = $this->checkCurrentUser($this->getUser());

        $form = $this->createForm(ChangePasswordFormType::class, $user);
        $form->handleRequest($request);

        // Le mot de passe actuel est vérifié par le formulaire (contrainte UserPassword)
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var string $newPassword */
            $newPassword = $form->get('plainPassword')->getData();
            $user->setPassword($hasher->hashPassword($user, $newPassword));

            // Cette session garde le nouveau hachage et reste ouverte, les autres se ferment (User::isEqualTo())
            $entityManager->flush();

            $this->addFlash('success', $this->translator->trans('user.password.changed'));

            // Flux réservé à la fenêtre modale (en-tête Turbo-Frame) : Turbo annonce le format turbo_stream à chaque
            // envoi de formulaire, la page Mot de passe recevait donc le flux du profil au lieu d'être redirigée
            if ($request->headers->has('Turbo-Frame')) {
                $defaultAddress = $this->em->getRepository(Address::class)->findOneBy(['user' => $user, 'is_default' => true]);

                return $this->render('user/profile/_infos_stream.html.twig', [
                    'user' => $user,
                    'defaultAddress' => $defaultAddress,
                ], new Response('', Response::HTTP_OK, [
                    'Content-Type' => 'text/vnd.turbo-stream.html',
                ]));
            }

            return $this->redirectToRoute('profile.index');
        }

        // Le formulaire lui-même, et non sa vue : render() répond alors 422 s'il est invalide, ce que Turbo exige
        // pour afficher les erreurs (un mot de passe actuel faux, par exemple)
        return $this->render('user/profile/password.html.twig', [
            'user' => $user,
            'form' => $form,
        ]);
    }

    /** Suppression du compte par son titulaire (B9) : commandes et factures conservées, sans lien avec lui. */
    #[Route('/delete', name: 'delete', methods: ['GET', 'POST'])]
    public function delete(Request $request, AccountDeletionService $deletion, Security $security): Response
    {
        $user = $this->checkCurrentUser($this->getUser());

        // Une commande en cours ou un compte administrateur : le motif s'affiche à la place du formulaire
        $refusal = $deletion->refusal($user);
        if (null !== $refusal) {
            // Envoi refusé (commande passée dans un autre onglet) : Turbo n'affiche la réponse d'un formulaire que si
            // elle redirige, la page relue montre alors le motif
            if ($request->isMethod('POST')) {
                return $this->redirectToRoute('profile.delete', [], Response::HTTP_SEE_OTHER);
            }

            return $this->render('user/profile/delete.html.twig', ['refusal' => $refusal]);
        }

        $form = $this->createForm(DeleteAccountFormType::class);
        $form->handleRequest($request);

        // Le mot de passe actuel confirme la demande (contrainte UserPassword)
        if ($form->isSubmitted() && $form->isValid()) {
            $deletion->delete($user);

            // Cette session se ferme ici, les autres à leur requête suivante (le compte n'existe plus). Le jeton
            // CSRF du formulaire protège déjà la demande : celui de la déconnexion n'a pas lieu d'être vérifié
            $security->logout(false);
            $this->addFlash('success', $this->translator->trans('user.delete.success'));

            return $this->redirectToRoute('homepage', [], Response::HTTP_SEE_OTHER);
        }

        // Le formulaire et non sa vue : render() répond 422 s'il est invalide, ce que Turbo exige
        return $this->render('user/profile/delete.html.twig', [
            'refusal' => null,
            'form' => $form,
        ]);
    }

    private function checkCurrentUser(#[CurrentUser] ?UserInterface $user): User
    {
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException($this->translator->trans('user.update.infos.not_logged.message'));
        }

        return $user;
    }
}
