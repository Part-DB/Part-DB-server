<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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
namespace App\Serializer;

use App\Entity\Base\AbstractStructuralDBElement;
use App\Repository\StructuralDBElementRepository;
use App\Entity\UserSystem\Group;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * @see \App\Tests\Serializer\StructuralElementFromNameDenormalizerTest
 */
// '*' makes this available to every named serializer (default, import_export, ...), not just the default one.
#[AutoconfigureTag('serializer.normalizer', ['serializer' => ['*']])]
readonly class StructuralElementFromNameDenormalizer implements DenormalizerInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function supportsDenormalization($data, string $type, ?string $format = null, array $context = []): bool
    {
        //Only denormalize if we are doing a file import operation
        if (!($context['partdb_import'] ?? false)) {
            return false;
        }

        return is_string($data) && is_subclass_of($type, AbstractStructuralDBElement::class);
    }

    /**
     * @template T of AbstractStructuralDBElement
     * @phpstan-param class-string<T> $type
     * @phpstan-return T|null
     */
    public function denormalize($data, string $type, ?string $format = null, array $context = []): AbstractStructuralDBElement|null
    {
        //Retrieve the repository for the given type
        /** @var StructuralDBElementRepository<T> $repo */
        $repo = $this->em->getRepository($type);

        $path_delimiter = $context['path_delimiter'] ?? '->';

        //Never create groups on the fly while importing other entities (e.g. users): Creating groups is a permission-relevant
        //operation, which must not be possible as a side effect.
        $mayCreate = !is_a($type, Group::class, true) || is_a($context['partdb_import_class'] ?? '', Group::class, true);

        if (($context['create_unknown_datastructures'] ?? false) && $mayCreate) {
            $elements = $repo->getNewEntityFromPath($data, $path_delimiter);
            //Persist all new elements
            foreach ($elements as $element) {
                $this->em->persist($element);
            }
            if ($elements === []) {
                return null;
            }
            return end($elements);
        }

        $elements = $repo->getEntityByPath($data, $path_delimiter);
        if ($elements === []) {
            return null;
        }
        return end($elements);
    }

    /**
     * @return bool[]
     */
    public function getSupportedTypes(?string $format): array
    {
        //Cachable value Must be false, because we do an is_string check on data in supportsDenormalization
        return [
            AbstractStructuralDBElement::class => false
        ];
    }
}
