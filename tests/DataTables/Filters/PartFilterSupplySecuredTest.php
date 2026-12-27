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

namespace App\Tests\DataTables\Filters;

use App\DataTables\Filters\Constraints\AbstractConstraint;
use App\DataTables\Filters\PartFilter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('DB')]
final class PartFilterSupplySecuredTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private PartFilter $filter;
    /** @var Part[] */
    private array $parts;
    private string $timezone;

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        parent::tearDown();
    }

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->filter = self::getContainer()->get(PartFilter::class);

        $category = new Category();
        $category->setName('Supply secured filter test');
        $this->em->persist($category);

        $this->parts = [];
        foreach (['Not secured' => null, 'Secured 2027' => '2027-06-30', 'Secured 2029' => '2029-12-31'] as $name => $date) {
            $part = new Part();
            $part->setName($name);
            $part->setCategory($category);
            $part->setSupplySecuredUntil($date !== null ? new \DateTimeImmutable($date, new \DateTimeZone('UTC')) : null);
            $this->em->persist($part);
            $this->parts[] = $part;
        }
        $this->em->flush();
    }

    /**
     * @return string[]
     */
    private function getFilteredPartNames(AbstractConstraint $constraint): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('part')
            ->from(Part::class, 'part')
            ->where('part IN (:parts)')
            ->setParameter('parts', $this->parts)
            ->orderBy('part.name');
        $constraint->apply($qb);

        return array_map(static fn(Part $part) => $part->getName(), $qb->getQuery()->getResult());
    }

    public function testSupplySecured(): void
    {
        $this->filter->supplySecured->setValue(true);
        $this->assertSame(['Secured 2027', 'Secured 2029'], $this->getFilteredPartNames($this->filter->supplySecured));

        $this->filter->supplySecured->setValue(false);
        $this->assertSame(['Not secured'], $this->getFilteredPartNames($this->filter->supplySecured));
    }

    public function testSupplySecuredUntil(): void
    {
        $constraint = $this->filter->supplySecuredUntil;
        $constraint->setOperator('<');
        $constraint->setValue1(new \DateTimeImmutable('2028-01-01'));
        $this->assertSame(['Secured 2027'], $this->getFilteredPartNames($constraint));

        $constraint->setOperator('>=');
        $this->assertSame(['Secured 2029'], $this->getFilteredPartNames($constraint));
    }

    /**
     * The date is a calendar day, so the timezone of the user must not matter.
     */
    #[TestWith(['Europe/Berlin'])]
    #[TestWith(['America/New_York'])]
    #[TestWith(['UTC'])]
    public function testTheSameDayMatchesInAllTimezones(string $timezone): void
    {
        date_default_timezone_set($timezone);
        $constraint = $this->filter->supplySecuredUntil;
        $constraint->setValue1(new \DateTime('2029-12-31'));
        foreach (['=' => ['Secured 2029'], '<=' => ['Secured 2027', 'Secured 2029'], '<' => ['Secured 2027'], '>=' => ['Secured 2029'],
                     '>' => []] as $operator => $expected) {
            $constraint->setOperator($operator);
            $this->assertSame($expected, $this->getFilteredPartNames($constraint), $operator);
        }

        //The bounds of a range are included, also if they are restored from a saved filter
        $constraint->fromNormalized(['operator' => 'BETWEEN', 'value1' => '2027-06-30', 'value2' => '2029-12-31']);
        $this->assertSame(['Secured 2027', 'Secured 2029'], $this->getFilteredPartNames($constraint));
    }
}
