<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2020 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\Repository;

use App\Entity\Base\AbstractStructuralDBElement;
use App\Entity\Attachments\AttachmentType;
use App\Helpers\Trees\TreeViewNode;
use App\Repository\StructuralDBElementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * @Group DB
 */
final class StructuralDBElementRepositoryTest extends WebTestCase
{
    /**
     * @var StructuralDBElementRepository
     */
    private $repo;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();

        $entityManager = $kernel->getContainer()
            ->get('doctrine')
            ->getManager();

        $this->entityManager = $entityManager;
        $this->repo = $entityManager->getRepository(AttachmentType::class);
    }

    public function testFindRootNodes(): void
    {
        $root_nodes = $this->repo->findRootNodes();
        $this->assertCount(3, $root_nodes);
        $this->assertContainsOnlyInstancesOf(AttachmentType::class, $root_nodes);

        //Asc sorting
        $this->assertSame('Node 1', $root_nodes[0]->getName());
        $this->assertSame('Node 2', $root_nodes[1]->getName());
        $this->assertSame('Node 3', $root_nodes[2]->getName());
    }

    public function testGetSubtree(): void
    {
        $node1 = $this->repo->findOneBy(['name' => 'Node 1']);
        $subtree = $this->repo->getSubtree($node1);

        //Depth-first, children ordered by name
        $this->assertSame(['Node 1', 'Node 1.1', 'Node 1.1.1', 'Node 1.2'],
            array_map(static fn(AbstractStructuralDBElement $e) => $e->getName(), $subtree));
        $this->assertSame($node1, $subtree[0]);

        //A leaf only contains itself
        $node3 = $this->repo->findOneBy(['name' => 'Node 3']);
        $this->assertSame([$node3], $this->repo->getSubtree($node3));
    }

    public function testGetSubtreeStopsAtLoops(): void
    {
        $a = (new AttachmentType())->setName('Loop A');
        $b = (new AttachmentType())->setName('Loop B')->setParent($a);
        $this->entityManager->persist($a);
        $this->entityManager->persist($b);
        $this->entityManager->flush();

        //Close the loop directly in the database (A is the parent of B and B the parent of A)
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE attachment_types SET parent_id = ? WHERE id = ?', [$b->getID(), $a->getID()]);
        $this->entityManager->clear();

        $a = $this->repo->find($a->getID());
        $this->assertSame(['Loop A', 'Loop B'],
            array_map(static fn(AbstractStructuralDBElement $e) => $e->getName(), $this->repo->getSubtree($a)));
    }

    public function testGetSubtreeDepthLimit(): void
    {
        //A chain of 51 nested elements
        $chain = [];
        $parent = null;
        for ($i = 0; $i < 51; $i++) {
            $parent = (new AttachmentType())->setName('Depth '.$i)->setParent($parent);
            $this->entityManager->persist($parent);
            $chain[] = $parent;
        }
        $this->entityManager->flush();

        //50 levels are still allowed
        $this->assertCount(50, $this->repo->getSubtree($chain[1]));

        $this->expectException(\RuntimeException::class);
        $this->repo->getSubtree($chain[0]);
    }

    public function testGetGenericTree(): void
    {
        $tree = $this->repo->getGenericNodeTree();
        $this->assertIsArray($tree);
        $this->assertContainsOnlyInstancesOf(TreeViewNode::class, $tree);

        $this->assertCount(3, $tree);
        $this->assertCount(2, $tree[0]->getNodes());
        $this->assertCount(1, $tree[0]->getNodes()[0]->getNodes());
        $this->assertEmpty($tree[2]->getNodes());
        $this->assertEmpty($tree[1]->getNodes()[0]->getNodes());

        //Check text
        $this->assertSame('Node 1', $tree[0]->getText());
        $this->assertSame('Node 2', $tree[1]->getText());
        $this->assertSame('Node 3', $tree[2]->getText());
        $this->assertSame('Node 1.1', $tree[0]->getNodes()[0]->getText());
        $this->assertSame('Node 1.1.1', $tree[0]->getNodes()[0]->getNodes()[0]->getText());

        //Check that IDs were set correctly
        $this->assertSame(1, $tree[0]->getId());
        $this->assertSame(5, $tree[1]->getId());
        $this->assertSame(3, $tree[0]->getNodes()[0]->getNodes()[0]->getId());
    }

    /**
     * Test $repo->toNodesList() for null as parameter.
     */
    public function testToNodesListRoot(): void
    {
        //List all root nodes and their children
        $nodes = $this->repo->getFlatList();

        $this->assertCount(7, $nodes);
        $this->assertContainsOnlyInstancesOf(AttachmentType::class, $nodes);
        $this->assertSame('Node 1', $nodes[0]->getName());
        $this->assertSame('Node 1.1', $nodes[1]->getName());
        $this->assertSame('Node 1.1.1', $nodes[2]->getName());
        $this->assertSame('Node 1.2', $nodes[3]->getName());
        $this->assertSame('Node 2', $nodes[4]->getName());
        $this->assertSame('Node 2.1', $nodes[5]->getName());
        $this->assertSame('Node 3', $nodes[6]->getName());
    }

    public function testToNodesListElement(): void
    {
        //List all nodes that are children to Node 1
        $node1 = $this->repo->find(1);
        $this->assertInstanceOf(AbstractStructuralDBElement::class, $node1);
        $nodes = $this->repo->getFlatList($node1);

        $this->assertCount(3, $nodes);
        $this->assertContainsOnlyInstancesOf(AttachmentType::class, $nodes);
        $this->assertSame('Node 1.1', $nodes[0]->getName());
        $this->assertSame('Node 1.1.1', $nodes[1]->getName());
        $this->assertSame('Node 1.2', $nodes[2]->getName());
    }

    public function testGetNewEntityFromDB(): void
    {
        $path = 'Node 1/ Node 1.1 /Node 1.1.1';

        $nodes = $this->repo->getNewEntityFromPath($path, '/');

        $this->assertSame('Node 1', $nodes[0]->getName());
        //Node must be from DB
        $this->assertNotNull( $nodes[0]->getID());

        $this->assertSame('Node 1.1', $nodes[1]->getName());
        //Node must be from DB
        $this->assertNotNull( $nodes[1]->getID());

        $this->assertSame('Node 1.1.1', $nodes[2]->getName());
        //Node must be from DB
        $this->assertNotNull( $nodes[2]->getID());
    }

    public function testGetNewEntityNew(): void
    {
        $path = 'Element 1-> Element 1.1 ->Element 1.1.1';

        $nodes = $this->repo->getNewEntityFromPath($path);

        $this->assertSame('Element 1', $nodes[0]->getName());
        //Node must not be from DB
        $this->assertNull( $nodes[0]->getID());

        $this->assertSame('Element 1.1', $nodes[1]->getName());
        //Node must not be from DB
        $this->assertNull( $nodes[1]->getID());

        $this->assertSame('Element 1.1.1', $nodes[2]->getName());
        //Node must not be from DB
        $this->assertNull( $nodes[2]->getID());
    }

    public function testGetNewEntityMixed(): void
    {
        $path = 'Node 1-> Node 1.1 -> New Node';

        $nodes = $this->repo->getNewEntityFromPath($path);

        $this->assertSame('Node 1', $nodes[0]->getName());
        //Node must be from DB
        $this->assertNotNull( $nodes[0]->getID());

        $this->assertSame('Node 1.1', $nodes[1]->getName());
        //Node must be from DB
        $this->assertNotNull( $nodes[1]->getID());

        $this->assertSame('New Node', $nodes[2]->getName());
        //Node must not be from DB
        $this->assertNull( $nodes[2]->getID());
    }

    private function createType(string $name, ?AttachmentType $parent = null): AttachmentType
    {
        $type = new AttachmentType();
        $type->setName($name);
        $type->setParent($parent);
        $this->entityManager->persist($type);

        return $type;
    }

    public function testInfoProviderLookupDoesNotCreateDuplicatesOfAmbiguousNames(): void
    {
        $root1 = $this->createType('Root 1');
        $first = $this->createType('Ambiguous', $root1);
        $this->createType('Ambiguous', $this->createType('Root 2'));
        $this->entityManager->flush();

        //It is unclear which one is meant...
        $this->assertNull($this->repo->findForInfoProvider('ambiguous'));
        //... but another element with the same name would be worse
        $this->assertSame($first, $this->repo->findOrCreateForInfoProvider('ambiguous'));

        //Elements on the root level are preferred
        $root = $this->createType('Ambiguous');
        $this->entityManager->flush();
        $this->assertSame($root, $this->repo->findOrCreateForInfoProvider('Ambiguous'));
    }

    public function testInfoProviderLookupHasNoWildcards(): void
    {
        $type = $this->createType('AXB');
        $type->setAlternativeNames(['CXD']);
        $this->entityManager->flush();

        $this->assertSame($type, $this->repo->findForInfoProvider('axb'));
        $this->assertSame($type, $this->repo->findForInfoProvider('cxd'));
        $this->assertNull($this->repo->findForInfoProvider('A_B'));
        $this->assertNull($this->repo->findForInfoProvider('A%'));
        $this->assertNull($this->repo->findForInfoProvider('C_D'));
    }

    public function testNewEntitiesAreReusedInTheSameRequest(): void
    {
        $this->assertSame($this->repo->getNewEntityFromPath('Reused->Child'), $this->repo->getNewEntityFromPath('Reused->Child'));
    }

    public function testNewEntitiesAreNotKeptBetweenRequests(): void
    {
        $abandoned = $this->repo->getNewEntityFromPath('Abandoned')[0];
        $saved = $this->repo->getNewEntityFromPath('Saved')[0];
        $this->entityManager->persist($saved);
        $this->entityManager->flush();

        self::getContainer()->get('services_resetter')->reset();
        $repo = $this->entityManager->getRepository(AttachmentType::class);

        $this->assertNotSame($abandoned, $repo->getNewEntityFromPath('Abandoned')[0]);
        $again = $repo->getNewEntityFromPath('Saved')[0];
        $this->assertSame($saved->getID(), $again->getID());
        $this->assertTrue($this->entityManager->contains($again));
    }

    public function testNewEntitiesAreNotKeptAfterEntityManagerWasClosed(): void
    {
        $abandoned = $this->repo->getNewEntityFromPath('Abandoned')[0];
        $this->entityManager->close();
        self::getContainer()->get('services_resetter')->reset();

        $repo = self::getContainer()->get('doctrine')->getManager()->getRepository(AttachmentType::class);
        $this->assertNotSame($abandoned, $repo->getNewEntityFromPath('Abandoned')[0]);
    }
}
