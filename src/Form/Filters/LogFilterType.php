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
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\AccessMethod;
use App\Entity\LogSystem\LogLevel;
use App\Entity\LogSystem\LogTargetType;
use App\Form\Filters\Constraints\DateTimeConstraintType;
use App\Form\Filters\Constraints\EnumConstraintType;
use App\Form\Filters\Constraints\InstanceOfConstraintType;
use App\Form\Filters\Constraints\NumberConstraintType;
use App\Form\Filters\Constraints\UserEntityConstraintType;
use App\Form\Filters\Constraints\UuidConstraintType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ResetType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class LogFilterType extends AbstractType
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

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
            'choices' => $this->getEventTypeChoices(),
        ]);

        $builder->add('user', UserEntityConstraintType::class, [
            'label' => 'log.user',
        ]);

        $builder->add('targetType', EnumConstraintType::class, [
            'label' => 'log.target_type',
            'enum_class' => LogTargetType::class,
            'choice_label' => static fn(LogTargetType $type): string => $type->getLabelKey(),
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

    /**
     * Returns all log entry classes known to doctrine, with the translation keys of their labels as keys.
     * @return array<string, class-string<AbstractLogEntry>>
     */
    private function getEventTypeChoices(): array
    {
        $choices = [];
        /** @var class-string<AbstractLogEntry> $class */
        foreach ($this->em->getClassMetadata(AbstractLogEntry::class)->discriminatorMap as $class) {
            $choices[$class::getTypeLabelKey()] = $class;
        }

        return $choices;
    }
}
