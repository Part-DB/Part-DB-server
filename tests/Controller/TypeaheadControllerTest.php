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

use App\Entity\Parameters\AbstractParameter;
use App\Entity\Parameters\PartParameter;
use App\Entity\UserSystem\User;
use App\Form\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Form\FormFactoryInterface;

/**
 * Tests the TypeaheadController JSON endpoints that back autocomplete widgets in the UI.
 */
#[Group('DB')]
#[Group('slow')]
final class TypeaheadControllerTest extends WebTestCase
{
    public static function endpointProvider(): \Generator
    {
        yield 'tags search'                => ['/en/typeahead/tags/search/test'];
        yield 'all tags'                   => ['/en/typeahead/tags/all'];
        yield 'parameters part search'     => ['/en/typeahead/parameters/part/search/voltage'];
        yield 'parameters category search' => ['/en/typeahead/parameters/category/search/NPN'];
        yield 'builtin resources'          => ['/en/typeahead/builtInResources/search?query=DIP'];
        yield 'parts search'               => ['/en/typeahead/parts/search/res'];
        yield 'parts search with slash'    => ['/en/typeahead/parts/search/1/4W'];
        yield 'parts search with encoded slash' => ['/en/typeahead/parts/search/1%2F4W'];
        yield 'parameters search with slash' => ['/en/typeahead/parameters/part/search/a/b'];
        yield 'IPN suggestions with invalid description' => ['/en/typeahead/parts/ipn-suggestions?categoryId=1&description=%21'];
    }

    public static function partsReadEndpointProvider(): \Generator
    {
        // These require @parts.read — noread user must be denied
        yield 'tags search'            => ['/en/typeahead/tags/search/test'];
        yield 'all tags'               => ['/en/typeahead/tags/all'];
        yield 'parameters part search' => ['/en/typeahead/parameters/part/search/voltage'];
        yield 'parts search'           => ['/en/typeahead/parts/search/res'];
    }

