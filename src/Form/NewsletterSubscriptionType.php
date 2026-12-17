<?php

declare(strict_types=1);

namespace App\Form;

use App\DTO\Newsletter\NewsletterSubscriptionData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Formulaire de la newsletter du pied de page. website est un champ piège : masqué, hors de la tabulation, il n'est
 * rempli que par un robot.
 */
final class NewsletterSubscriptionType extends AbstractType
{
    #[\Override]
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('email', EmailType::class, [
                'label' => 'footer.newsletter.label',
                'attr' => ['placeholder' => 'footer.newsletter.placeholder', 'autocomplete' => 'email'],
            ])
            ->add('website', TextType::class, [
                'label' => 'newsletter.honeypot',
                'required' => false,
                'attr' => ['tabindex' => '-1', 'autocomplete' => 'off'],
            ]);
    }

    #[\Override]
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => NewsletterSubscriptionData::class]);
    }
}
