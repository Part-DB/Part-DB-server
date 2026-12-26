<?php
/**
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 * Copyright (C) 2019 - 2026 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests\State\Mcp;

use ApiPlatform\Metadata\GetCollection;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Mcp\DTO\PartSearchInput;
use App\State\Mcp\SearchPartsProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class SearchPartsLimitTest extends KernelTestCase
{
    private function search(?int $limit): array|CallToolResult
    {
        $input = new PartSearchInput('MCP-Limit');
        $input->limit = $limit;

        return self::getContainer()->get(SearchPartsProcessor::class)->process($input, new GetCollection());
    }

    public function testNumberOfResultsIsLimited(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        //Create them in reverse order to check that the results are sorted
        foreach (range(60, 1) as $i) {
            $part = new Part();
            $part->setName(sprintf('MCP-Limit %02d', $i));
            $part->setCategory($em->find(Category::class, 1));
            $em->persist($part);
        }
        $em->flush();
        $em->clear();

        self::assertCount(50, $this->search(null));
        self::assertCount(60, $this->search(200));
        self::assertSame(
            ['MCP-Limit 01', 'MCP-Limit 02', 'MCP-Limit 03'],
            array_map(static fn(Part $part): string => $part->getName(), $this->search(3))
        );
    }

    #[TestWith([0])]
    #[TestWith([-1])]
    #[TestWith([201])]
    public function testInvalidLimitIsRejected(int $limit): void
    {
        self::bootKernel();
        $result = $this->search($limit);
        self::assertInstanceOf(CallToolResult::class, $result);
        self::assertTrue($result->isError);
    }
}
