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


namespace App\Serializer\APIPlatform;

use App\Entity\Parts\PartAssociation;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Adds the type of part associations to the API. The serializer omits it, as "type" is also the name of the
 * discriminator property of AbstractDBElement, and part associations have no value for this.
 *
 * Associations contained in a part only describe the other part briefly. Otherwise, all details of the other part would be
 * returned too, including its associations with further parts and so on.
 */
final class PartAssociationNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;

    /** @var PartAssociation|null The association which is currently passed to the next normalizer (see PartTagsNormalizer) */
    private ?PartAssociation $current = null;

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        if (!$data instanceof PartAssociation) {
            throw new \InvalidArgumentException('This normalizer only supports PartAssociation objects!');
        }

        $embedded = in_array('part:read', (array) ($context[AbstractNormalizer::GROUPS] ?? []), true);
        if ($embedded) {
            $context[AbstractNormalizer::GROUPS] = ['part_assoc:read', 'api:basic:read'];
            unset($context['cache_key']);
        }

        $previous = $this->current;
        $this->current = $data;
        try {
            $result = $this->normalizer->normalize($data, $format, $context);
        } finally {
            $this->current = $previous;
        }

        //The part containing the association is only returned as IRI, to prevent a circular reference
        if ($embedded && is_array($result)) {
            foreach (['owner', 'other'] as $side) {
                if (is_string($result[$side] ?? null)) {
                    unset($result[$side]);
                }
            }
        }

        //Respect the properties filter. The result can also be just an IRI
        $attributes = $context[AbstractNormalizer::ATTRIBUTES] ?? null;
        if (is_array($result) && (!is_array($attributes) || in_array('type', $attributes, true))) {
            $result['type'] = $this->normalizer->normalize($data->getType(), $format);
        }

        return $result;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof PartAssociation && $data !== $this->current
            && in_array('part_assoc:read', (array) ($context['groups'] ?? []), true);
    }

    /**
     * @return bool[]
     */
    public function getSupportedTypes(?string $format): array
    {
        return [PartAssociation::class => false];
    }
}
