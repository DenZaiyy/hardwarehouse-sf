<?php

declare(strict_types=1);

namespace App\Form;

use App\DTO\Withdrawal\WithdrawalLookupData;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Première étape de la rétractation : retrouver la commande par sa référence et l'e-mail utilisé.
 */
final class WithdrawalLookupType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('reference', TextType::class, ['label' => 'withdrawal.lookup.reference', 'help' => 'withdrawal.lookup.reference_help'])
            ->add('email', EmailType::class, ['label' => 'withdrawal.lookup.email']);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => WithdrawalLookupData::class]);
    }
}
