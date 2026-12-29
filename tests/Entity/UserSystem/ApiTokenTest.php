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

namespace App\Tests\Entity\UserSystem;

use App\DataFixtures\APITokenFixtures;
use App\Entity\UserSystem\ApiToken;
use App\Entity\UserSystem\ApiTokenType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ApiTokenTest extends KernelTestCase
{
    public function testNewToken(): void
    {
        $token = new ApiToken();

        $this->assertMatchesRegularExpression('/^tcp_[0-9a-f]{64}$/', (string) $token->getPlainToken());
        $this->assertSame(ApiTokenType::PERSONAL_ACCESS_TOKEN, $token->getTokenType());
        $this->assertSame(substr((string) $token->getPlainToken(), -4), $token->getLastTokenChars());
    }

    public function testStoredTokenContainsOnlyTheHash(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $repo = $em->getRepository(ApiToken::class);

        $token = $repo->findByPlainToken(APITokenFixtures::TOKEN_READONLY);
        $this->assertInstanceOf(ApiToken::class, $token);
        $this->assertNull($token->getPlainToken());
        $this->assertSame(ApiTokenType::PERSONAL_ACCESS_TOKEN, $token->getTokenType());
        $this->assertSame('only', $token->getLastTokenChars());

        $row = $em->getConnection()->fetchAssociative('SELECT * FROM api_tokens WHERE id = ?', [$token->getId()]);
        $this->assertNotContains(APITokenFixtures::TOKEN_READONLY, $row);
        $this->assertSame(hash('sha256', APITokenFixtures::TOKEN_READONLY), $row['token_hash']);

        //The hash itself is not a valid token
        $this->assertNull($repo->findByPlainToken($row['token_hash']));
    }
}
