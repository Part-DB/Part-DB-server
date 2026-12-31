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

final class ProjectBOMEntriesEndpointTest extends CrudEndpointTestCase
{

    protected function getBasePath(): string
    {
        return '/api/project_bom_entries';
    }

    public function testGetCollection(): void
    {
        $this->_testGetCollection();
    }

    public function testItemLifecycle(): void
    {
        $response = $this->_testPostItem([
            'project' => '/api/projects/1',
            'part' => '/api/parts/1',
            'quantity' => 1,
        ]);

        $new_id = $this->getIdOfCreatedElement($response);

        //Check if the new item is in the database
        $this->_testGetItem($new_id);

        //Check if we can change the item
        $this->_testPatchItem($new_id, [
            'quantity' => 2,
        ]);

        //Check if we can delete the item
        $this->_testDeleteItem($new_id);
    }

    public function testSamePartCanNotBeAddedTwiceToAProject(): void
    {
        $first = $this->getIdOfCreatedElement($this->_testPostItem([
            'project' => '/api/projects/1',
            'part' => '/api/parts/2',
            'quantity' => 1,
        ]));
        $second = $this->getIdOfCreatedElement($this->_testPostItem([
            'project' => '/api/projects/1',
            'part' => '/api/parts/3',
            'quantity' => 1,
        ]));

        //Neither a new entry nor a changed one can use a part, which is already in the BOM
        self::createAuthenticatedClient()->request('POST', $this->getBasePath(), ['json' => [
            'project' => '/api/projects/1',
            'part' => '/api/parts/2',
            'quantity' => 1,
        ]]);
        self::assertResponseStatusCodeSame(422);

        self::createAuthenticatedClient()->request('PATCH', $this->getBasePath() . '/' . $second, [
            'json' => ['part' => '/api/parts/2'],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertResponseStatusCodeSame(422);

        //But the entry using the part itself can still be changed
        $this->_testPatchItem($first, ['quantity' => 3]);

        $this->_testDeleteItem($first);
        $this->_testDeleteItem($second);
    }

    public function testMultipleEntriesWithoutPartCanBeAdded(): void
    {
        $ids = [];
        foreach (['First', 'Second'] as $name) {
            $ids[] = $this->getIdOfCreatedElement($this->_testPostItem([
                'project' => '/api/projects/1',
                'name' => $name,
                'quantity' => 1,
            ]));
        }

        foreach ($ids as $id) {
            $this->_testDeleteItem($id);
        }
    }

    public function testCurrencyOfThePrice(): void
    {
        $id = $this->getIdOfCreatedElement($this->_testPostItem([
            'project' => '/api/projects/1',
            'name' => 'Assembly',
            'quantity' => 1,
            'price' => '1.5',
            'price_currency' => '/api/currencies/1',
        ]));

        $data = self::createAuthenticatedClient()->request('GET', $this->getItemPath($id))->toArray();
        self::assertSame('/api/currencies/1', $data['price_currency']['@id']);

        $this->_testPatchItem($id, ['price_currency' => null]);
        $data = self::createAuthenticatedClient()->request('GET', $this->getItemPath($id))->toArray();
        self::assertNull($data['price_currency'] ?? null);
    }

    public function testGetBomOfProject(): void
    {
        $response = self::createAuthenticatedClient()->request('GET', '/api/projects/1/bom');
        self::assertResponseIsSuccessful();
    }
}