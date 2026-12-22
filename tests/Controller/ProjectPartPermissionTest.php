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

namespace App\Tests\Controller;

use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\PriceInformations\Pricedetail;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Users who are allowed to access projects, but not parts, must not get any part data via the BOM of a project.
 */
final class ProjectPartPermissionTest extends WebTestCase
{
    /** Values of the parts, which must not be contained in any response */
    private const SECRETS = ['SecretPart', 'SecretDescription', 'SecretCategory', 'SecretLocation', 'SecretSupplier',
        'SecretOrderNumber', 'SecretBuildPart', '4242', '77.31'];

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private User $user;
    private int $projectId;
    private int $bomEntryId;
    private int $partId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $this->user = new User();
        $this->user->setName('project_only');
        $this->user->setPassword('unused');
        $this->user->setNeedPwChange(false);
        $this->em->persist($this->user);

        $category = (new Category())->setName('SecretCategory');
        $location = (new StorageLocation())->setName('SecretLocation');
        $supplier = (new Supplier())->setName('SecretSupplier');

        $part = new Part();
        $part->setName('SecretPart');
        $part->setDescription('SecretDescription');
        $part->setCategory($category);
        $lot = new PartLot();
        $lot->setAmount(4242);
        $lot->setStorageLocation($location);
        $part->addPartLot($lot);
        $price = new Pricedetail();
        $price->setPrice(BigDecimal::of('77.31'));
        $orderdetail = new Orderdetail();
        $orderdetail->setSupplier($supplier);
        $orderdetail->setSupplierpartnr('SecretOrderNumber');
        $orderdetail->addPricedetail($price);
        $part->addOrderdetail($orderdetail);

        $project = new Project();
        $project->setName('Visible project');
        $project->setDescription('Visible description');
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $entry->setQuantity(1);
        $project->addBomEntry($entry);

        $buildPart = new Part();
        $buildPart->setName('SecretBuildPart');
        $buildPart->setCategory($category);
        $project->setBuildPart($buildPart);

        foreach ([$category, $location, $supplier, $part, $buildPart, $project] as $entity) {
            $this->em->persist($entity);
        }
        $this->em->flush();

