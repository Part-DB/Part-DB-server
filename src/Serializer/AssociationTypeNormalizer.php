<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

declare(strict_types=1);


namespace App\Serializer;

use App\Entity\Parts\AssociationType;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Uses the lowercase names of the association types (e.g. "compatible") in the API, instead of the numbers which are
 * stored in the database.
 */
final class AssociationTypeNormalizer implements NormalizerInterface, DenormalizerInterface
{
    public function normalize(mixed $data, ?string $format = null, array $context = []): string
    {
        if (!$data instanceof AssociationType) {
            throw new \InvalidArgumentException('This normalizer only supports AssociationType objects!');
        }

        return strtolower($data->name);
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof AssociationType;
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): AssociationType
    {
        $names = [];
        foreach (AssociationType::cases() as $case) {
            $names[] = $name = strtolower($case->name);
            if ($data === $name) {
                return $case;
            }
        }

        throw NotNormalizableValueException::createForUnexpectedDataType(
            sprintf('The association type must be one of "%s".', implode('", "', $names)),
            $data, ['string'], $context['deserialization_path'] ?? null, true);
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return $type === AssociationType::class && !$data instanceof AssociationType;
    }

    /**
     * @return bool[]
     */
    public function getSupportedTypes(?string $format): array
    {
        return [AssociationType::class => false];
    }
}
