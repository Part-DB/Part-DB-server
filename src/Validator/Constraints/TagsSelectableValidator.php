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

namespace App\Validator\Constraints;

use App\Entity\Parts\Part;
use App\Entity\Parts\Tag;
use App\Repository\Parts\TagRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * @see \App\Tests\Validator\Constraints\TagsSelectableValidatorTest
 */
class TagsSelectableValidator extends ConstraintValidator
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof TagsSelectable) {
            throw new UnexpectedTypeException($constraint, TagsSelectable::class);
        }

        $part = $this->context->getObject();
        if (!$part instanceof Part) {
            return;
        }

        $tags = $part->getTagEntities();

        //The tags the part had when it was loaded are kept, only newly assigned tags are checked
        $kept = [];
        if ($tags instanceof PersistentCollection) {
            foreach ($tags->getSnapshot() as $tag) {
                $kept[$tag->getNameKey()] = true;
            }
        }

        /** @var TagRepository $repo */
        $repo = $this->em->getRepository(Tag::class);

        foreach ($tags as $tag) {
            if (isset($kept[$tag->getNameKey()])) {
                continue;
            }

            //A tag assigned by its name is a new object, which is replaced by the existing tag of its name when saving
            $existing = $tag->getID() !== null ? $tag : $repo->findOneByName($tag->getName());
            if ($existing?->isNotSelectable()) {
                $this->context->buildViolation($constraint->message)
                    ->setParameter('{{ name }}', $existing->getName())
                    ->setParameter('{{ full_path }}', $existing->getFullPath())
                    ->addViolation();
            }
        }
    }
}
