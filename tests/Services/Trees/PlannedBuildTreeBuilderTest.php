<?php

declare(strict_types=1);

namespace App\Tests\Services\Trees;

use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\PlannedBuildStatus;
use App\Services\Trees\PlannedBuildTreeBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PlannedBuildTreeBuilderTest extends TestCase
{
    private function createBuilder(bool $granted, array $plannedBuilds): PlannedBuildTreeBuilder
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn($granted);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->willReturnCallback(function (array $criteria) use ($plannedBuilds): array {
            //Only plans that are still planned are shown in the tree
            $this->assertSame(['status' => PlannedBuildStatus::PLANNED], $criteria);

            return $plannedBuilds;
        });
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturnCallback(
            static fn (string $route, array $parameters = []): string => '/' . $route . ($parameters !== [] ? '/' . $parameters['id'] : '')
        );

        return new PlannedBuildTreeBuilder($translator, $urlGenerator, $security, $entityManager);
    }

    public function testNothingIsShownWithoutPermission(): void
    {
        $this->assertSame([], $this->createBuilder(false, [new PlannedBuild()])->getTree());
    }

    public function testGroupNodeLinksToTheListAndContainsAllPlannedBuilds(): void
    {
        $plan = new PlannedBuild();
        $plan->setName('My plan');
        $reflection = new \ReflectionProperty($plan, 'id');
        $reflection->setValue($plan, 7);

        $tree = $this->createBuilder(true, [$plan])->getTree();

        $this->assertCount(1, $tree);
        $group = $tree[0];
        $this->assertSame('planned_build.labelp', $group->getText());
        //The group itself is clickable and opens the list of all planned builds
        $this->assertSame('/planned_build_index', $group->getHref());

        $children = $group->getNodes();
        $this->assertCount(1, $children);
        $this->assertSame('My plan', $children[0]->getText());
        $this->assertSame('/planned_build_info/7', $children[0]->getHref());
    }

    public function testGroupNodeIsStillShownWithoutAnyPlannedBuild(): void
    {
        $tree = $this->createBuilder(true, [])->getTree();

        $this->assertCount(1, $tree);
        $this->assertSame([], $tree[0]->getNodes() ?? []);
    }
}
