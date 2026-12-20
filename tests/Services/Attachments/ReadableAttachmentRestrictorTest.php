<?php

declare(strict_types=1);

namespace App\Tests\Services\Attachments;

use App\Entity\Attachments\Attachment;
use App\Entity\Attachments\GroupAttachment;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Attachments\UserAttachment;
use App\Services\Attachments\ReadableAttachmentRestrictor;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class ReadableAttachmentRestrictorTest extends KernelTestCase
{
    private function createRestrictor(array $deniedClasses): ReadableAttachmentRestrictor
    {
        $security = $this->createMock(Security::class);
        $security->method('isGranted')->willReturnCallback(
            static fn (string $attr, mixed $subject): bool => $attr === 'read' && !in_array($subject, $deniedClasses, true)
        );

        return new ReadableAttachmentRestrictor($security);
    }

    private function createBuilder(): \Doctrine\ORM\QueryBuilder
    {
        return self::getContainer()->get(EntityManagerInterface::class)->createQueryBuilder()
            ->select('a')->from(Attachment::class, 'a');
    }

    public function testNoRestrictionIfEverythingReadable(): void
    {
        $builder = $this->createBuilder();
        $this->createRestrictor([])->restrict($builder, 'a');
        self::assertStringNotContainsString('WHERE', $builder->getDQL());
    }

    public function testDeniedClassesAreExcluded(): void
    {
        $restrictor = $this->createRestrictor([UserAttachment::class, GroupAttachment::class]);
        $classes = $restrictor->getReadableAttachmentClasses();
        self::assertContains(PartAttachment::class, $classes);
        self::assertNotContains(UserAttachment::class, $classes);
        self::assertNotContains(GroupAttachment::class, $classes);

        $builder = $this->createBuilder();
        $restrictor->restrict($builder, 'a');
        self::assertStringContainsString('a INSTANCE OF '.PartAttachment::class, $builder->getDQL());
        self::assertStringNotContainsString('INSTANCE OF '.UserAttachment::class, $builder->getDQL());
        //The query must be valid
        $builder->getQuery()->getSQL();
    }

    public function testNothingReadable(): void
    {
        $all = array_values(Attachment::ORM_DISCRIMINATOR_MAP);
        $builder = $this->createBuilder();
        $this->createRestrictor($all)->restrict($builder, 'a');
        self::assertStringContainsString('1 = 0', $builder->getDQL());
        self::assertSame([], $builder->getQuery()->getResult());
    }
}
