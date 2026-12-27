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

namespace App\Tests\Mcp;

use App\Entity\Parts\Category;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\UserSystem\ApiToken;
use App\Entity\UserSystem\ApiTokenLevel;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PermissionManager;
use App\Settings\AISettings\McpSettings;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * End-to-end check that MCP tools enforce the permissions of the token owner, even when the token owner is only
 * allowed to use the MCP endpoint (api.use_mcp / api.access_api) but has no permission on the data itself.
 */
final class McpToolPermissionEnforcementTest extends WebTestCase
{
    private const TOKEN_MCP_ONLY = 'tcp_mcponlynoread';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        //Save it, as unsaved changes get lost when the services are reset between two requests
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(McpSettings::class)->enabled = true;
        $settingsManager->save(McpSettings::class);

        //Give the "noread" user (which has no permissions at all) only the permission to use MCP
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'noread']);
        self::assertNotNull($user);
        self::getContainer()->get(PermissionManager::class)->setPermission($user, 'api', 'use_mcp', true);
        self::getContainer()->get(PermissionManager::class)->setPermission($user, 'api', 'access_api', true);

        $token = new ApiToken();
        $token->setName('mcp only');
        $token->setUser($user);
        $token->setLevel(ApiTokenLevel::FULL);
        $property = (new \ReflectionClass($token))->getProperty('token');
        $property->setValue($token, self::TOKEN_MCP_ONLY);
        $em->persist($token);
        $em->flush();
    }

    private function sendRpc(string $method, array $params = [], ?string $sessionId = null, int $id = 1): array
    {
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN_MCP_ONLY,
        ];
        if (null !== $sessionId) {
            $server['HTTP_MCP_SESSION_ID'] = $sessionId;
        }

        $payload = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];
        if ([] !== $params) {
            $payload['params'] = $params;
        }

        $this->client->request('POST', '/mcp', server: $server, content: json_encode($payload, JSON_THROW_ON_ERROR));

        $content = (string) $this->client->getResponse()->getContent();
        if (preg_match('/^data:\s*(.+)$/m', $content, $matches)) {
            $content = $matches[1];
        }

        return json_decode($content, true, flags: JSON_THROW_ON_ERROR);
    }

    private function initialize(): string
    {
        $this->sendRpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'part-db-permission-test', 'version' => '1.0'],
        ]);
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->headers->get('Mcp-Session-Id');
    }

    public static function readToolProvider(): iterable
    {
        yield 'search_parts' => ['search_parts', ['keyword' => '']];
        yield 'advanced_search_parts' => ['advanced_search_parts', new \stdClass()];
        yield 'get_part_details' => ['get_part_details', ['id' => 1]];
        yield 'list_categories' => ['list_categories', new \stdClass()];
        yield 'list_storage_locations' => ['list_storage_locations', new \stdClass()];
        yield 'list_projects' => ['list_projects', new \stdClass()];
        yield 'list_attachment_types' => ['list_attachment_types', new \stdClass()];
    }

    #[DataProvider('readToolProvider')]
    public function testReadToolsAreDeniedWithoutReadPermission(string $tool, array|\stdClass $arguments): void
    {
        $sessionId = $this->initialize();

        $data = $this->sendRpc('tools/call', ['name' => $tool, 'arguments' => $arguments], $sessionId, 2);

        $denied = isset($data['error']) || (true === ($data['result']['isError'] ?? false));
        self::assertTrue($denied, sprintf('Tool "%s" must be denied for a token without read permission, got: %s', $tool, json_encode($data)));
    }

    public function testToolsListHidesReadToolsWithoutReadPermission(): void
    {
        $sessionId = $this->initialize();

        $data = $this->sendRpc('tools/list', sessionId: $sessionId, id: 2);
        $toolNames = array_column($data['result']['tools'] ?? [], 'name');

        self::assertNotContains('search_parts', $toolNames);
        self::assertNotContains('advanced_search_parts', $toolNames);
    }

    /**
     * The details of a project must only contain its parts, if the user is allowed to read parts.
     */
    #[DataProvider('projectDetailsProvider')]
    public function testProjectDetailsOnlyContainPartsWithPartReadPermission(bool $canReadParts): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'noread']);
        $permissionManager = self::getContainer()->get(PermissionManager::class);
        $permissionManager->setPermission($user, 'projects', 'read', true);
        $permissionManager->setPermission($user, 'parts', 'read', $canReadParts);

        $category = (new Category())->setName('MCP category');
        $part = new Part();
        $part->setName('SecretPart');
        $part->setCategory($category);
        $buildPart = new Part();
        $buildPart->setName('SecretBuildPart');
        $buildPart->setCategory($category);
        $entry = new ProjectBOMEntry();
        $entry->setPart($part);
        $project = new Project();
        $project->setName('Visible project');
        $project->addBomEntry($entry);
        $project->setBuildPart($buildPart);
        foreach ([$category, $part, $buildPart, $project] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $id = $project->getID();
        $em->clear();

        $sessionId = $this->initialize();
        $data = $this->sendRpc('tools/call', ['name' => 'get_project_details', 'arguments' => ['id' => $id]], $sessionId, 2);
        $json = json_encode($data, JSON_THROW_ON_ERROR);

        self::assertStringContainsString('Visible project', $json);
        foreach (['SecretPart', 'SecretBuildPart'] as $name) {
            self::assertSame($canReadParts, str_contains($json, $name), $json);
        }
    }

    /**
     * Regression test for GHSA-xhq2-8m8m-3v4w: The info provider tools must not create new manufacturers, etc. if the
     * user is not allowed to create them.
     */
    #[DataProvider('infoProviderWriteToolProvider')]
    public function testInfoProviderToolsRequireCreatePermissionForNewRelatedEntities(string $tool, bool $isUpdate): void
    {
        $settingsManager = self::getContainer()->get(SettingsManagerInterface::class);
        $settingsManager->get(McpSettings::class)->editingEnabled = true;
        $settingsManager->save(McpSettings::class);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'noread']);
        $permissionManager = self::getContainer()->get(PermissionManager::class);
        foreach (['read', 'edit', 'create'] as $operation) {
            $permissionManager->setPermission($user, 'parts', $operation, true);
        }
        $permissionManager->setPermission($user, 'info_providers', 'create_parts', true);
        //Everything except the manufacturer may be created
        foreach (['footprints', 'attachment_types'] as $permission) {
            $permissionManager->setPermission($user, $permission, 'create', true);
        }
        $em->flush();
        $categoryId = $em->getRepository(Category::class)->findOneBy([])->getID();
        $em->clear();

        $arguments = ['provider_key' => 'test', 'provider_id' => 'element1'];
        $arguments += $isUpdate ? ['part_id' => 1] : ['category_id' => $categoryId];

        $sessionId = $this->initialize();
        $data = $this->sendRpc('tools/call', ['name' => $tool, 'arguments' => $arguments], $sessionId, 2);

        self::assertTrue($data['result']['isError'] ?? false, json_encode($data, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('Manufacturer "Test Manufacturer"', $data['result']['content'][0]['text']);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
        self::assertNull($em->getRepository(Manufacturer::class)->findOneBy(['name' => 'Test Manufacturer']));
        self::assertNull($em->getRepository(Part::class)->findOneBy(['name' => 'Test Element']));
        self::assertNotSame('1234', $em->find(Part::class, 1)->getManufacturerProductNumber());
    }

    public static function infoProviderWriteToolProvider(): iterable
    {
        yield 'create' => ['create_part_from_info_provider', false];
        yield 'update' => ['update_part_from_info_provider', true];
    }

    public static function projectDetailsProvider(): iterable
    {
        yield 'without parts.read' => [false];
        yield 'with parts.read' => [true];
    }
}
