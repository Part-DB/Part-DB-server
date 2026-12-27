<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

namespace App\Form\AdminPages;

use App\Entity\ProjectSystem\Project;
use App\Form\ProjectSystem\ProjectBOMEntryCollectionType;
use App\Form\Type\RichTextEditorType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class ProjectAdminForm extends AbstractType
{
    public function __construct(private readonly Security $security)
    {
    }

    public function getParent(): string
    {
        return BaseEntityAdminForm::class;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'validation_groups' => function (FormInterface $form): array {
                $validationGroups = ['Default'];
                if ($form->has('bom_entries')) {
                    $validationGroups[] = 'project_bom';
                }
                return $validationGroups;
            },
        ]);
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $entity = $options['data'];

        $builder->add('description', RichTextEditorType::class, [
            'required' => false,
            'label' => 'part.edit.description',
            'mode' => 'markdown-single_line',
            'empty_data' => '',
            'attr' => [
                'placeholder' => 'part.edit.description.placeholder',
                'rows' => 2,
            ],
        ]);

        //The BOM shows the details of the parts, so it is only available for users who can read parts
        if ($entity instanceof Project && !$entity->requiresPerformanceMode() && $this->security->isGranted('@parts.read')) {
            $builder->add('bom_entries', ProjectBOMEntryCollectionType::class);
        }

        $builder->add('status', ChoiceType::class, [
            'attr' => [
                'class' => 'form-select',
            ],
            'label' => 'project.edit.status',
            'required' => false,
            'empty_data' => '',
            'choices' => [
                'project.status.draft' => 'draft',
                'project.status.planning' => 'planning',
                'project.status.in_production' => 'in_production',
                'project.status.finished' => 'finished',
                'project.status.archived' => 'archived',
            ],
        ]);

        $builder->add('supplySecuredUntil', DateType::class, [
            'label' => 'supply_secured.until',
            'help' => 'project.edit.supply_secured_until.help',
            'widget' => 'single_text',
            'input' => 'datetime_immutable',
            //The date is stored as midnight UTC and must not be shifted by the timezone of the user
            'model_timezone' => 'UTC',
            'view_timezone' => 'UTC',
            'required' => false,
        ]);
        $builder->add('supplySecuredNote', TextareaType::class, [
            'label' => 'supply_secured.note',
            'help' => 'supply_secured.note.help',
            'required' => false,
            'empty_data' => '',
            'attr' => ['rows' => 2],
        ]);
    }
}