    private function loginClient(string $username): KernelBrowser
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => $username]);
        if ($user === null) {
            $this->markTestSkipped("Fixture user '$username' not found.");
        }
        $client->loginUser($user);
        return $client;
    }

    // -----------------------------------------------------------------------
    // Response format
    // -----------------------------------------------------------------------

    #[DataProvider('endpointProvider')]
    public function testEndpointReturnsSuccessfulJsonForAdmin(string $url): void
    {
        $client = $this->loginClient('admin');
        $client->request('GET', $url);

        $this->assertResponseIsSuccessful();
        $this->assertJson($client->getResponse()->getContent());
    }

    #[DataProvider('endpointProvider')]
    public function testEndpointReturnsJsonArray(string $url): void
    {
        $client = $this->loginClient('admin');
        $client->request('GET', $url);

        $decoded = json_decode($client->getResponse()->getContent(), true);
        $this->assertIsArray($decoded, "Response from $url should be a JSON array");
    }

    // -----------------------------------------------------------------------
    // Tags search: result structure
    // -----------------------------------------------------------------------

    public function testTagsSearchReturnsNamesAndSelectability(): void
    {
        $client = $this->loginClient('admin');
        $client->request('GET', '/en/typeahead/tags/search/pa');

        $tags = json_decode($client->getResponse()->getContent(), true);
        $this->assertIsArray($tags);
        $this->assertContains(['name' => 'Part2', 'selectable' => true], $tags);
        foreach ($tags as $tag) {
            $this->assertIsString($tag['name']);
            $this->assertIsBool($tag['selectable']);
        }
    }

    public function testAllTagsReturnsAllTagsWithTheirSelectability(): void
    {
        $client = $this->loginClient('admin');
        $client->request('GET', '/en/typeahead/tags/all');

        $tags = json_decode($client->getResponse()->getContent(), true);
        self::assertIsArray($tags);
        self::assertContains(['name' => 'Part2', 'selectable' => true], $tags);
        self::assertContains(['name' => 'test', 'selectable' => true], $tags);
        foreach ($tags as $tag) {
            self::assertIsString($tag['name']);
            self::assertIsBool($tag['selectable']);
        }
    }

    // -----------------------------------------------------------------------
    // Parts search: result structure
    // -----------------------------------------------------------------------

    public function testPartsSearchReturnsArrayWithExpectedKeys(): void
    {
        $client = $this->loginClient('admin');
        $client->request('GET', '/en/typeahead/parts/search/test');

        $parts = json_decode($client->getResponse()->getContent(), true);
        $this->assertIsArray($parts);
        // Each result must have at least id and name
        foreach ($parts as $part) {
            $this->assertArrayHasKey('id', $part);
            $this->assertArrayHasKey('name', $part);
        }
    }

    public function testPartsSearchSortedByTopCategoryReturnsRootCategory(): void
    {
        $client = $this->loginClient('admin');
        $client->request('GET', '/en/typeahead/parts/search/Part?name=1&sort=top_category');

        $parts = json_decode($client->getResponse()->getContent(), true);
        $this->assertNotEmpty($parts);
        // All fixture parts are in the root category "Node 1"
        foreach ($parts as $part) {
            $this->assertSame('Node 1', $part['sort_value']);
        }
    }

    // -----------------------------------------------------------------------
    // Access control
    // -----------------------------------------------------------------------

    #[DataProvider('endpointProvider')]
    public function testUnauthenticatedCanAccessTypeahead(string $url): void
    {
        // Anonymous user (readonly group) has @parts.read, so these endpoints return 200.
        $client = static::createClient();
        $client->request('GET', $url);
        $this->assertResponseIsSuccessful();
    }

    #[DataProvider('partsReadEndpointProvider')]
    public function testNoreadUserIsDenied(string $url): void
    {
        $client = $this->loginClient('noread');
        $client->followRedirects(false);
        $client->request('GET', $url);

        $response = $client->getResponse();
        $this->assertTrue(
            $response->getStatusCode() === 403 || $response->isRedirect(),
            "Expected 403 or redirect for noread user on $url, got " . $response->getStatusCode()
        );
    }

    public function testParameterSuggestionsExistForEveryParameterClass(): void
    {
        $client = $this->loginClient('admin');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $formFactory = static::getContainer()->get(FormFactoryInterface::class);

        $classes = $em->getClassMetadata(AbstractParameter::class)->discriminatorMap;
        $this->assertNotEmpty($classes);
        foreach ($classes as $class) {
            //The form falls back to the part parameters for classes it does not know
            $type = $formFactory->create(ParameterType::class, null, ['data_class' => $class])->createView()->vars['type'];
            if ($class !== PartParameter::class) {
                $this->assertNotSame('part', $type, $class);
            }

            //The typeahead endpoint must search the parameters of the same class
            $client->request('GET', '/en/typeahead/parameters/'.$type.'/search/test');
            $this->assertResponseIsSuccessful($class);
        }
    }

    #[DataProvider('tagsEndpointProvider')]
    public function testTagsAreDeniedWithoutTagsReadPermission(string $url): void
    {
        $client = static::createClient();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $this->assertInstanceOf(User::class, $user);
        //The user can read parts through its group, but is denied to read tags directly
        $user->getPermissions()->setPermissionValue('tags', 'read', false);
        $em->flush();

        $client->loginUser($user);
        $client->request('GET', $url);

        $this->assertResponseStatusCodeSame(403);
    }

    public static function tagsEndpointProvider(): \Generator
    {
        yield 'tags search' => ['/en/typeahead/tags/search/test'];
        yield 'all tags'    => ['/en/typeahead/tags/all'];
    }

    #[DataProvider('endpointProvider')]
    public function testEditorUserCanAccess(string $url): void
    {
        $client = $this->loginClient('user');
        $client->request('GET', $url);

        $this->assertResponseIsSuccessful();
    }
}
