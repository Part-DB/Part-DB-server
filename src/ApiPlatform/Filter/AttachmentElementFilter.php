<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\ApiPlatform\Filter;

use ApiPlatform\Doctrine\Orm\Filter\FilterInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\BackwardCompatibleFilterDescriptionTrait;
use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Exception\ItemNotFoundException;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\OpenApiParameterFilterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use App\Entity\Attachments\Attachment;
use Doctrine\ORM\QueryBuilder;

/**
 * Filters attachments by the element they belong to. The element is given as IRI and not as ID like for the EntityFilter,
 * because the IDs are only unique within a type of elements.
 */
final class AttachmentElementFilter implements FilterInterface, OpenApiParameterFilterInterface
{
    use BackwardCompatibleFilterDescriptionTrait;

    public function __construct(private readonly IriConverterInterface $iriConverter)
    {
    }

    public function apply(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $resourceClass, ?Operation $operation = null, array $context = []): void
    {
        $value = $context['parameter']->getValue();
        if (!is_string($value)) {
            throw new InvalidArgumentException('The value of the element filter must be the IRI of an element.');
        }

        try {
            $element = $this->iriConverter->getResourceFromIri($value);
        } catch (ItemNotFoundException) {
            //Like for the other entity filters, an element that does not exist has no results
            $queryBuilder->andWhere('1 = 0');
            return;
        }

        //The element is only mapped in the subclasses of the attachment
        $parameterName = $queryNameGenerator->generateParameterName('element');
        $queryBuilder
            ->andWhere(sprintf('%s.id IN (SELECT element_attachment.id FROM %s element_attachment WHERE element_attachment.element = :%s)',
                $queryBuilder->getRootAliases()[0], $this->getAttachmentClass($element), $parameterName))
            ->setParameter($parameterName, $element);
    }

    /**
     * @return class-string<Attachment>
     */
    private function getAttachmentClass(object $element): string
    {
        foreach (Attachment::ORM_DISCRIMINATOR_MAP as $class) {
            if (is_a($element, $class::ALLOWED_ELEMENT_CLASS)) {
                return $class;
            }
        }

        throw new InvalidArgumentException('The given element can not have attachments.');
    }

    public function getOpenApiParameters(Parameter $parameter): OpenApiParameter
    {
        return new OpenApiParameter(name: $parameter->getKey(), in: 'query', description: 'Filter by the element the attachments belong to, given as IRI (e.g. /api/parts/123).', schema: ['type' => 'string']);
    }
}
