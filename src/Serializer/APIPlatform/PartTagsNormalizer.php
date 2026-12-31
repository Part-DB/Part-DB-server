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

use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * Uses a list of names for the tags of a part in the API, instead of the comma separated text of Part::getTags(), which
 * is used for the import and export.
 */
final class PartTagsNormalizer implements NormalizerInterface, NormalizerAwareInterface, DenormalizerInterface, DenormalizerAwareInterface
{
    use NormalizerAwareTrait;
    use DenormalizerAwareTrait;

    private const ALREADY_CALLED = self::class.'::ALREADY_CALLED';

    /**
     * @var Part|null The part which is currently passed to the next normalizer. This is no flag in the context, as this
     * would be passed to other parts contained in this part, whose tags must be converted too.
     */
    private ?Part $current = null;

    public function normalize(mixed $data, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        if (!$data instanceof Part) {
            throw new \InvalidArgumentException('This normalizer only supports Part objects!');
        }

        $previous = $this->current;
        $this->current = $data;
        try {
            $result = $this->normalizer->normalize($data, $format, $context);
        } finally {
            $this->current = $previous;
        }

        //The tags are not contained, if only other properties were requested. The result can also be just an IRI
        if (is_array($result) && is_string($result['tags'] ?? null)) {
            $result['tags'] = Tag::splitNames($result['tags']);
        }

        return $result;
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof Part && $data !== $this->current && in_array('part:read', (array) ($context['groups'] ?? []), true);
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        $context[self::ALREADY_CALLED] = true;

        $tags = $data['tags'];
        if (!is_array($tags) || !array_is_list($tags) || !array_all($tags, static fn(mixed $name): bool => is_string($name))) {
            throw $this->createException('The tags must be a list of tag names.', $tags);
        }
        if (array_any($tags, static fn(string $name): bool => str_contains($name, Tag::SEPARATOR))) {
            throw $this->createException('The name of a tag must not contain a comma.', $tags);
        }
        $data['tags'] = implode(Tag::SEPARATOR, $tags);

        return $this->denormalizer->denormalize($data, $type, $format, $context);
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        return $type === Part::class && !isset($context[self::ALREADY_CALLED])
            && is_array($data) && array_key_exists('tags', $data)
            && in_array('part:write', (array) ($context['groups'] ?? []), true);
    }

    private function createException(string $message, mixed $tags): NotNormalizableValueException
    {
        return NotNormalizableValueException::createForUnexpectedDataType($message, $tags, ['string[]'], 'tags', true);
    }

    /**
     * @return bool[]
     */
    public function getSupportedTypes(?string $format): array
    {
        return [Part::class => false];
    }
}
