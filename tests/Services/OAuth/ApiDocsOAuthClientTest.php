<?php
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

declare(strict_types=1);


namespace App\Tests\Services\OAuth;

use App\Services\OAuth\ApiDocsOAuthClient;
use App\Services\OAuth\OAuthRedirectUriValidator;
use League\Bundle\OAuth2ServerBundle\Manager\ClientManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\SecurityBundle\Security;

final class ApiDocsOAuthClientTest extends KernelTestCase
{
    private const URI = 'https://partdb.example.com/';

    private ClientManagerInterface $clientManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clientManager = self::getContainer()->get(ClientManagerInterface::class);
    }

    private function getService(string $defaultUri = self::URI, bool $enabled = true, bool $granted = true): ApiDocsOAuthClient
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn($granted);

        return new ApiDocsOAuthClient($this->clientManager, new OAuthRedirectUriValidator(), $security, $enabled, $defaultUri);
    }

    private function getIdentifier(string $defaultUri = self::URI, ?string $requestUri = null, bool $enabled = true, bool $granted = true): ?string
    {
        return $this->getService($defaultUri, $enabled, $granted)
            ->getIdentifier(($requestUri ?? $defaultUri).ApiDocsOAuthClient::REDIRECT_PATH);
    }

    public function testClientIsCreatedOnFirstUse(): void
    {
        self::assertNull($this->clientManager->find(ApiDocsOAuthClient::IDENTIFIER));

        self::assertSame(ApiDocsOAuthClient::IDENTIFIER, $this->getIdentifier());
        self::assertSame(ApiDocsOAuthClient::IDENTIFIER, $this->getIdentifier());

        $client = $this->clientManager->find(ApiDocsOAuthClient::IDENTIFIER);
        self::assertNotNull($client);
        self::assertFalse($client->isConfidential());
        self::assertSame([self::URI.ApiDocsOAuthClient::REDIRECT_PATH], array_map(strval(...), $client->getRedirectUris()));
        self::assertSame(['read_only', 'edit'], array_map(strval(...), $client->getScopes()));
    }

    public function testClientIsOnlyOfferedIfTheLoginCanWork(): void
    {
        self::assertNull($this->getIdentifier(enabled: false));
        self::assertNull($this->getIdentifier(granted: false));
        //The Host header can be forged, so it must not be used as redirect URI
        self::assertNull($this->getIdentifier(requestUri: 'https://attacker.example.com/'));
        //Not allowed for any client
        self::assertNull($this->getIdentifier('http://partdb.example.com/'));

        self::assertNull($this->clientManager->find(ApiDocsOAuthClient::IDENTIFIER));
    }

    public function testReasonsForUnavailability(): void
    {
        $path = ApiDocsOAuthClient::REDIRECT_PATH;

        self::assertNull($this->getService()->getRequiredBaseUri(self::URI.$path));
        self::assertSame(self::URI, $this->getService()->getRequiredBaseUri('https://other.example.com/'.$path));
        //Another address would not help
        self::assertNull($this->getService(enabled: false)->getRequiredBaseUri('https://other.example.com/'.$path));
        self::assertNull($this->getService(granted: false)->getRequiredBaseUri('https://other.example.com/'.$path));

        self::assertFalse($this->getService()->isDefaultUriInsecure());
        self::assertTrue($this->getService('http://partdb.example.com/')->isDefaultUriInsecure());
        self::assertFalse($this->getService('http://partdb.example.com/', enabled: false)->isDefaultUriInsecure());
        self::assertFalse($this->getService('http://partdb.example.com/', granted: false)->isDefaultUriInsecure());
    }

    public function testRedirectUriFollowsTheDefaultUri(): void
    {
        $this->getIdentifier();
        $this->getIdentifier('https://new.example.com/partdb/');

        self::assertSame(['https://new.example.com/partdb/'.ApiDocsOAuthClient::REDIRECT_PATH],
            array_map(strval(...), $this->clientManager->find(ApiDocsOAuthClient::IDENTIFIER)?->getRedirectUris() ?? []));
    }

    public function testDeactivatedClientStaysDeactivated(): void
    {
        $this->getIdentifier();
        $client = $this->clientManager->find(ApiDocsOAuthClient::IDENTIFIER);
        self::assertNotNull($client);
        $client->setActive(false);
        $this->clientManager->save($client);

        self::assertNull($this->getIdentifier());
        self::assertFalse($this->clientManager->find(ApiDocsOAuthClient::IDENTIFIER)?->isActive());
    }

    public function testNoAddressHintForDeactivatedClient(): void
    {
        $this->getIdentifier();
        $client = $this->clientManager->find(ApiDocsOAuthClient::IDENTIFIER);
        self::assertNotNull($client);
        $client->setActive(false);
        $this->clientManager->save($client);

        self::assertNull($this->getService()->getRequiredBaseUri('https://other.example.com/'.ApiDocsOAuthClient::REDIRECT_PATH));
    }
}
