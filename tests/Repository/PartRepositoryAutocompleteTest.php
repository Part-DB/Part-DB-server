<?php

declare(strict_types=1);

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

namespace App\Tests\Repository;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Category;
use App\Settings\MiscSettings\IpnSuggestSettings;
use App\DataTables\Filters\PartSearchFilter;
use App\DataTables\Filters\PartSearchSort;
use App\Entity\Parts\Part;
use App\Repository\PartRepository;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class PartRepositoryAutocompleteTest extends KernelTestCase
{
    private PartRepository $repo;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->repo = self::getContainer()->get('doctrine')->getManager()->getRepository(Part::class);
    }

    /**
     * @param  array<array{name: string}>  $parts
     * @return string[]
     */
    private function getNames(array $parts): array
    {
        return array_column($parts, 'name');
    }

    public function testAutocompleteSearchOrdersByNameByDefault(): void
    {
        $this->assertSame(['Part 1', 'Part 2', 'Part 3'], $this->getNames($this->repo->autocompleteSearch('Part', 10)));
        $this->assertSame(['Part 1', 'Part 2'], $this->getNames($this->repo->autocompleteSearch('Part', 2)));
        $this->assertSame([], $this->repo->autocompleteSearch('does not exist', 10));
    }

    public function testAutocompleteSearchSorted(): void
    {
        $this->assertSame(['Part 3', 'Part 2', 'Part 1'],
            $this->getNames($this->repo->autocompleteSearch('Part', 10, PartSearchSort::NAME, \SortDirection::Descending)));

        //Only Part 2 has a manufacturer, the parts without one are put at the end (ordered by their name)
        $this->assertSame(['Part 2', 'Part 1', 'Part 3'],
            $this->getNames($this->repo->autocompleteSearch('Part', 10, PartSearchSort::MANUFACTURER)));
    }

    public function testAutocompleteSearchReturnsPartData(): void
    {
        $parts = $this->repo->autocompleteSearch('Part', 10);
        [$part1, $part2, $part3] = $parts;

        $this->assertSame('Part 2', $part2['name']);
        $this->assertSame('Node 1', $part2['category']);
        $this->assertSame(1, $part2['category_id']);
        $this->assertSame('Node 1', $part2['footprint']);
        $this->assertSame('Node 1', $part2['manufacturer']);
        $this->assertInstanceOf(\DateTimeImmutable::class, $part2['addedDate']);
        $this->assertCount(3, $part2['preview_attachments']);

        $this->assertNull($part1['footprint']);
        $this->assertNull($part1['manufacturer']);
        $this->assertSame([], $part1['suppliers']);

        //Both orderdetails of Part 3 have the same supplier, it is only listed once
        $this->assertSame(['Node 1'], $part3['suppliers']);
    }

    public function testAutocompleteSearchWithFilterOrdersByNameByDefault(): void
    {
        $filter = new PartSearchFilter('Part');
        $filter->setName(true);

        $this->assertSame(['Part 1', 'Part 2', 'Part 3'], $this->getNames($this->repo->autocompleteSearchWithFilter($filter, 10)));
        $this->assertSame(['Part 1', 'Part 2'], $this->getNames($this->repo->autocompleteSearchWithFilter($filter, 2)));
    }

    public static function ipnIncrementProvider(): \Generator
    {
        //Category separator, number separator, prefix, existing IPNs, expected suggestion
        yield 'same separators' => ['-', '-', 'ZQ', ['ZQ-0001', 'ZQ-0002'], 'ZQ-0003'];
        yield 'longer number separator' => ['.', '--', 'ZQ', ['ZQ--0001', 'ZQ--0002'], 'ZQ--0003'];
        yield 'shorter number separator' => ['--', '.', 'ZQ', ['ZQ.0001', 'ZQ.0002'], 'ZQ.0003'];
        yield 'umlaut' => ['-', '-', 'ÜB', ['ÜB-0001'], 'ÜB-0002'];
        yield 'wildcards are no placeholders' => ['-', '-', 'Z_', ['ZQ-0001'], 'Z_-0001'];
        yield 'escape character' => ['-', '-', 'Z!%', ['Z!%-0001'], 'Z!%-0002'];
        yield 'gaps are filled' => ['-', '-', 'ZQ', ['ZQ-0001', 'ZQ-0003'], 'ZQ-0002'];
        yield 'other formats are ignored' => ['-', '-', 'ZQ', ['ZQ-00001', 'ZQX0001', 'ZQ-A001'], 'ZQ-0001'];
    }

    /**
     * @param  string[]  $existing
     */
    #[DataProvider('ipnIncrementProvider')]
    public function testIpnIncrement(string $categorySeparator, string $numberSeparator, string $prefix, array $existing, string $expected): void
    {
        $settings = self::getContainer()->get(IpnSuggestSettings::class);
        $settings->categorySeparator = $categorySeparator;
        $settings->numberSeparator = $numberSeparator;

        $em = self::getContainer()->get('doctrine')->getManager();
        $category = new Category();
        $category->setName('IPN test');
        $category->setPartIpnPrefix($prefix);
        $em->persist($category);
        foreach ($existing as $ipn) {
            $part = (new Part())->setName('IPN test')->setCategory($category);
            $part->setIpn($ipn);
            $em->persist($part);
        }
        $em->flush();

        $suggestions = $this->repo->autoCompleteIpn((new Part())->setCategory($category), '', 4);
        $this->assertSame($expected, $suggestions['prefixesPartIncrement'][0]['title']);

        //An already saved part keeps its own number
        if ($prefix === 'ZQ' && $existing[0] === 'ZQ-0001') {
            $part = $this->repo->findOneBy(['ipn' => $existing[0]]);
            $this->assertSame($existing[0], $this->repo->autoCompleteIpn($part, '', 4)['prefixesPartIncrement'][0]['title']);
        }
    }

    public function testIpnSuggestionByLongDescriptionWithMultibyteCharacters(): void
    {
        self::getContainer()->get(IpnSuggestSettings::class)->useDuplicateDescription = true;

        $em = self::getContainer()->get('doctrine')->getManager();
        $description = str_repeat('ü', 140);
        //The descriptions only differ in a character, which must be still considered
        foreach (['x' => 'ZQ-0001', 'y' => 'ZR-0005'] as $suffix => $ipn) {
            $part = (new Part())->setName('IPN test')->setCategory($em->find(Category::class, 1))->setDescription($description.$suffix);
            $part->setIpn($ipn);
            $em->persist($part);
        }
        $em->flush();

        $suggestions = $this->repo->autoCompleteIpn(new Part(), $description.'y', 4);
        $this->assertSame(['ZR-0005_1'], array_column($suggestions['prefixesPartIncrement'], 'title'));
    }

    private function createPart(string $name, string $description, ?string $ipn): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        $part = new Part();
        $part->setName($name);
        $part->setDescription($description);
        $part->setIpn($ipn);
        $part->setCategory($em->find(Category::class, 1));
        $em->persist($part);
        $em->flush();
    }

    public function testAutocompleteSearchHasNoWildcards(): void
    {
        $this->createPart('BC_547', '50% off \\ sale', null);
        $this->createPart('BC-547', '', null);

        $this->assertSame(['BC_547'], $this->getNames($this->repo->autocompleteSearch('BC_5')));
        $this->assertSame(['BC_547'], $this->getNames($this->repo->autocompleteSearch('%')));
        $this->assertSame(['BC_547'], $this->getNames($this->repo->autocompleteSearch('\\')));
    }

    public function testParameterNameSearchHasNoWildcards(): void
    {
        $em = self::getContainer()->get('doctrine')->getManager();
        foreach (['Voltage_max', 'VoltageXmax'] as $name) {
            $parameter = (new PartParameter())->setName($name);
            $em->find(Part::class, 1)->addParameter($parameter);
            $em->persist($parameter);
        }
        $em->flush();

        $repo = $em->getRepository(PartParameter::class);
        $this->assertSame(['Voltage_max'], array_column($repo->autocompleteParamName('Voltage_'), 'name'));
        $this->assertSame(['Voltage_max'], array_column($repo->autocompleteParamName('Voltage_max', true), 'name'));
    }

    public function testIpnSuggestionByDescription(): void
    {
        $this->createPart('p1', 'Zener 5V1', 'ZEN_1');
        $this->createPart('p2', 'Zener red', 'LED_7');
        $this->createPart('p3', 'Something else', 'ZEN_5');
        $this->createPart('p4', 'Something similar', 'ZENX9');
        $this->createPart('p5', 'Unnumbered', 'UNN');

        //The numbers of other formats do not matter, but the suggested IPN must be free
        $this->assertSame('ZEN_6', $this->repo->getIpnSuggestByDescription('Zener'));
        $this->assertSame('LED_8', $this->repo->getIpnSuggestByDescription('Zener red'));
        $this->assertSame('UNN_1', $this->repo->getIpnSuggestByDescription('Unnumbered'));
        $this->assertNull($this->repo->getIpnSuggestByDescription('%'));
        $this->assertNull($this->repo->getIpnSuggestByDescription('_ener'));
        $this->assertNull($this->repo->getIpnSuggestByDescription('Not existing'));
    }
}
