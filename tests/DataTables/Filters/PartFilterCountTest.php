<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace App\Tests\DataTables\Filters;

use App\DataTables\Filters\PartFilter;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The number of elements must be independent of the joins added by other filters and columns.
 */
#[Group('DB')]
final class PartFilterCountTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private Part $part;
    private StorageLocation $location;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->location = new StorageLocation();
        $this->location->setName('Count test');
        $this->em->persist($this->location);
        $type = new AttachmentType();
        $type->setName('Count test');
        $this->em->persist($type);

        //A part with 2 lots (only one of them in the location) and 3 attachments
        $this->part = new Part();
        $this->part->setName('Count test');
        $this->part->setCategory($this->em->getRepository(Category::class)->findOneBy([]));
        $this->part->addPartLot((new PartLot())->setStorageLocation($this->location));
        $this->part->addPartLot(new PartLot());
        for ($i = 0; $i < 3; ++$i) {
            $attachment = new PartAttachment();
            $attachment->setName('Attachment '.$i);
            $attachment->setAttachmentType($type);
            $attachment->setURL('https://example.com/'.$i);
            $this->part->addAttachment($attachment);
        }
        $this->em->persist($this->part);
        $this->em->flush();
    }

    /**
     * @param  callable(PartFilter): void  $configure
     */
    private function isPartFound(callable $configure): bool
    {
        $filter = self::getContainer()->get(PartFilter::class);
        $configure($filter);

        //Same joins and grouping as in the PartsDataTable
        $qb = $this->em->createQueryBuilder()
            ->select('part')
            ->from(Part::class, 'part')
            ->leftJoin('part.partLots', '_partLots')
            ->leftJoin('part.attachments', '_attachments')
            ->where('part.id = :id')
            ->setParameter('id', $this->part->getID())
            ->groupBy('part');
        $filter->apply($qb);

        return count($qb->getQuery()->getResult()) === 1;
    }

    private static function counts(int $lots, int $attachments): callable
    {
        return static function (PartFilter $filter) use ($lots, $attachments): void {
            $filter->lotCount->setOperator('=');
            $filter->lotCount->setValue1($lots);
            $filter->attachmentsCount->setOperator('=');
            $filter->attachmentsCount->setValue1($attachments);
        };
    }

    public function testMultipleCounts(): void
    {
        self::assertTrue($this->isPartFound(self::counts(2, 3)));
        self::assertFalse($this->isPartFound(self::counts(6, 6)));
    }

    public function testCountWithOtherFilterOfTheSameCollection(): void
    {
        self::assertTrue($this->isPartFound(function (PartFilter $filter): void {
            self::counts(2, 3)($filter);
            $filter->storelocation->setOperator('=');
            $filter->storelocation->setValue($this->location);
        }));
    }

    public function testCountRangesAndElementsWithoutEntries(): void
    {
        $between = static fn (int $from, ?int $to): callable => static function (PartFilter $filter) use ($from, $to): void {
            $filter->lotCount->setOperator('BETWEEN');
            $filter->lotCount->setValue1($from);
            $filter->lotCount->setValue2($to);
            foreach ([$filter->orderdetailsCount, $filter->parametersCount] as $constraint) {
                $constraint->setOperator('<');
                $constraint->setValue1(1);
            }
        };

        self::assertTrue($this->isPartFound($between(1, 2)));
        self::assertFalse($this->isPartFound($between(3, 5)));
        self::assertTrue($this->isPartFound($between(2, null)));
        self::assertFalse($this->isPartFound($between(3, null)));
    }

    public function testNotEqual(): void
    {
        $counts = ['lotCount' => 2, 'attachmentsCount' => 3, 'orderdetailsCount' => 0, 'parametersCount' => 0];
        foreach ($counts as $property => $count) {
            $notEqual = static fn (int $value): callable => static function (PartFilter $filter) use ($property, $value): void {
                $filter->{$property}->setOperator('!=');
                $filter->{$property}->setValue1($value);
            };

            self::assertFalse($this->isPartFound($notEqual($count)), $property);
            self::assertTrue($this->isPartFound($notEqual($count + 1)), $property);
        }
    }

    public function testRangeWithoutSecondValueCanBeRestored(): void
    {
        $filter = self::getContainer()->get(PartFilter::class);
        $filter->mass->setOperator('BETWEEN');
        $filter->mass->setValue1(5);
        $filter->addedDate->setOperator('BETWEEN');
        $filter->addedDate->setValue1(new \DateTime('2025-01-01'));
        $normalized = [$filter->mass->toNormalized(), $filter->addedDate->toNormalized()];

        $filter->mass->fromNormalized($normalized[0]);
        $filter->addedDate->fromNormalized($normalized[1]);
        self::assertSame($normalized, [$filter->mass->toNormalized(), $filter->addedDate->toNormalized()]);
    }
}
