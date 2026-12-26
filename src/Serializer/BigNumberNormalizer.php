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

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\Exception\MathException;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @see \App\Tests\Serializer\BigNumberNormalizerTest
 */
// '*' makes this available to every named serializer (default, import_export, ...), not just the default one.
#[AutoconfigureTag('serializer.normalizer', ['serializer' => ['*']])]
class BigNumberNormalizer implements NormalizerInterface, DenormalizerInterface
{

    public function supportsNormalization($data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof BigNumber;
    }

    public function normalize($object, ?string $format = null, array $context = []): string
    {
        if (!$object instanceof BigNumber) {
            throw new \InvalidArgumentException('This normalizer only supports BigNumber objects!');
        }

        return (string) $object;
    }

    /**
     * @return bool[]
     */
    public function getSupportedTypes(?string $format): array
    {
        return [
            BigNumber::class => true,
            BigDecimal::class => true,
        ];
    }

    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): BigNumber|null
    {
        if (!is_a($type, BigNumber::class, true)) {
            throw new \InvalidArgumentException('This normalizer only supports BigNumber objects!');
        }

        //An empty cell in an imported CSV/XLSX file means no value
        if ($data === '') {
            return null;
        }

        if (!is_string($data) && !is_int($data) && !is_float($data)) {
            throw $this->createException('The value must be a number.', $data, $context);
        }

        try {
            //Use the shortest decimal representation of floats, so that 0.1 does not become 0.1000000000000000055...
            return $type::of(is_float($data) ? BigDecimal::fromFloatShortest($data) : $data);
        } catch (MathException $e) {
            throw $this->createException('The value is not a valid number.', $data, $context, $e);
        }
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        //Other values are rejected in denormalize(). Otherwise, the generic object normalizer would create a broken number from them
        return $data !== null && !$data instanceof BigNumber && is_subclass_of($type, BigNumber::class);
    }

    private function createException(string $message, mixed $data, array $context, ?\Throwable $previous = null): NotNormalizableValueException
    {
        return NotNormalizableValueException::createForUnexpectedDataType($message, $data, ['string', 'number'],
            $context['deserialization_path'] ?? null, true, 0, $previous);
    }
}
