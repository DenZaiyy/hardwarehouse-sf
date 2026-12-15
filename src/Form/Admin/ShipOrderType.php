<?php

declare(strict_types=1);

namespace App\Form\Admin;

use App\DTO\Admin\ShipOrderData;
use App\Entity\Carrier;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Expédition d'une commande depuis l'administration : le transporteur et le numéro de suivi.
 */
final class ShipOrderType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('carrier', EntityType::class, [
                'class' => Carrier::class,
                'choice_label' => 'name',
                'label' => 'order.ship.carrier',
                'placeholder' => 'order.ship.carrier_placeholder',
            ])
            // TextType retire les espaces autour de la saisie : un numéro fait d'espaces arrive vide et NotBlank le refuse
            ->add('trackingNumber', TextType::class, [
                'label' => 'order.ship.tracking_number',
                'help' => 'order.ship.tracking_help',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => ShipOrderData::class,
            'translation_domain' => 'admin',
        ]);
    }
}
