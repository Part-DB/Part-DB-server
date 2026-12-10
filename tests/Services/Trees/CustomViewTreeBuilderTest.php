<?php

declare(strict_types=1);

namespace App\Tests\Services\Trees;

use App\Entity\UserSystem\CustomView;
use App\Repository\UserSystem\CustomViewRepository;
use App\Services\Trees\CustomViewTreeBuilder;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CustomViewTreeBuilderTest extends TestCase
{
    public function testAvailabilityQueryIsDoneOncePerRequest(): void
    {
        $repo = $this->createMock(CustomViewRepository::class);
        $repo->expects($this->exactly(2))->method('hasVisibleFor')->willReturn(true);

        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->with(CustomView::class)->willReturn($repo);

        $security = $this->createStub(Security::class);
        //The user may read parts, but may not create views, so the repository decides
        $security->method('isGranted')->willReturnCallback(fn(string $attr) => $attr === '@parts.read');
        $security->method('getUser')->willReturn(null);

        $builder = new CustomViewTreeBuilder(
            $this->createStub(TranslatorInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $security,
            $em,
        );

        self::assertTrue($builder->isAvailable());
        self::assertTrue($builder->isAvailable());
        self::assertTrue($builder->isAvailable());

        //After a reset (next request) the query is done again
        $builder->reset();
        self::assertTrue($builder->isAvailable());
        self::assertTrue($builder->isAvailable());
    }
}