        $this->projectId = $project->getID();
        $this->bomEntryId = $entry->getID();
        $this->partId = $part->getID();
    }

    /**
     * @param array<string, string[]> $permissions
     */
    private function loginWithPermissions(array $permissions): void
    {
        $permissionManager = self::getContainer()->get(PermissionManager::class);
        foreach ($permissions as $permission => $operations) {
            foreach ($operations as $operation) {
                $permissionManager->setPermission($this->user, $permission, $operation, true);
            }
        }
        $this->em->flush();
        $this->client->loginUser($this->user);
    }

    private function request(string $method, string $url, array $parameters = []): string
    {
        $url = strtr($url, [
            '{project}' => (string) $this->projectId,
            '{entry}' => (string) $this->bomEntryId,
            '{part}' => (string) $this->partId,
        ]);
        $server = str_starts_with($url, '/api') ? ['HTTP_ACCEPT' => 'application/json'] : [];
        $this->client->request($method, $url, $parameters, server: $server);

        return (string) $this->client->getResponse()->getContent();
    }

    private static function tableRequest(): array
    {
        $names = ['id', 'name', 'description', 'category', 'instockAmount', 'storelocation', 'price'];

        return [
            '_dt' => 'dt', 'draw' => 1, 'start' => 0, 'length' => 10, 'order' => [],
            'search' => ['value' => '', 'regex' => false],
            'columns' => array_map(static fn (string $name): array => [
                'data' => $name, 'name' => '', 'searchable' => false, 'orderable' => false,
                'search' => ['value' => '', 'regex' => false],
            ], $names),
            'exportColumns' => $names,
            'exportLabels' => $names,
        ];
    }

    /**
     * Paths which are completely denied without the permission to read parts: [method, url, parameters, a value which
     * is contained in the response for users who can read parts (null if the response is not checked)]
     */
    public static function deniedPathsProvider(): \Iterator
    {
        yield 'BOM table' => ['POST', '/en/project/{project}/info', self::tableRequest(), 'SecretPart'];
        yield 'build page' => ['GET', '/en/project/{project}/build?n=1', [], 'SecretPart'];
        yield 'BOM CSV export' => ['POST', '/en/project/{project}/bom/export', self::tableRequest(), 'SecretPart'];
        yield 'full export' => ['GET', '/en/project/{project}/export?format=json&level=full', [], 'SecretOrderNumber'];
        yield 'full export of all projects' => ['GET', '/en/project/export?format=json&level=full', [], 'SecretOrderNumber'];
        yield 'edit BOM entry' => ['GET', '/en/project/{project}/bom/{entry}/edit', [], 'SecretPart'];
        yield 'add parts' => ['GET', '/en/project/{project}/add_parts?parts={part}', [], 'SecretPart'];
        yield 'add parts without project' => ['GET', '/en/project/add_parts?parts={part}', [], 'SecretPart'];
        yield 'import BOM' => ['GET', '/en/project/{project}/import_bom', [], null];
        yield 'API: BOM of a project' => ['GET', '/api/projects/{project}/bom', [], 'SecretPart'];
        yield 'API: BOM entries' => ['GET', '/api/project_bom_entries', [], 'SecretPart'];
        yield 'API: BOM entry' => ['GET', '/api/project_bom_entries/{entry}', [], 'SecretPart'];
    }

    #[DataProvider('deniedPathsProvider')]
    public function testIsDeniedWithoutPartReadPermission(string $method, string $url, array $parameters, ?string $expected): void
    {
        //Even the permission to edit projects does not allow to see the parts
        $this->loginWithPermissions(['projects' => ['read', 'edit'], 'api' => ['access_api']]);

        //The content is not checked, as the exception page of the debug mode contains parts of the source code
        $this->request($method, $url, $parameters);
        self::assertResponseStatusCodeSame(403);
    }

    #[DataProvider('deniedPathsProvider')]
    public function testIsAllowedWithPartReadPermission(string $method, string $url, array $parameters, ?string $expected): void
    {
        $this->loginWithPermissions(['projects' => ['read', 'edit'], 'parts' => ['read'], 'api' => ['access_api']]);

        $content = $this->request($method, $url, $parameters);
        self::assertResponseIsSuccessful();
        if ($expected !== null) {
            self::assertStringContainsString($expected, $content);
        }
    }

    /**
     * Paths which stay accessible without the permission to read parts, but do not contain any part data:
     * [url, a value which is contained in the response for users who can read parts (null if there is none)]
     */
    public static function redactedPathsProvider(): \Iterator
    {
        yield 'info page' => ['/en/project/{project}/info', 'SecretBuildPart'];
        yield 'edit page' => ['/en/project/{project}/edit', 'SecretPart'];
        yield 'simple export' => ['/en/project/{project}/export?format=json&level=simple', null];
        yield 'extended export' => ['/en/project/{project}/export?format=json&level=extended', null];
        yield 'API: project' => ['/api/projects/{project}', 'SecretBuildPart'];
        yield 'API: projects' => ['/api/projects?itemsPerPage=100', 'SecretBuildPart'];
    }

    #[DataProvider('redactedPathsProvider')]
    public function testDoesNotContainPartDataWithoutPartReadPermission(string $url, ?string $expected): void
    {
        $this->loginWithPermissions(['projects' => ['read'], 'api' => ['access_api']]);

        $content = $this->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Visible project', $content);
        foreach (self::SECRETS as $secret) {
            self::assertStringNotContainsString($secret, $content);
        }
    }

    #[DataProvider('redactedPathsProvider')]
    public function testContainsPartDataWithPartReadPermission(string $url, ?string $expected): void
    {
        $this->loginWithPermissions(['projects' => ['read'], 'parts' => ['read'], 'api' => ['access_api']]);

        $content = $this->request('GET', $url);
        self::assertResponseIsSuccessful();
        if ($expected !== null) {
            self::assertStringContainsString($expected, $content);
        }
    }

    public function testEditingAProjectWithoutPartReadPermissionKeepsTheBOM(): void
    {
        $this->loginWithPermissions(['projects' => ['read', 'edit']]);

        $crawler = $this->client->request('GET', sprintf('/en/project/%d/edit', $this->projectId));
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="project_admin_form"]')->form();
        $form['project_admin_form[name]'] = 'Renamed project';
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        self::assertSame('Renamed project',
            $connection->fetchOne('SELECT name FROM projects WHERE id = ?', [$this->projectId]));
        self::assertSame($this->partId,
            (int) $connection->fetchOne('SELECT id_part FROM project_bom_entries WHERE id = ?', [$this->bomEntryId]));
    }
}
