<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\EntityListeners;

use App\Entity\Parts\Category;
use App\Services\LogSystem\ElementUndeleter;
use App\Services\LogSystem\TimeTravel;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group("DB")]
final class HistoryViewFlushGuardTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private TimeTravel $timeTravel;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->timeTravel = self::getContainer()->get(TimeTravel::class);
    }

    public function testNothingCanBeSavedAfterRevertForDisplay(): void
    {
        $category = $this->em->find(Category::class, 1);
        $name = $category->getName();
        $this->timeTravel->revertEntityToTimestamp($category, new \DateTime('-1 year'));
        $category->setName('Old state');

        try {
            $this->em->flush();
            self::fail('The old state was saved');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('reverted for display', $exception->getMessage());
        }

        //Saving is possible again, after the old state was discarded
        $this->em->clear();
        $category = $this->em->find(Category::class, 1);
        self::assertSame($name, $category->getName());
        $category->setName('New state');
        $this->em->flush();
        $this->em->clear();
        self::assertSame('New state', $this->em->find(Category::class, 1)->getName());
    }

    public function testRevertForSavingIsAllowed(): void
    {
        $category = $this->em->find(Category::class, 1);
        $context = $this->timeTravel->revertEntityToTimestamp($category, new \DateTime(), static fn(): bool => true);
        $category->setName('Reverted');
        self::getContainer()->get(ElementUndeleter::class)->flush($context);

        $this->em->clear();
        self::assertSame('Reverted', $this->em->find(Category::class, 1)->getName());
    }
}
