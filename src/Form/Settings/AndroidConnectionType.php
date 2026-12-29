<?php

declare(strict_types=1);

namespace App\Form\Settings;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/** @extends AbstractType<array{endpoint: string|null}> */
final class AndroidConnectionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('endpoint', TextType::class, [
            'label' => 'settings.android.field.endpoint',
            'help' => 'settings.android.help.endpoint',
            'required' => true,
            'attr' => ['placeholder' => 'vpn.example.com', 'autocomplete' => 'off'],
            'constraints' => [
                new Assert\NotBlank(message: 'settings.android.error.endpoint_required'),
                new Assert\Length(max: 253, maxMessage: 'settings.android.error.endpoint_invalid'),
                new Assert\Callback([self::class, 'validateEndpoint']),
            ],
        ]);
    }

    public static function validateEndpoint(mixed $value, ExecutionContextInterface $context): void
    {
        if (!is_string($value) || $value === '') {
            return;
        }

        $valid = filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        if (!$valid && preg_match('/^[0-9.]+$/', $value) !== 1) {
            $valid = true;
            foreach (explode('.', $value) as $label) {
                if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/', $label) !== 1) {
                    $valid = false;
                    break;
                }
            }
        }

        if (!$valid) {
            $context->buildViolation('settings.android.error.endpoint_invalid')->addViolation();
        }
    }
}
