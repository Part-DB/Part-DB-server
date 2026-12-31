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

final class PartAssociationsEndpointTest extends CrudEndpointTestCase
{

    protected function getBasePath(): string
    {
        return '/api/part_associations';
    }

    public function testGetCollection(): void
    {
        $this->_testGetCollection();
        self::assertJsonContains([
            'hydra:totalItems' => 0,
        ]);
    }

    public function testLifeCycle(): void
    {
        $response = $this->_testPostItem([
            "owner" => '/api/parts/1',
            "other" => '/api/parts/2',
            'type' => 'compatible',
        ]);
        self::assertJsonContains(['type' => 'compatible']);

        $id = $this->getIdOfCreatedElement($response);

        $this->_testGetItem($id);

        $this->_testPatchItem($id, [
            'comment' => 'Test comment',
            'type' => 'supersedes',
        ]);
        self::assertJsonContains(['type' => 'supersedes']);

        $response = self::createAuthenticatedClient()->request('GET', $this->getItemPath($id).'?properties[]=comment');
        self::assertArrayNotHasKey('type', $response->toArray());
        $response = self::createAuthenticatedClient()->request('GET', $this->getItemPath($id).'?properties[]=type');
        self::assertSame('supersedes', $response->toArray()['type']);

        //The numbers used by Part-DB 2.x are rejected
        foreach ([1, 'COMPATIBLE', 'unknown'] as $invalid) {
            $client = self::createAuthenticatedClient();
            $client->request('PATCH', $this->getItemPath($id), [
                'json' => ['type' => $invalid],
                'headers' => ['Content-Type' => 'application/merge-patch+json'],
            ]);
            self::assertContains($client->getResponse()?->getStatusCode(), [400, 422]);
        }

        $this->_testDeleteItem($id);
    }
}