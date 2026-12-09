<?php

declare(strict_types=1);

namespace App\Form\User;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Confirmation de la suppression d'un compte (B9) : le mot de passe actuel, vérifié contre le compte connecté.
 */
final class DeleteAccountFormType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('password', PasswordType::class, [
                // Jamais écrit dans le compte : il ne sert qu'à prouver que la demande vient de son titulaire
                'mapped' => false,
                'constraints' => [
                    new Sequentially([
                        new NotBlank(
                            message: $this->translator->trans('user.changePassword.current.constraint.not_blank')
                        ),
                        new UserPassword(
                            message: $this->translator->trans('user.changePassword.current.constraint.invalid')
                        ),
                    ]),
                ],
                'attr' => [
                    'autocomplete' => 'current-password',
                ],
                'label' => $this->translator->trans('user.delete.password'),
                'required' => true,
                'toggle' => true,
            ])
            ->add('submit', SubmitType::class, [
                'label' => $this->translator->trans('user.delete.submit'),
            ])
        ;
    }
}
