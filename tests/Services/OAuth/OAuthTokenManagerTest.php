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

namespace App\Tests\Services\OAuth;

use App\Entity\OAuthToken;
use App\Services\OAuth\OAuthTokenManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2Client;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OAuthTokenManagerTest extends TestCase
{
    public static function refreshResponseProvider(): \Generator
    {
        //The provider is allowed to not issue a new refresh token (see RFC 6749, section 6)
        yield 'without refresh token' => [['access_token' => 'new', 'expires_in' => 3600], 'old_refresh'];
        yield 'with refresh token' => [['access_token' => 'new', 'expires_in' => 3600, 'refresh_token' => 'new_refresh'], 'new_refresh'];
    }

    #[DataProvider('refreshResponseProvider')]
    public function testRefreshToken(array $response, string $expected): void
    {
        $token = new OAuthToken('test', 'old_refresh', 'old', new \DateTimeImmutable('-1 hour'));

        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($token);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $client = $this->createMock(OAuth2Client::class);
        $client->expects($this->once())->method('refreshAccessToken')->with('old_refresh')->willReturn(new AccessToken($response));
        $registry = $this->createStub(ClientRegistry::class);
        $registry->method('getClient')->willReturn($client);

        $this->assertSame('new', (new OAuthTokenManager($registry, $em))->getAlwaysValidTokenString('test'));
        $this->assertFalse($token->isClientCredentialsGrant());
        $this->assertSame($expected, $token->getRefreshToken());
    }
}
