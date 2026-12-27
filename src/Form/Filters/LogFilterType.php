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
namespace App\Form\Filters;

use App\DataTables\Filters\LogFilter;
use App\Entity\LogSystem\AccessMethod;
use App\Entity\LogSystem\LogLevel;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\LogSystem\PartStockChangedLogEntry;
use App\Entity\LogSystem\CollectionElementDeleted;
use App\Entity\LogSystem\ConfigChangedLogEntry;
use App\Entity\LogSystem\DatabaseUpdatedLogEntry;
use App\Entity\LogSystem\LoginFailedLogEntry;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LegacyInstockChangedLogEntry;
use App\Entity\LogSystem\SecurityEventLogEntry;
use App\Entity\LogSystem\UserLoginLogEntry;
use App\Entity\LogSystem\UserLogoutLogEntry;
use App\Entity\LogSystem\UserNotAllowedLogEntry;
use App\Form\Filters\Constraints\DateTimeConstraintType;
use App\Form\Filters\Constraints\EnumConstraintType;
use App\Form\Filters\Constraints\InstanceOfConstraintType;
use App\Form\Filters\Constraints\NumberConstraintType;
use App\Form\Filters\Constraints\UserEntityConstraintType;
use App\Form\Filters\Constraints\UuidConstraintType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ResetType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class LogFilterType extends AbstractType
{
    protected const TARGET_TYPE_CHOICES = [
        'log.type.collection_element_deleted' => CollectionElementDeleted::class,
        'log.type.database_updated' => DatabaseUpdatedLogEntry::class,
        'log.type.element_created' => ElementCreatedLogEntry::class,
        'log.type.element_deleted' => ElementDeletedLogEntry::class,
        'log.type.element_edited' => ElementEditedLogEntry::class,
        'log.type.security' => SecurityEventLogEntry::class,
        'log.type.user_login' => UserLoginLogEntry::class,
        'log.type.user_logout' => UserLogoutLogEntry::class,
        'log.type.user_not_allowed' => UserNotAllowedLogEntry::class,
        'log.type.login_failed' => LoginFailedLogEntry::class,
        'log.type.config_changed' => ConfigChangedLogEntry::class,
        'log.type.part_stock_changed' => PartStockChangedLogEntry::class,

        //Legacy entries
        'log.type.instock_changed' => LegacyInstockChangedLogEntry::class,
    ];

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'compound' => true,
            'data_class' => LogFilter::class,
            'csrf_protection' => false,
        ]);
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('dbId', NumberConstraintType::class, [
            'label' => 'part.filter.dbId',
            'min' => 1,
            'step' => 1,
        ]);

        $builder->add('timestamp', DateTimeConstraintType::class, [
            'label' => 'log.timestamp',
        ]);



        $builder->add('level', EnumConstraintType::class, [
            'label' => 'log.level',
            'enum_class' => LogLevel::class,
            'choice_label' => fn(LogLevel $level): string => 'log.level.' . $level->toPSR3LevelString(),
        ]);

        $builder->add('eventType', InstanceOfConstraintType::class, [
            'label' => 'log.type',
            'choices' => self::TARGET_TYPE_CHOICES
        ]);

        $builder->add('user', UserEntityConstraintType::class, [
            'label' => 'log.user',
        ]);

        $builder->add('targetType', EnumConstraintType::class, [
            'label' => 'log.target_type',
            'enum_class' => LogTargetType::class,
            'choice_label' => fn(LogTargetType $type): string => match ($type) {
                LogTargetType::NONE => 'log.target_type.none',
                LogTargetType::USER => 'user.label',
                LogTargetType::ATTACHMENT => 'attachment.label',
                LogTargetType::ATTACHMENT_TYPE => 'attachment_type.label',
                LogTargetType::CATEGORY => 'category.label',
                LogTargetType::PROJECT => 'project.label',
                LogTargetType::BOM_ENTRY => 'project_bom_entry.label',
                LogTargetType::FOOTPRINT => 'footprint.label',
                LogTargetType::GROUP => 'group.label',
                LogTargetType::MANUFACTURER => 'manufacturer.label',
                LogTargetType::PART => 'part.label',
                LogTargetType::STORELOCATION => 'storelocation.label',
                LogTargetType::SUPPLIER => 'supplier.label',
                LogTargetType::PART_LOT => 'part_lot.label',
                LogTargetType::CURRENCY => 'currency.label',
                LogTargetType::ORDERDETAIL => 'orderdetail.label',
                LogTargetType::PRICEDETAIL => 'pricedetail.label',
                LogTargetType::MEASUREMENT_UNIT => 'measurement_unit.label',
                LogTargetType::PARAMETER => 'parameter.label',
                LogTargetType::LABEL_PROFILE => 'label_profile.label',
                LogTargetType::PART_ASSOCIATION => 'part_association.label',
                LogTargetType::BULK_INFO_PROVIDER_IMPORT_JOB => 'bulk_info_provider_import_job.label',
                LogTargetType::BULK_INFO_PROVIDER_IMPORT_JOB_PART => 'bulk_info_provider_import_job_part.label',
                LogTargetType::PART_CUSTOM_STATE => 'part_custom_state.label',
                LogTargetType::PLANNED_BUILD => 'planned_build.label',
                LogTargetType::PART_LOT_RESERVATION => 'part_lot_reservation.label',
                LogTargetType::TAG => 'tag.label',
                LogTargetType::CUSTOM_VIEW => 'custom_view.label',
            },
        ]);

        $builder->add('targetId', NumberConstraintType::class, [
            'label' => 'log.target_id',
            'min' => 1,
            'step' => 1,
        ]);

        $builder->add('accessMethod', EnumConstraintType::class, [
            'label' => 'log.access_method',
            'enum_class' => AccessMethod::class,
            'choice_label' => static fn(AccessMethod $m): AccessMethod => $m,
        ]);

        $builder->add('requestId', UuidConstraintType::class, [
            'label' => 'log.request_id',
        ]);

        $builder->add('submit', SubmitType::class, [
            'label' => 'filter.submit',
        ]);

        $builder->add('discard', ResetType::class, [
            'label' => 'filter.discard',
        ]);
    }
}
