<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Exception\ItemNotFoundException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * A linked entity has its own permissions, which are not checked when it is written as part of another object.
 * Therefore, a nested object for such a relation is only used to reference an existing entity via its "@id", all its
 * other fields are ignored. Only data belonging to the parent object can be created and edited as nested objects.
 *
 * API Platform has one item denormalizer per format, so this must run before all of them.
 */
class LinkedResourceDenormalizer implements DenormalizerInterface
{
    /**
     * The relations to data owned by the parent object, which are writable as nested objects. The preview picture and
     * 3D model of an element are two of its own attachments.
     */
    private const OWNED_ATTRIBUTES = ['attachments', 'parameters', 'partLots', 'master_picture_attachment', 'footprint_3d'];

    public function __construct(
        private readonly IriConverterInterface $iriConverter,
        private readonly ResourceClassResolverInterface $resourceClassResolver,
    ) {
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): object
    {
        $iri = $data['@id'] ?? null;

        if (is_string($iri)) {
            try {
                $resource = $this->iriConverter->getResourceFromIri($iri, $context + ['fetch_data' => true]);
            } catch (ItemNotFoundException|InvalidArgumentException $e) {
                throw $this->createException(sprintf('Invalid IRI "%s".', $iri), $data, $type, $context, $e);
            }

            if ($resource instanceof $type) {
                return $resource;
            }
        }

        throw $this->createException(
            sprintf('Nested documents for attribute "%s" are not allowed. Use IRIs instead.', $this->getAttributeName($context)),
            $data, $type, $context
        );
    }

    private function createException(string $message, mixed $data, string $type, array $context, ?\Throwable $previous = null): NotNormalizableValueException
    {
        return NotNormalizableValueException::createForUnexpectedDataType($message, $data, [$type],
            $context['deserialization_path'] ?? null, true, 0, $previous);
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        //Only nested values of API requests are relevant (file imports use the same serializer)
        if (!is_array($data) || !isset($context['api_denormalize'], $context['deserialization_path'])) {
            return false;
        }

        return !in_array($this->getAttributeName($context), self::OWNED_ATTRIBUTES, true)
            && $this->resourceClassResolver->isResourceClass($type);
    }

    /**
     * Returns the name of the attribute which is currently denormalized, e.g. "storage_location" for the path
     * "partLots[0].storage_location" or "partLots" for "partLots[0]".
     */
    private function getAttributeName(array $context): string
    {
        //Collection keys are chosen by the client and can contain dots and brackets, so remove everything between
        //the first and last bracket before splitting the path
        $path = explode('.', (string) preg_replace('/\[.*\]/s', '', (string) $context['deserialization_path']));

        return end($path);
    }

    public function getSupportedTypes(?string $format): array
    {
        //The support depends on the context, so it can not be cached
        return ['object' => false];
    }
}
