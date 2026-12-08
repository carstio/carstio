<?php

declare(strict_types=1);

namespace App\Form\Settings;

use App\Service\Export\CsvDialect;
use App\Service\Export\DataExportOptions;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * The choices of a data export: how the CSV files are written and whether
 * the uploaded files come along.
 *
 * @extends AbstractType<DataExportOptions>
 */
final class DataExportType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('dialect', EnumType::class, [
                'class' => CsvDialect::class,
                'label' => 'settings.export.field.dialect',
                'choice_label' => static fn (CsvDialect $dialect): string => 'settings.export.dialect.' . $dialect->value,
                'expanded' => true,
            ])
            ->add('includeFiles', CheckboxType::class, [
                'label' => 'settings.export.field.include_files',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => DataExportOptions::class,
        ]);
    }
}
