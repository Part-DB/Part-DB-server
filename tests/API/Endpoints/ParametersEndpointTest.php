<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2024 Jan Böhmer (https://github.com/jbtronics)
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

declare(strict_types=1);


namespace App\Tests\API\Endpoints;

use ApiPlatform\Test\Client;
use App\DataFixtures\APITokenFixtures;
use App\Entity\Parameters\FootprintParameter;
use App\Entity\Parameters\GroupParameter;
use App\Entity\Parameters\PartParameter;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\Group;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

final class ParametersEndpointTest extends CrudEndpointTestCase
{

    protected function getBasePath(): string
    {
        return '/api/parameters';
    }

    public function testElementLifecycle(): void
    {
        //Type should be automatically guessed from the element
        $this->_testPostItem([
            'name' => 'test',
            'element' => '/api/parts/1',
        ]);

        //Or manually set
        $response = $this->_testPostItem([
            'name' => 'test',
            'element' => '/api/footprints/1',
            '_type' => 'Footprint'
        ]);

        $id = $this->getIdOfCreatedElement($response);

        //Check if the new item is in the database
        $this->_testGetItem($id);

        //Check if we can change the item
        $this->_testPatchItem($id, [
            'name' => 'test2',
        ]);

        //Check if we can delete the item
        $this->_testDeleteItem($id);
    }

    /**
     * Creates parameters for a part, a footprint and a group.
     */
    private function createParameters(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);

        foreach ([
            [new PartParameter(), Part::class, 'list_part', 1000.0],
            [new FootprintParameter(), Footprint::class, 'list_footprint', 5000.0],
            [new GroupParameter(), Group::class, 'list_group', 20000.0],
        ] as [$parameter, $class, $name, $value]) {
            $parameter->setName($name);
            $parameter->setValueTypical($value);
            $parameter->setElement($em->getRepository($class)->findOneBy([]));
            $em->persist($parameter);
        }
        $em->flush();
    }

    /**
     * @return string[] The names of the returned parameters
     */
    private function getNames(Client $client, string $query): array
    {
        $response = $client->request('GET', '/api/parameters?'.$query);
        self::assertResponseIsSuccessful();
        $data = $response->toArray();
        $names = array_column($data['hydra:member'], 'name');
        //Parameters which are not readable must not be counted either
        self::assertSame(count($names), $data['hydra:totalItems']);

        return $names;
    }

    public static function listProvider(): \Iterator
    {
        yield 'all' => ['name=list_%25&order[name]=asc', ['list_footprint', 'list_group', 'list_part']];
        yield 'range' => ['name=list_%25&value_typical[gte]=1000&value_typical[lt]=20000&order[name]=desc', ['list_part', 'list_footprint']];
        yield 'no result' => ['name=list_%25&value_typical[gt]=20000', []];
    }

    #[DataProvider('listProvider')]
    public function testList(string $query, array $expected): void
    {
        $client = static::createAuthenticatedClient();
        $this->createParameters();

        self::assertSame($expected, $this->getNames($client, $query));
    }

    public function testListOnlyContainsReadableParameters(): void
    {
        //The user of this token can not read groups
        $client = static::createAuthenticatedClient(APITokenFixtures::TOKEN_READONLY);
        $this->createParameters();

        self::assertSame(['list_footprint', 'list_part'], $this->getNames($client, 'name=list_%25&order[name]=asc'));
    }

    public function testListContainsElement(): void
    {
        $client = static::createAuthenticatedClient();
        $this->createParameters();

        $data = $client->request('GET', '/api/parameters?name=list_part')->toArray();
        self::assertStringStartsWith('/api/parts/', $data['hydra:member'][0]['element']['@id']);
    }
}
