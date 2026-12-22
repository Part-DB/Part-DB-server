<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as published
 * by the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

declare(strict_types=1);

namespace App\Form\AdminPages;

use App\Form\Permissions\PermissionsType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;

class GroupAdminForm extends AbstractType
{
    public function __construct(private readonly Security $security)
    {
    }

    public function getParent(): string
    {
        return BaseEntityAdminForm::class;
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $entity = $options['data'];
        $is_new = null === $entity->getID();

        //Groups inherit the permissions of their parent group, so changing the parent requires the edit_permissions permission
        if ($builder->has('parent') && !$this->security->isGranted('edit_permissions', $entity)) {
            $parentField = $builder->get('parent');
            $builder->add('parent', $parentField->getType()->getInnerType()::class,
                array_merge($parentField->getOptions(), ['disabled' => true]));
        }

        $builder->add('enforce2FA', CheckboxType::class, [
            'required' => false,
            'label' => 'group.edit.enforce_2fa',
            'help' => 'group.edit.enforce_2fa.help',
            'disabled' => !$this->security->isGranted($is_new ? 'create' : 'edit', $entity),
        ]);

        $builder->add('permissions', PermissionsType::class, [
            'mapped' => false,
            'data' => $builder->getData(),
            'disabled' => !$this->security->isGranted('edit_permissions', $entity),
            'show_presets' => $this->security->isGranted('edit_permissions', $entity) && !$is_new && !$options['disabled'],
        ]);
    }
}
