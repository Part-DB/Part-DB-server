<?php
/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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


namespace App\Tests\API;

use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class APIDocsAvailabilityTest extends WebTestCase
{
    #[DataProvider('urlProvider')]
    public function testDocAvailabilityForLoggedInUser(string $url): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $user = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $client->loginUser($user);

        $client->request('GET',$url);
        self::assertResponseIsSuccessful();
    }

    public function testDocForbidden(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $user = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)->findOneBy(['name' => 'noread']);
        $client->loginUser($user);

        $client->request('GET','/api/docs.json');
        self::assertResponseStatusCodeSame(403);
    }

    public static function urlProvider(): \Iterator
    {
        yield ['/api'];
        yield ['/api/docs.html'];
        yield ['/api/docs.json'];
        yield ['/api/docs.jsonld'];
    }

    /**
     * @return array{array<string, mixed>, bool, string|null} The OpenAPI documentation contained in the page, if the login is
     *                                                         configured, and the hint why it is not available
     */
    private function getInteractiveDocumentation(string $host): array
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser(static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $crawler = $client->request('GET', '/api/docs', server: ['HTTP_ACCEPT' => 'text/html', 'HTTP_HOST' => $host, 'HTTPS' => 'on']);
        self::assertResponseIsSuccessful();

        return [
            json_decode($crawler->filter('#swagger-data')->text(), true, flags: JSON_THROW_ON_ERROR)['spec'],
            str_contains((string) $client->getResponse()->getContent(), 'clientId: "partdb-api-docs"'),
            $crawler->filter('#oauth-unavailable-hint')->count() > 0 ? $crawler->filter('#oauth-unavailable-hint')->text() : null,
        ];
    }

    public function testOAuthLoginOfInteractiveDocumentation(): void
    {
        //The host of the DEFAULT_URI
        [$spec, $configured, $hint] = $this->getInteractiveDocumentation('partdb.changeme.invalid');
        self::assertTrue($configured);
        self::assertNull($hint);
        self::assertSame(['access_token', 'oauth2'], array_keys($spec['components']['securitySchemes']));
        self::assertSame([['access_token' => []], ['oauth2' => []]], $spec['security']);

        //The login would not work with other hosts
        [$spec, $configured, $hint] = $this->getInteractiveDocumentation('other.invalid');
        self::assertFalse($configured);
        self::assertStringContainsString('https://partdb.changeme.invalid/', (string) $hint);
        self::assertSame(['access_token'], array_keys($spec['components']['securitySchemes']));
        self::assertSame([['access_token' => []]], $spec['security']);
    }

    public function testOAuthIsNotDocumentedIfTheServerIsDisabled(): void
    {
        $previous = [$_SERVER['OAUTH_SERVER_ENABLED'] ?? null, $_ENV['OAUTH_SERVER_ENABLED'] ?? null];
        $_SERVER['OAUTH_SERVER_ENABLED'] = $_ENV['OAUTH_SERVER_ENABLED'] = '0';

        try {
            [$spec, $configured, $hint] = $this->getInteractiveDocumentation('partdb.changeme.invalid');
            self::assertFalse($configured);
            self::assertNull($hint);
            self::assertSame(['access_token'], array_keys($spec['components']['securitySchemes']));
            self::assertSame([['access_token' => []]], $spec['security']);
        } finally {
            [$_SERVER['OAUTH_SERVER_ENABLED'], $_ENV['OAUTH_SERVER_ENABLED']] = $previous;
        }
    }

    public function testAssociationsInPartsAreDocumentedInShortForm(): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $client->loginUser(static::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'admin']));
        $client->request('GET', '/api/docs.json');
        $schemas = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['components']['schemas'];

        $ref = $schemas['Part-Standalone-Read']['properties']['associated_parts_as_owner']['items']['$ref'];
        $association = $schemas[substr($ref, strlen('#/components/schemas/'))];
        foreach (['owner', 'other'] as $side) {
            self::assertSame(['id', 'name'], array_keys($association['properties'][$side]['properties']));
            self::assertNotContains($side, $association['required'] ?? []);
        }
    }

    /**
     * The schemas of resources embedded in other resources (e.g. parameters in parts) must not overwrite the schemas
     * of the resources' own endpoints, which contain additional fields like the owning element.
     */
    #[DataProvider('standaloneSchemaProvider')]
    public function testStandaloneSchemasAreNotOverwritten(string $path, string $method, string $property): void
    {
        self::ensureKernelShutdown();
        $client = static::createClient();
        $user = static::getContainer()->get(EntityManagerInterface::class)
            ->getRepository(User::class)->findOneBy(['name' => 'admin']);
        $client->loginUser($user);

        $client->request('GET', '/api/docs.json');
        self::assertResponseIsSuccessful();
        $docs = json_decode($client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $operation = $docs['paths'][$path][$method];
        $content = $method === 'post' ? $operation['requestBody']['content'] : $operation['responses']['200']['content'];
        $ref = $content['application/json']['schema']['$ref'];
        $schemaName = substr($ref, strlen('#/components/schemas/'));

        self::assertArrayHasKey($property, $docs['components']['schemas'][$schemaName]['properties'],
            sprintf('Schema "%s" of %s %s misses the property "%s"', $schemaName, strtoupper($method), $path, $property));
    }

    public static function standaloneSchemaProvider(): \Iterator
    {
        yield ['/api/parameters', 'post', 'element'];
        yield ['/api/parameters/{id}', 'get', 'element'];
        yield ['/api/parameters/{id}', 'get', 'value_typical'];
        yield ['/api/part_lots/{id}', 'get', 'part'];
        yield ['/api/orderdetails/{id}', 'get', 'part'];
        yield ['/api/part_associations/{id}', 'get', 'owner'];
    }
}
