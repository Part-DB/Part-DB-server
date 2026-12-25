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
use ApiPlatform\State\ProcessorInterface;
use App\DataTables\Filters\PartSearchFilter;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Mcp\DTO\AdvancedPartSearchInput;
use App\State\Mcp\AdvancedSearchPartsProcessor;
use App\State\Mcp\SearchPartsProcessor;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The part search tools return complete parts, so their associations must not be loaded separately for each part.
 */
final class PartSearchPreloadTest extends KernelTestCase
{
    public static function searchProvider(): \Iterator
    {
        yield 'search_parts' => [SearchPartsProcessor::class, static fn(): PartSearchFilter => new PartSearchFilter('MCP-Preload')];
        yield 'advanced_search_parts' => [AdvancedSearchPartsProcessor::class, static fn(): AdvancedPartSearchInput => AdvancedPartSearchInput::fromArray([
            'name' => ['operator' => 'STARTS', 'value' => 'MCP-Preload'],
        ])];
    }

    /**
     * @param  class-string<ProcessorInterface>  $processorClass
     * @param  \Closure(): object  $input
     */
    #[DataProvider('searchProvider')]
    public function testAssociationsAreAlreadyLoaded(string $processorClass, \Closure $input): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $em = $container->get(EntityManagerInterface::class);

        foreach ([1, 2] as $i) {
            $part = new Part();
            $part->setName('MCP-Preload '.$i);
            $part->setCategory($em->find(Category::class, $i));
            $part->setTags('preload,preload'.$i);
            foreach ([10, 20] as $amount) {
                $part->addPartLot((new PartLot())->setAmount($amount + $i));
            }
            $em->persist($part);
        }
        $em->flush();
        $em->clear();

        $processor = $container->get($processorClass);
        self::assertInstanceOf(ProcessorInterface::class, $processor);
        $parts = $processor->process($input(), new GetCollection());
        self::assertCount(2, $parts);

        $debugData = $container->get('doctrine.debug_data_holder');
        $debugData->reset();

        $result = [];
        foreach ($parts as $part) {
            self::assertCount(0, $part->getParameters());
            self::assertCount(0, $part->getAttachments());
            self::assertCount(0, $part->getOrderdetails());
            self::assertCount(0, $part->getAssociatedPartsAsOwner());
            self::assertCount(0, $part->getAssociatedPartsAsOther());
            $amounts = $part->getPartLots()->map(static fn(PartLot $lot): float => $lot->getAmount())->toArray();
            sort($amounts);
            $result[$part->getName()] = [$part->getCategory()->getName(), $part->getTags(), $amounts];
        }
        self::assertSame([], $debugData->getData()['default'] ?? []);

        ksort($result);
        self::assertSame(['preload,preload1', [11.0, 21.0]], array_slice($result['MCP-Preload 1'], 1));
        self::assertSame(['preload,preload2', [12.0, 22.0]], array_slice($result['MCP-Preload 2'], 1));
        self::assertNotSame($result['MCP-Preload 1'][0], $result['MCP-Preload 2'][0]);
    }
}
