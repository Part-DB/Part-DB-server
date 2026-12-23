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

namespace App\Services\AdminPages;

use App\Entity\Base\AbstractDBElement;
use App\Entity\Base\AbstractPartsContainingDBElement;
use App\Entity\Base\AbstractStructuralDBElement;
use App\Repository\AbstractPartsContainingRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;

use function Symfony\Component\Translation\t;

/**
 * Contains the checks and the logic for deleting elements managed via the admin pages, so that they also apply if an
 * element is deleted in another way (e.g. by undoing its creation).
 */
final readonly class AdminDeleteHelper
{
    public function __construct(
        private AdminCrudRegistry $registry,
        #[AutowireLocator(AdminPageExtensionInterface::class)]
        private ContainerInterface $extensions,
        private EntityManagerInterface $em,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Checks if the given element can be deleted. If not, a flash message with the reason is added.
     * Elements without an admin page are always considered deletable.
     */
    public function checkDelete(AbstractDBElement $entity): bool
    {
        if (!$this->checkContainsNoParts($entity)) {
            return false;
        }

        //Use the metadata, as the entity could be a proxy
        $class = $this->em->getClassMetadata($entity::class)->getName();
        $extensionClass = $this->registry->hasConfig($class) ? $this->registry->getConfig($class)->getExtensionClass() : null;
        if ($extensionClass === null || !$this->extensions->has($extensionClass)) {
            return true;
        }

        return $this->extensions->get($extensionClass)->checkDelete($entity);
    }

    /**
     * Checks that there are no parts using the given element. Otherwise, a flash message is added.
     */
    public function checkContainsNoParts(AbstractDBElement $entity): bool
    {
        if ($entity instanceof AbstractPartsContainingDBElement) {
            /** @var AbstractPartsContainingRepository $repo */
            $repo = $this->em->getRepository($entity::class); //@phpstan-ignore-line
            if ($repo->getPartsCount($entity) > 0) {
                /** @var Session $session */
                $session = $this->requestStack->getSession();
                $session->getFlashBag()->add('error', t('entity.delete.must_not_contain_parts', ['%PATH%' => $entity->getFullPath()]));

                return false;
            }
        }

        return true;
    }

    /**
     * Removes the given element (without flushing). Its children are moved to the parent of the element.
     */
    public function remove(AbstractDBElement $entity): void
    {
        if ($entity instanceof AbstractStructuralDBElement) {
            $parent = $entity->getParent();
            foreach ($entity->getSubelements() as $subelement) {
                $subelement->setParent($parent);
                $this->em->persist($subelement);
            }
        }
        $this->em->remove($entity);
    }
}
