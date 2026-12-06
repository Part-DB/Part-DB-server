<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2022 Jan Böhmer (https://github.com/jbtronics)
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

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class DatatablesAvailabilityTest extends WebTestCase
{
    #[DataProvider('urlProvider')]
    public function testDataTable(string $url, ?array $ordering = null): void
    {
        //We have localized routes
        $url = '/en'.$url;

        //Try to access pages with admin, because he should be able to view every page!
        $client = static::createClient([], [
            'PHP_AUTH_USER' => 'admin',
            'PHP_AUTH_PW' => 'test',
        ]);
        $client->catchExceptions(false);
        $client->request('GET', $url);
        $this->assertTrue($client->getResponse()->isSuccessful(), 'Request not successful. Status code is '.$client->getResponse()->getStatusCode() . ' for URL '.$url);

        static::ensureKernelShutdown();
        $client = static::createClient([], [
            'PHP_AUTH_USER' => 'admin',
            'PHP_AUTH_PW' => 'test',
        ]);
        $client->catchExceptions(false);

        $post = ['_dt' => 'dt'];

        if ($ordering) {
            $post['order'] = $ordering;
        }

        $client->request('POST', $url, $post);
        $this->assertTrue($client->getResponse()->isSuccessful());
        $this->assertJson($client->getResponse()->getContent());
    }

    public static function urlProvider(): ?\Generator
    {
        //Part lists
        yield ['/category/1/parts'];
        yield ['/footprint/1/parts'];
        yield ['/manufacturer/1/parts'];
        yield ['/store_location/1/parts'];
        yield ['/supplier/1/parts'];
        yield ['/tags/1/parts'];
        yield ['/parts/by_tag/Test'];
        //A tag with tags below it, whose parts are included
        yield ['/parts/by_tag/Node%201'];
        yield ['/parts/search?keyword=test'];
        yield ['/parts'];

        yield ['/log/'];

        yield ['/attachment/list'];

        yield ['/planned_build'];

        //Test using filters
        yield ['/category/1/parts?part_filter%5Bname%5D%5Boperator%5D=%3D&part_filter%5Bname%5D%5Bvalue%5D=BC547&part_filter%5Bcategory%5D%5Boperator%5D=INCLUDING_CHILDREN&part_filter%5Btags%5D%5Boperator%5D=ANY&part_filter%5Btags%5D%5Bvalue%5D=Test&part_filter%5Bsubmit%5D='];
        yield ['/category/1/parts?part_filter%5Bcategory%5D%5Boperator%5D=INCLUDING_CHILDREN&part_filter%5Bstorelocation%5D%5Boperator%5D=%3D&part_filter%5Bstorelocation%5D%5Bvalue%5D=1&part_filter%5BattachmentsCount%5D%5Boperator%5D=%3D&part_filter%5BattachmentsCount%5D%5Bvalue1%5D=3&part_filter%5Bsubmit%5D='];
        //Filter over total amount
        yield ['/parts?part_filter%5BamountSum%5D%5Boperator%5D=>&part_filter%5BamountSum%5D%5Bvalue1%5D=1&part_filter%5Bsubmit%5D='];
        //Less than desired filter:
        yield ['/parts?part_filter%5BlessThanDesired%5D%5Bvalue%5D=true&part_filter%5Bsubmit%5D='];
        //Negated filters on to-many relations (use a subquery, see #578)
        yield ['/parts?part_filter%5Bproject%5D%5Boperator%5D=%21%3D&part_filter%5Bproject%5D%5Bvalue%5D=1&part_filter%5Bsubmit%5D='];
        yield ['/parts?part_filter%5Bstorelocation%5D%5Boperator%5D=EXCLUDING_CHILDREN&part_filter%5Bstorelocation%5D%5Bvalue%5D=1&part_filter%5Bsupplier%5D%5Boperator%5D=%21%3D&part_filter%5Bsupplier%5D%5Bvalue%5D=1&part_filter%5Bsubmit%5D='];
        yield ['/parts?part_filter%5BattachmentType%5D%5Boperator%5D=EXCLUDING_CHILDREN&part_filter%5BattachmentType%5D%5Bvalue%5D=1&part_filter%5BlotOwner%5D%5Boperator%5D=%21%3D&part_filter%5BlotOwner%5D%5Bvalue%5D=4&part_filter%5Bsubmit%5D='];

        //Test regex search
        yield ['/parts/search?category=1&comment=1&description=1&ipn=1&keyword=test&mpn=1&name=1&ordernr=1&regex=1&storelocation=1&tags=1'];
    }

    public function testOrdering(): void
    {
        //Amount ordering (which uses the dynamic amount calculation)
        $this->testDataTable('/parts', [['column' => 9, 'dir' => 'asc']]);
    }
}
