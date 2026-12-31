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

use App\Tests\API\Endpoints\CrudEndpointTestCase;

final class OrderdetailsEndpointTest extends CrudEndpointTestCase
{

    protected function getBasePath(): string
    {
        return '/api/orderdetails';
    }

    public function testGetCollection(): void
    {
        $this->_testGetCollection();
        self::assertJsonContains([
            'hydra:totalItems' => 2,
        ]);
    }

    public function testGetItem(): void
    {
        $this->_testGetItem(1);
        $this->_testGetItem(2);
    }

    public function testCreateItem(): void
    {
        $this->_testPostItem([
            'supplier' => '/api/suppliers/1',
            'part' => '/api/parts/2',
        ]);
    }

    public function testUpdateItem(): void
    {
        $response = $this->_testPostItem([
            'supplier' => '/api/suppliers/1',
            'part' => '/api/parts/2',
        ]);

        $id = $this->getIdOfCreatedElement($response);

        $this->_testPatchItem($id, [
            'supplier_part_number' => 'API test',
            'prices_include_vat' => true,
        ]);
    }

    public function testRenamedPropertiesCanBeFilteredSortedAndSelected(): void
    {
        $this->_testPostItem(['supplier' => '/api/suppliers/1', 'part' => '/api/parts/2', 'supplier_part_number' => 'ZZ-1', 'prices_include_vat' => false]);
        $client = self::createAuthenticatedClient();

        $data = $client->request('GET', '/api/orderdetails?supplier_part_number=ZZ%25&properties[]=supplier_part_number&properties[]=prices_include_vat')->toArray();
        self::assertCount(1, $data['hydra:member']);
        self::assertSame('ZZ-1', $data['hydra:member'][0]['supplier_part_number']);
        self::assertFalse($data['hydra:member'][0]['prices_include_vat']);
        self::assertArrayNotHasKey('supplier', $data['hydra:member'][0]);

        $data = $client->request('GET', '/api/orderdetails?order[supplier_part_number]=desc')->toArray();
        self::assertSame('ZZ-1', $data['hydra:member'][0]['supplier_part_number']);

        $data = $client->request('GET', '/api/parts/2?properties[orderdetails][]=supplier_part_number')->toArray();
        self::assertSame('ZZ-1', $data['orderdetails'][0]['supplier_part_number']);

        $client->request('POST', '/api/orderdetails', ['json' => [
            'supplier' => '/api/suppliers/1', 'part' => '/api/parts/2', 'supplier_part_number' => str_repeat('x', 256),
        ]]);
        self::assertResponseStatusCodeSame(422);
        self::assertJsonContains(['violations' => [['propertyPath' => 'supplier_part_number']]]);
    }

    public function testDeleteItem(): void
    {
        $this->_testDeleteItem(2);
    }
}