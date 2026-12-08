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
use App\DataTables\Filters\Constraints\Part\ParameterConstraint;
use App\DataTables\Filters\Constraints\SerializableConstraintInterface;
use App\DataTables\Filters\PartFilter;
use App\Entity\InfoProviderSystem\BulkImportJobStatus;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

#[Group('DB')]
final class PartFilterNormalizationTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private string $defaultTimezone = 'UTC';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->defaultTimezone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->defaultTimezone);
        parent::tearDown();
    }

    private function createFilter(): PartFilter
    {
        return self::getContainer()->get(PartFilter::class);
    }

    public function testPartFilterServiceIsNotShared(): void
    {
        //A filter holds the state of one filtering, so every retrieval must return a new instance
        self::assertNotSame($this->createFilter(), $this->createFilter());
    }

    public function testAllConstraintsOfThePartFilterAreSerializable(): void
    {
        $filter = $this->createFilter();
        foreach ((new \ReflectionClass($filter))->getProperties() as $property) {
            $value = $property->getValue($filter);
            if ($value instanceof AbstractConstraint) {
                self::assertInstanceOf(SerializableConstraintInterface::class, $value, $property->getName());
            }
        }
    }

    public function testOnlyEnabledConstraintsAreNormalized(): void
    {
        self::assertSame(['version' => PartFilter::NORMALIZED_VERSION, 'constraints' => []], $this->createFilter()->toNormalized());

        $filter = $this->createFilter();
        $filter->name->setOperator('CONTAINS')->setValue('Resistor');
        //Without a value, a constraint is not enabled
        $filter->description->setOperator('=');

        self::assertSame(['name' => ['operator' => 'CONTAINS', 'value' => 'Resistor']], $filter->toNormalized()['constraints']);
    }

    public function testConstraintsAreRestored(): void
    {
        $category = $this->em->find(Category::class, 1);
        self::assertInstanceOf(Category::class, $category);

        $filter = $this->createFilter();
        $filter->name->setOperator('STARTS')->setValue('R');
        $filter->mass->setOperator('BETWEEN');
        $filter->mass->setValue1(1.5);
        $filter->mass->setValue2(10);
        $filter->favorite->setValue(true);
        $filter->lessThanDesired->setValue(false);
        $filter->category->setOperator('INCLUDING_CHILDREN')->setValue($category);
        //No footprint assigned
        $filter->footprint->setOperator('=');
        $filter->manufacturing_status->setOperator('ANY')->setValue(['active', 'eol']);
        $filter->bulkImportJobStatus->setOperator('NONE')->setValue([BulkImportJobStatus::COMPLETED]);
        $filter->tags->setOperator('ALL')->setValue('SMD, 0805');
        $parameter = (new ParameterConstraint())->setName('Resistance')->setUnit('Ohm');
        $parameter->getValue()->setOperator('IN_RANGE');
        $parameter->getValue()->setValue1(100);
        $filter->parameters->add($parameter);

        $normalized = $filter->toNormalized();
        //The normalized filter only consists of scalar values, so it survives the JSON encoding
        $normalized = json_decode(json_encode($normalized, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['operator' => 'INCLUDING_CHILDREN', 'value' => 1], $normalized['constraints']['category']);
        self::assertSame(['operator' => 'NONE', 'value' => ['completed']], $normalized['constraints']['bulkImportJobStatus']);

        $restored = $this->createFilter();
        self::assertSame([], $restored->fromNormalized($normalized));

        self::assertSame('R', $restored->name->getValue());
        self::assertSame(1.5, $restored->mass->getValue1());
        self::assertSame(10, $restored->mass->getValue2());
        self::assertTrue($restored->favorite->getValue());
        self::assertFalse($restored->lessThanDesired->getValue());
        self::assertSame($category, $restored->category->getValue());
        self::assertSame('=', $restored->footprint->getOperator());
        self::assertNull($restored->footprint->getValue());
        self::assertSame([BulkImportJobStatus::COMPLETED], $restored->bulkImportJobStatus->getValue());
        self::assertSame(['SMD', '0805'], $restored->tags->getTags());
        self::assertCount(1, $restored->parameters);
        self::assertSame('Resistance', $restored->parameters->first()->getName());
        self::assertSame(100, $restored->parameters->first()->getValue()->getValue1());

        self::assertSame($normalized, json_decode(json_encode($restored->toNormalized(), JSON_THROW_ON_ERROR), true));
    }

    public function testDateTimesKeepTheirPointInTimeAndDatesTheirDay(): void
    {
        date_default_timezone_set('Europe/Berlin');
        $filter = $this->createFilter();
        $filter->lastModified->setOperator('>');
        $filter->lastModified->setValue1(new \DateTime('2026-01-15 12:00'));
        $filter->lotExpirationDate->setOperator('<');
        $filter->lotExpirationDate->setValue1(new \DateTime('2026-01-15 00:00'));

        $normalized = $filter->toNormalized();
        self::assertSame('2026-01-15T12:00:00+01:00', $normalized['constraints']['lastModified']['value1']);
        self::assertSame('2026-01-15', $normalized['constraints']['lotExpirationDate']['value1']);

        //Noon in Berlin is 6:00 in New York, but a date is the same day everywhere
        date_default_timezone_set('America/New_York');
        $restored = $this->createFilter();
        self::assertSame([], $restored->fromNormalized($normalized));
        self::assertSame('2026-01-15 06:00', $restored->lastModified->getValue1()->format('Y-m-d H:i'));
        self::assertSame('America/New_York', $restored->lastModified->getValue1()->getTimezone()->getName());
        self::assertSame('2026-01-15 00:00', $restored->lotExpirationDate->getValue1()->format('Y-m-d H:i'));
    }

    public function testInvalidConstraintsAreReportedAndLeftUnchanged(): void
    {
        $footprint = new Footprint();
        $footprint->setName('Deleted footprint');
        $this->em->persist($footprint);
        $this->em->flush();
        $filter = $this->createFilter();
        $filter->footprint->setOperator('=')->setValue($footprint);
        $normalized = $filter->toNormalized();
        $this->em->remove($footprint);
        $this->em->flush();

        $normalized['constraints']['name'] = ['operator' => 'DROP TABLE', 'value' => 'x'];
        $normalized['constraints']['mass'] = ['operator' => '=', 'value1' => 'not a number'];
        $normalized['constraints']['lastModified'] = ['operator' => '>', 'value1' => '2026-02-31T12:00:00+01:00'];
        $normalized['constraints']['removedConstraint'] = ['value' => true];
        $normalized['constraints']['favorite'] = ['value' => true];

        $restored = $this->createFilter();
        self::assertSame(['footprint', 'name', 'mass', 'lastModified', 'removedConstraint'], $restored->fromNormalized($normalized));
        self::assertFalse($restored->footprint->isEnabled());
        self::assertFalse($restored->name->isEnabled());
        self::assertFalse($restored->mass->isEnabled());
        self::assertFalse($restored->lastModified->isEnabled());
        //The valid constraints are restored nevertheless
        self::assertTrue($restored->favorite->getValue());
    }

    public function testUnsupportedVersionsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->createFilter()->fromNormalized(['version' => PartFilter::NORMALIZED_VERSION + 1, 'constraints' => []]);
    }
}
