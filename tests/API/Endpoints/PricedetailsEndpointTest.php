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

use App\Entity\PriceInformations\Pricedetail;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;

use App\Tests\API\Endpoints\CrudEndpointTestCase;

final class PricedetailsEndpointTest extends CrudEndpointTestCase
{

    protected function getBasePath(): string
    {
        return '/api/pricedetails';
    }

    public function testGetCollection(): void
    {
        $this->_testGetCollection();
        self::assertJsonContains([
            'hydra:totalItems' => 4,
        ]);
    }

    public function testGetItem(): void
    {
        $this->_testGetItem(1);
        $this->_testGetItem(2);
        $this->_testGetItem(3);
    }

    public function testCreateItem(): void
    {
        $this->_testPostItem([
            'price' => '2.0',
            'orderdetail' => '/api/orderdetails/1',
            'min_discount_quantity' => 1000,
        ]);
    }

    public function testUpdateItem(): void
    {
        $this->_testPatchItem(1, [
           'price' => '3.5',
            'min_discount_quantity' => 10,
        ]);
    }

    public function testDeleteItem(): void
    {
        $this->_testDeleteItem(1);
    }

    public static function priceProvider(): \Iterator
    {
        yield 'string' => ['5.5', '5.5'];
        yield 'float' => [5.5, '5.5'];
        yield 'float without exact binary representation' => [0.1, '0.1'];
        yield 'integer' => [5, '5'];
    }

    #[DataProvider('priceProvider')]
    public function testPriceCanBeStringOrNumber(string|float|int $price, string $expected): void
    {
        //The quantity must be unique for each orderdetail
        $this->_testPatchItem(1, ['price' => $price, 'min_discount_quantity' => 77]);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        $saved = $em->find(Pricedetail::class, 1)?->getPrice();
        self::assertTrue($saved?->isEqualTo($expected), (string) $saved);
    }

    public static function invalidPriceProvider(): \Iterator
    {
        yield 'text' => ['abc'];
        yield 'decimal comma' => ['1,5'];
        yield 'object' => [['value' => 5]];
        yield 'empty object' => [new \stdClass()];
        yield 'list' => [[5]];
        yield 'boolean' => [true];
    }

    #[DataProvider('invalidPriceProvider')]
    public function testInvalidPriceIsRejected(mixed $price): void
    {
        $response = self::createAuthenticatedClient()->request('PATCH', $this->getItemPath(1), [
            'json' => ['price' => $price, 'min_discount_quantity' => 77],
            'headers' => ['Content-Type' => 'application/merge-patch+json'],
        ]);
        self::assertContains($response->getStatusCode(), [400, 422], $response->getContent(false));
        self::assertStringContainsString('price', $response->getContent(false));
    }
}
