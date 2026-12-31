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

namespace App\Tests\Services\Trees;

use PHPUnit\Framework\Attributes\Group;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Parts\Category;
use App\Helpers\Trees\TreeViewNode;
use App\Services\Trees\TreeViewGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

#[Group('DB')]
final class TreeViewGeneratorTest extends WebTestCase
{
    protected $em;
    /**
     * @var TreeViewGenerator
     */
    protected $service;

    protected function setUp(): void
    {
        //Get a service instance.
        self::bootKernel();
        $this->service = self::getContainer()->get(TreeViewGenerator::class);
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testGetGenericTree(): void
    {
        $tree = $this->service->getGenericTree(AttachmentType::class, null);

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

    public function testGetTreeViewBasic(): void
    {
        $tree = $this->service->getTreeView(Category::class);
        $this->assertIsArray($tree);
        $this->assertContainsOnlyInstancesOf(TreeViewNode::class, $tree);

        $this->assertCount(3, $tree);
        $this->assertCount(2, $tree[0]->getNodes());
        $this->assertCount(1, $tree[0]->getNodes()[0]->getNodes());

        //Assert that the nodes contain the correct links
        $this->assertSame('/en/category/1/parts', $tree[0]->getHref());
        $this->assertSame('/en/category/2/parts', $tree[1]->getHref());
        $this->assertSame('/en/category/7/parts', $tree[0]->getNodes()[0]->getNodes()[0]->getHref());
    }

    public function testGetTreeViewNewEdit(): void
    {
        $tree = $this->service->getTreeView(Category::class, null, 'newEdit');

        //First element should link to new category
        $this->assertStringContainsStringIgnoringCase('New', $tree[0]->getText());
        $this->assertSame('/en/category/new', $tree[0]->getHref());
        //By default, the new element node is selected
        $this->assertTrue($tree[0]->getState()->getSelected());

        //Next element is spacing
        $this->assertSame('', $tree[1]->getText());
        $this->assertTrue($tree[1]->getState()->getDisabled());

        //All other elements should be normal
        $this->assertCount(5, $tree);
    }

    public function testGetTreeViewSelectedNode(): void
    {
        $selected = $this->em->find(Category::class, 2);
        $tree = $this->service->getTreeView(Category::class, null, 'edit', $selected);

        $this->assertNull($tree[0]->getState());
        //Only second element must be selected
        $this->assertTrue($tree[1]->getState()->getSelected());
    }

    // ----- applyAlphabeticalGrouping -----

    public function testApplyAlphabeticalGroupingBelowThreshold(): void
    {
        $nodes = [
            new TreeViewNode('Apple'),
            new TreeViewNode('Banana'),
            new TreeViewNode('Cherry'),
        ];

        $result = $this->service->applyAlphabeticalGrouping($nodes, 5);

        // 3 nodes < threshold 5: returned unchanged
        $this->assertCount(3, $result);
        $this->assertSame('Apple', $result[0]->getText());
        $this->assertSame('Banana', $result[1]->getText());
        $this->assertSame('Cherry', $result[2]->getText());
    }

    public function testApplyAlphabeticalGroupingAboveThreshold(): void
    {
        $nodes = [
            new TreeViewNode('Apple'),
            new TreeViewNode('Avocado'),
            new TreeViewNode('Banana'),
            new TreeViewNode('Cherry'),
        ];

        $result = $this->service->applyAlphabeticalGrouping($nodes, 2);

        // 4 nodes > threshold 2: grouped into A, B, C
        $this->assertCount(3, $result);
        $this->assertSame('A', $result[0]->getText());
        $this->assertCount(2, $result[0]->getNodes()); // Apple, Avocado
        $this->assertSame('Apple', $result[0]->getNodes()[0]->getText());
        $this->assertSame('Avocado', $result[0]->getNodes()[1]->getText());
        $this->assertSame('B', $result[1]->getText());
        $this->assertCount(1, $result[1]->getNodes()); // Banana
        $this->assertSame('C', $result[2]->getText());
        $this->assertCount(1, $result[2]->getNodes()); // Cherry
    }

    public function testApplyAlphabeticalGroupingTagsShowChildCount(): void
    {
        $nodes = [
            new TreeViewNode('Alpha'),
            new TreeViewNode('Aleph'),
            new TreeViewNode('Bravo'),
        ];

        $result = $this->service->applyAlphabeticalGrouping($nodes, 1);

        $this->assertSame(['2'], $result[0]->getTags()); // 'A' group: 2 items
        $this->assertSame(['1'], $result[1]->getTags()); // 'B' group: 1 item
    }

    public function testApplyAlphabeticalGroupingNonLetterPrefix(): void
    {
        $nodes = [
            new TreeViewNode('1Sensor'),
            new TreeViewNode('Apple'),
            new TreeViewNode('Banana'),
        ];

        $result = $this->service->applyAlphabeticalGrouping($nodes, 1);

        $this->assertCount(3, $result);
        $this->assertSame('#', $result[0]->getText()); // numeric first char
        $this->assertSame('A', $result[1]->getText());
        $this->assertSame('B', $result[2]->getText());
    }

    public function testApplyAlphabeticalGroupingSkipsEmptyText(): void
    {
        $nodes = [
            new TreeViewNode(''),   // empty — skipped
            new TreeViewNode('Apple'),
            new TreeViewNode('Banana'),
            new TreeViewNode('Cherry'),
        ];

        // 4 nodes but only 3 non-empty; threshold=2 → groups A, B, C, with '' omitted
        $result = $this->service->applyAlphabeticalGrouping($nodes, 2);
        $this->assertCount(3, $result);
        $this->assertSame('A', $result[0]->getText());
        $this->assertSame('B', $result[1]->getText());
        $this->assertSame('C', $result[2]->getText());
    }

    public function testApplyAlphabeticalGroupingRecursive(): void
    {
        // Parent has 10 children (5 × Alpha, 5 × Beta) — above threshold 5
        $children = [];
        for ($i = 0; $i < 5; $i++) {
            $children[] = new TreeViewNode('Alpha ' . $i);
            $children[] = new TreeViewNode('Beta ' . $i);
        }
        $parent = new TreeViewNode('Parent', null, $children);
        $nodes = [$parent];

        // 1 parent < threshold 5 → parent level not grouped
        // 10 children > threshold 5 → children grouped into A and B
        $result = $this->service->applyAlphabeticalGrouping($nodes, 5);

        $this->assertCount(1, $result);
        $groupedChildren = $result[0]->getNodes();
        $this->assertCount(2, $groupedChildren);
        $this->assertSame('A', $groupedChildren[0]->getText());
        $this->assertSame('B', $groupedChildren[1]->getText());
        $this->assertCount(5, $groupedChildren[0]->getNodes());
        $this->assertCount(5, $groupedChildren[1]->getNodes());
    }

    // ----- getTreeViewGrouped -----

    public function testGetTreeViewGroupedPreservesHeadNodes(): void
    {
        // threshold=0 → always group; all 3 fixture root nodes start with 'N' → one 'N' group
        $tree = $this->service->getTreeViewGrouped(Category::class, null, 'newEdit', null, 0);

        // Head: "New …" link + separator
        $this->assertStringContainsStringIgnoringCase('New', $tree[0]->getText());
        $this->assertNotNull($tree[0]->getHref());
        $this->assertSame('', $tree[1]->getText());
        $this->assertTrue($tree[1]->getState()->getDisabled());

        // Entity nodes grouped: all 3 start with N → single 'N' group
        $this->assertCount(3, $tree); // new, separator, N-group
        $this->assertSame('N', $tree[2]->getText());
        $this->assertCount(3, $tree[2]->getNodes());
    }

    public function testGetTreeViewGroupedSkipsGroupingBelowThreshold(): void
    {
        // 3 entity nodes, threshold=10 → no grouping; head (2) + 3 entity = 5
        $tree = $this->service->getTreeViewGrouped(Category::class, null, 'newEdit', null, 10);

        $this->assertCount(5, $tree);
        $this->assertNotNull($tree[2]->getId()); // entity nodes, not letter groups
        $this->assertNotNull($tree[3]->getId());
        $this->assertNotNull($tree[4]->getId());
    }

    public function testGetTreeViewGroupedGroupNodesAreNotSelectable(): void
    {
        $tree = $this->service->getTreeViewGrouped(Category::class, null, 'newEdit', null, 0);

        $groupNode = $tree[2]; // the 'N' letter group
        $serialized = $groupNode->jsonSerialize();
        $this->assertArrayHasKey('selectable', $serialized);
        $this->assertFalse($serialized['selectable']);
        $this->assertNull($groupNode->getId());
    }

    public function testApplyAlphabeticalGroupingNonAsciiLetters(): void
    {
        $nodes = array_map(static fn (string $name): TreeViewNode => new TreeViewNode($name),
            ['Ähre', 'Apple', 'étain', 'Жук', '1Sensor', 'µC']);

        $result = $this->service->applyAlphabeticalGrouping($nodes, 1);

        $groups = [];
        foreach ($result as $group) {
            $groups[$group->getText()] = array_map(static fn (TreeViewNode $n): string => $n->getText(), $group->getNodes());
        }
        $this->assertSame(['Ähre', 'Apple'], $groups['A']);
        $this->assertSame(['étain'], $groups['E']);
        $this->assertSame(['Жук'], $groups['Ж']);
        $this->assertSame(['1Sensor'], $groups['#']);
        $this->assertCount(5, $groups);
    }
}
