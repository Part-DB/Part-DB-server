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

namespace App\Tests\DataTables\Filters\Constraints;

use App\DataTables\Filters\Constraints\InstanceOfConstraint;
use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\UserLoginLogEntry;
use App\Entity\LogSystem\UserLogoutLogEntry;
use App\Entity\LogSystem\UserNotAllowedLogEntry;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[CoversClass(InstanceOfConstraint::class)]
final class InstanceOfConstraintTest extends KernelTestCase
{
    private ?EntityManagerInterface $entityManager = null;
    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $entries = [new UserLoginLogEntry('127.0.0.1'), new UserLogoutLogEntry('127.0.0.1'), new UserNotAllowedLogEntry('/test')];
        foreach ($entries as $entry) {
            $this->entityManager->persist($entry);
        }
        $this->entityManager->flush();
        $this->ids = array_map(static fn(AbstractLogEntry $e): int => $e->getID(), $entries);
    }

    /**
     * @return list<class-string>
     */
    private function matchingClasses(InstanceOfConstraint $constraint): array
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('log')
            ->from(AbstractLogEntry::class, 'log')
            ->where('log.id IN (:__ids)')
            ->setParameter('__ids', $this->ids)
            ->orderBy('log.id');
        $constraint->apply($qb);

        return array_map(static fn(object $o): string => $o::class, $qb->getQuery()->getResult());
    }

    public static function operatorProvider(): \Iterator
    {
        yield ['ANY', [UserLoginLogEntry::class], [UserLoginLogEntry::class]];
        yield ['ANY', [UserLoginLogEntry::class, UserNotAllowedLogEntry::class], [UserLoginLogEntry::class, UserNotAllowedLogEntry::class]];
        yield ['NONE', [UserLoginLogEntry::class], [UserLogoutLogEntry::class, UserNotAllowedLogEntry::class]];
        yield ['NONE', [UserLoginLogEntry::class, UserLogoutLogEntry::class], [UserNotAllowedLogEntry::class]];
        //The abstract base class matches every subclass
        yield ['ANY', [AbstractLogEntry::class], [UserLoginLogEntry::class, UserLogoutLogEntry::class, UserNotAllowedLogEntry::class]];
        yield ['NONE', [AbstractLogEntry::class], []];
    }

    #[DataProvider('operatorProvider')]
    public function testOperators(string $operator, array $classes, array $expected): void
    {
        $constraint = (new InstanceOfConstraint('log'))->setOperator($operator)->setValue($classes);

        $this->assertSame($expected, $this->matchingClasses($constraint));
    }

    public function testDisabledConstraintDoesNotFilter(): void
    {
        $constraint = new InstanceOfConstraint('log');
        $this->assertFalse($constraint->isEnabled());
        $this->assertCount(3, $this->matchingClasses($constraint));

        $constraint->setOperator('ANY');
        $this->assertFalse($constraint->isEnabled());
        $this->assertCount(3, $this->matchingClasses($constraint));
    }

    public function testInvalidOperatorThrows(): void
    {
        $constraint = (new InstanceOfConstraint('log'))->setOperator('ALL')->setValue([UserLoginLogEntry::class]);

        $this->expectException(\RuntimeException::class);
        $this->matchingClasses($constraint);
    }
}
