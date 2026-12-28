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

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use ApiPlatform\Metadata\QueryParameter;
use App\ApiPlatform\Filter\MultiSortFilter;
use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\PartAttachment;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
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
        yield 'empty values are ignored' => ['minamount[gt]=&minamount[lt]=20&addedDate[after]=&order[name]=&order[id]=asc', [5, 10]];
        yield 'entity with children' => ['category=1%2B%2B, 999999', [5, 10, 20]];
        yield 'entity ID out of range' => ['category=99999999999999999999', []];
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
        yield 'entity with invalid ID' => ['category=1x', 400];
        yield 'entity with name' => ['category=1,abc', 400];
        yield 'storage location with invalid ID' => ['storage_location=abc', 400];
        yield 'text instead of number' => ['minamount[gt]=abc', 400];
        yield 'infinite number' => ['minamount[lt]=1e999', 400];
        yield 'number without operator' => ['mass=5', 400];
        yield 'number with unknown operator' => ['mass[foo]=5', 400];
        yield 'incomplete range' => ['mass[between]=1', 400];
        yield 'invalid range' => ['mass[between]=1..x', 400];
        yield 'invalid date' => ['addedDate[after]=foo', 400];
        yield 'date with unknown operator' => ['addedDate[foo]=2020-01-01', 422];
        yield 'invalid sort direction' => ['order[name]=foo', 400];
        yield 'sort without property' => ['order=name', 400];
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

    public function testFilterByAssociatedElements(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $ids = [];
        //Everything exists twice, so that a filter which is ignored would return too many elements
        foreach ([0, 1] as $i) {
            $location = (new StorageLocation())->setName('Filter location '.$i);
            $supplier = (new Supplier())->setName('Filter supplier '.$i);
            $project = (new Project())->setName('Filter project '.$i);
            $part = (new Part())->setName('Filter part '.$i)->setCategory($em->find(Category::class, 1))->setGtin(['4006381333931', '96385074'][$i]);
            $lot = (new PartLot())->setStorageLocation($location);
            $part->addPartLot($lot);
            $orderdetail = (new Orderdetail())->setSupplier($supplier)->setSupplierpartnr('filter');
            $part->addOrderdetail($orderdetail);
            $attachment = new PartAttachment();
            $attachment->setName('Filter')->setAttachmentType($em->find(AttachmentType::class, 1))->setExternalPath('https://example.invalid/'.$i);
            $part->addAttachment($attachment);
            $bomEntry = (new ProjectBOMEntry())->setPart($part)->setQuantity(1);
            $project->addBomEntry($bomEntry);
            $build = (new PlannedBuild())->setProject($project);
            $build->setName('Filter build '.$i);
            foreach ([$location, $supplier, $part, $project, $build] as $entity) {
                $em->persist($entity);
            }
            $em->flush();
            $ids[$i] = array_map(static fn ($entity) => $entity->getID(), compact('location', 'supplier', 'project', 'part', 'lot', 'orderdetail', 'attachment', 'bomEntry', 'build'));
        }

        $id = $ids[0];
        $client = self::createAuthenticatedClient();
        foreach ([
            ['/api/parts?gtin=4006381333931', [$id['part']]],
            ['/api/part_lots?part='.$id['part'], [$id['lot']]],
            ['/api/part_lots?part='.$id['part'].','.$ids[1]['part'], [$id['lot'], $ids[1]['lot']]],
            ['/api/part_lots?storage_location='.$id['location'], [$id['lot']]],
            ['/api/orderdetails?part='.$id['part'], [$id['orderdetail']]],
            ['/api/orderdetails?supplier='.$id['supplier'], [$id['orderdetail']]],
            ['/api/parts/'.$id['part'].'/orderdetails?supplier='.$ids[1]['supplier'], []],
            ['/api/project_bom_entries?part='.$id['part'], [$id['bomEntry']]],
            ['/api/project_bom_entries?project='.$id['project'], [$id['bomEntry']]],
            ['/api/planned_builds?project='.$id['project'], [$id['build']]],
            ['/api/planned_builds?status=planned&name=Filter build 1', [$ids[1]['build']]],
            ['/api/planned_builds?status=built&name=Filter%25', []],
            ['/api/planned_builds?name=Filter%25&order[name]=desc', [$ids[1]['build'], $id['build']]],
            ['/api/attachments?element=/api/parts/'.$id['part'], [$id['attachment']]],
            ['/api/attachments?name=other&element=/api/parts/'.$id['part'], []],
            //An element of another type must not find the attachments of the part
            ['/api/attachments?name=Filter&element=/api/categories/1', []],
            ['/api/attachments?element=/api/parts/999999', []],
        ] as [$url, $expected]) {
            $data = $client->request('GET', $url)->toArray();
            self::assertSame($expected, array_column($data['hydra:member'], 'id'), $url);
        }
    }

    public static function invalidAssociatedFilterProvider(): \Iterator
    {
        yield 'ID instead of IRI' => ['/api/attachments?element=1', 400];
        yield 'multiple values' => ['/api/attachments?element[]=/api/parts/1', 400];
        yield 'element without attachments' => ['/api/attachments?element=/api/part_lots/1', 400];
        yield 'unknown status' => ['/api/planned_builds?status=abc', 422];
    }

    #[DataProvider('invalidAssociatedFilterProvider')]
    public function testInvalidAssociatedFilterIsRejected(string $url, int $status): void
    {
        self::createAuthenticatedClient()->request('GET', $url);
        self::assertResponseStatusCodeSame($status);
    }

    public function testSortingHasATieBreaker(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $filter = new MultiSortFilter();
        foreach ([[['name' => 'desc'], 'part.name DESC, part.id DESC'], [['id' => 'asc', 'name' => 'desc'], 'part.id ASC, part.name DESC']] as [$order, $expected]) {
            $qb = $em->createQueryBuilder()->select('part')->from(Part::class, 'part');
            $parameter = (new QueryParameter(key: 'order', properties: ['name', 'id']))->setValue($order);
            $filter->apply($qb, new QueryNameGenerator(), Part::class, null, ['parameter' => $parameter]);
            self::assertStringEndsWith('ORDER BY '.$expected, $qb->getDQL());
        }
    }
}
