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

namespace App\Tests\API;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the filters of the list endpoints using the example of the parts.
 */
final class FilterTest extends AuthenticatedApiTestCase
{
    private function createParts(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        //name, comment, minimum amount, favorite, tags
        foreach ([['B', 'x', 5, true, 'red'], ['A', 'y', 10, false, 'red,blue'], ['A', 'x', 20, false, '']] as [$name, $comment, $amount, $favorite, $tags]) {
            $part = new Part();
            $part->setName('Filter '.$name);
            $part->setComment($comment);
            $part->setMinAmount($amount);
            $part->setFavorite($favorite);
            $part->setTags($tags);
            $part->setCategory($em->find(Category::class, 1));
            $em->persist($part);
            //Ensure that the IDs have the order of the array
            $em->flush();
        }
    }

    public static function filterProvider(): \Iterator
    {
        yield 'like' => ['name=Filter A', [10, 20]];
        yield 'multiple filters' => ['comment=x&favorite=0', [20]];
        yield 'boolean' => ['favorite=true', [5]];
        yield 'boolean as number' => ['favorite=0', [10, 20]];
        yield 'tag' => ['tags=red', [5, 10]];
        yield 'entity' => ['category=999999', []];
        yield 'greater' => ['minamount[gt]=10', [20]];
        yield 'range' => ['minamount[gte]=5&minamount[lt]=20', [5, 10]];
        yield 'between' => ['minamount[between]=6..20', [10, 20]];
        yield 'not equal' => ['minamount[ne]=10', [5, 20]];
        yield 'text instead of number is ignored' => ['minamount[gt]=abc', [5, 10, 20]];
        yield 'date' => ['addedDate[after]=2020-01-01', [5, 10, 20]];
        yield 'date in the future' => ['addedDate[after]=2100-01-01', []];
        yield 'sort descending' => ['order[id]=desc', [20, 10, 5]];
        yield 'sort by multiple properties' => ['order[name]=asc&order[id]=desc', [20, 10, 5]];
        yield 'the first property given by the client has priority' => ['order[id]=asc&order[name]=asc', [5, 10, 20]];
        yield 'unknown sort property is ignored' => ['order[password]=asc&order[id]=desc', [20, 10, 5]];
    }

    /**
     * @param  int[]  $expected The minimum amounts of the expected parts
     */
    #[DataProvider('filterProvider')]
    public function testFilter(string $query, array $expected): void
    {
        $this->createParts();
        $query .= (str_contains($query, 'name=') ? '' : '&name=Filter%25').(str_contains($query, 'order[') ? '' : '&order[id]=asc');

        $response = self::createAuthenticatedClient()->request('GET', '/api/parts?'.$query);
        self::assertResponseIsSuccessful();
        self::assertEquals($expected, array_column($response->toArray()['hydra:member'], 'minamount'));
    }

    public static function invalidFilterProvider(): \Iterator
    {
        yield 'like' => ['name[]=1', 400];
        yield 'tag' => ['tags[]=1', 400];
        yield 'entity' => ['category[]=1', 400];
        yield 'storage location' => ['storage_location[]=1', 400];
        yield 'boolean' => ['favorite=abc', 422];
        yield 'date without operator' => ['addedDate=2020-01-01', 422];
        yield 'properties' => ['properties=name', 422];
    }

    #[DataProvider('invalidFilterProvider')]
    public function testInvalidFilterIsRejected(string $query, int $status): void
    {
        self::createAuthenticatedClient()->request('GET', '/api/parts?'.$query);
        self::assertResponseStatusCodeSame($status);
    }

    public function testFiltersAreNotAppliedToSingleElements(): void
    {
        self::createAuthenticatedClient()->request('GET', '/api/parts/1?name=other&order[name]=asc');
        self::assertResponseIsSuccessful();
    }

    public function testPropertiesCanBeSelectedForSingleElements(): void
    {
        $data = self::createAuthenticatedClient()->request('GET', '/api/parts/1?properties[]=name', ['headers' => ['Accept' => 'application/json']])->toArray();
        self::assertSame(['name'], array_keys($data));
    }

    public function testLabelProfilesCanBeFiltered(): void
    {
        foreach (['show_in_dropdown=true', 'show_in_dropdown=1', 'options.supported_element=part'] as $query) {
            $response = self::createAuthenticatedClient()->request('GET', '/api/label_profiles?'.$query);
            self::assertResponseIsSuccessful();
            self::assertNotSame([], $response->toArray()['hydra:member'], $query);
        }
    }
}
