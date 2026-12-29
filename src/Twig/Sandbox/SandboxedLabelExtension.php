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


namespace App\Twig\Sandbox;

use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\AbstractPartsContainingDBElement;
use App\Entity\Parts\Part;
use App\Repository\AbstractPartsContainingRepository;
use App\Services\EntityURLGenerator;
use App\Services\LabelSystem\LabelTextReplacer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Error\RuntimeError;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

class SandboxedLabelExtension extends AbstractExtension
{
    public function __construct(private readonly LabelTextReplacer $labelTextReplacer, private readonly EntityManagerInterface $em,
        private readonly Security $security, private readonly EntityURLGenerator $entityURLGenerator)
    {

    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('placeholder', fn(string $text, object $label_target) => $this->labelTextReplacer->handlePlaceholderOrReturnNull($text, $label_target)),

            new TwigFunction("associated_parts", $this->associatedParts(...)),
            new TwigFunction("associated_parts_count", $this->associatedPartsCount(...)),
            new TwigFunction("associated_parts_r", $this->associatedPartsRecursive(...)),
            new TwigFunction("associated_parts_count_r", $this->associatedPartsCountRecursive(...)),

            //Replaces the function of EntityExtension
            new TwigFunction('entity_url', $this->entityURL(...)),

            new TwigFunction('debug_vars', $this->debugVars(...), ['needs_context' => true, 'is_safe' => ['html']]),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('placeholders', fn(string $text, object $label_target) => $this->labelTextReplacer->replace($text, $label_target)),
        ];
    }

    /**
     * Returns all parts associated with the given element.
     * @param  AbstractPartsContainingDBElement  $element
     * @return Part[]
     */
    public function associatedParts(AbstractPartsContainingDBElement $element): array
    {
        $this->denyUnlessPartsReadable();

        //The example elements of the label preview are not saved in the database, so they contain no parts
        if ($element->getID() === null) {
            return [];
        }
        /** @var AbstractPartsContainingRepository<AbstractPartsContainingDBElement> $repo */
        $repo = $this->em->getRepository($element::class);
        return $repo->getParts($element);
    }

    public function associatedPartsCount(AbstractPartsContainingDBElement $element): int
    {
        $this->denyUnlessPartsReadable();

        //The example elements of the label preview are not saved in the database, so they contain no parts
        if ($element->getID() === null) {
            return 0;
        }
        /** @var AbstractPartsContainingRepository<AbstractPartsContainingDBElement> $repo */
        $repo = $this->em->getRepository($element::class);
        return $repo->getPartsCount($element);
    }

    public function associatedPartsRecursive(AbstractPartsContainingDBElement $element): array
    {
        $this->denyUnlessPartsReadable();

        //The example elements of the label preview are not saved in the database, so they contain no parts
        if ($element->getID() === null) {
            return [];
        }
        /** @var AbstractPartsContainingRepository<AbstractPartsContainingDBElement> $repo */
        $repo = $this->em->getRepository($element::class);
        return $repo->getPartsRecursive($element);
    }

    public function associatedPartsCountRecursive(AbstractPartsContainingDBElement $element): int
    {
        $this->denyUnlessPartsReadable();

        //The example elements of the label preview are not saved in the database, so they contain no parts
        if ($element->getID() === null) {
            return 0;
        }
        /** @var AbstractPartsContainingRepository<AbstractPartsContainingDBElement> $repo */
        $repo = $this->em->getRepository($element::class);
        return $repo->getPartsCountRecursive($element);
    }

    /**
     * The associated_parts* functions query parts directly from the database, so the read permission of the label
     * target alone is not sufficient: we must ensure that the current user is allowed to read parts at all.
     */
    /**
     * Returns the URL for the given entity and page type (e.g. "info" or "edit").
     */
    public function entityURL(AbstractDBElement $entity, string $method = 'info'): string
    {
        //The example elements of the label preview are not saved in the database, so they have no pages
        return $entity->getID() === null ? '#' : $this->entityURLGenerator->getURL($entity, $method);
    }

    private function denyUnlessPartsReadable(): void
    {
        if (!$this->security->isGranted('read', Part::class)) {
            throw new RuntimeError('You are not allowed to access parts (missing permission "parts.read")!');
        }
    }

    /**
     * Debug helper for label templates: renders a human-readable list of all variables currently available in
     * the twig context (e.g. `element`, `page`, `user`, ...), along with their type. For objects, only the class
     * name is shown, not their content, so it stays consistent with what the sandbox otherwise allows you to see.
     * Intended to be dropped into a template as `{{ debug_vars() }}` while writing it, and removed afterwards.
     */
    public function debugVars(array $context): string
    {
        $lines = [];
        foreach ($context as $name => $value) {
            $lines[] = sprintf('<b>%s</b>: %s', htmlspecialchars((string) $name), $this->describeValue($value));
        }
        sort($lines);

        return implode('<br>', $lines);
    }

    private function describeValue(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_object($value) => htmlspecialchars($value::class),
            is_array($value) => 'array (' . count($value) . ' items)',
            is_scalar($value) => htmlspecialchars((string) $value) . ' (' . gettype($value) . ')',
            default => gettype($value),
        };
    }
}
