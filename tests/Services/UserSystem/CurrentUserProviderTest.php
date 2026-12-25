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


namespace App\Tests\Services\UserSystem;

use App\Entity\UserSystem\User;
use App\Services\UserSystem\CurrentUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class CurrentUserProviderTest extends TestCase
{
    private function createProvider(?TokenInterface $token, ?User $anonymous): CurrentUserProvider
    {
        $security = $this->createStub(Security::class);
        $security->method('getToken')->willReturn($token);
        $security->method('getUser')->willReturn($token?->getUser());

        //UserRepository is final and can not be stubbed
        $repository = new class($anonymous) extends EntityRepository {
            public function __construct(private readonly ?User $anonymous)
            {
            }

            public function getAnonymousUser(): ?User
            {
                return $this->anonymous;
            }
        };
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);

        return new CurrentUserProvider($security, $entityManager);
    }

    public function testLoggedInUser(): void
    {
        $user = new User();
        $provider = $this->createProvider(new UsernamePasswordToken($user, 'main'), new User());

        $this->assertSame($user, $provider->getLoggedInUser());
        $this->assertSame($user, $provider->getEffectiveUser());
    }

    public function testNotLoggedIn(): void
    {
        $anonymous = new User();
        $provider = $this->createProvider(null, $anonymous);

        $this->assertNull($provider->getLoggedInUser());
        $this->assertSame($anonymous, $provider->getEffectiveUser());
        $this->assertSame($anonymous, $provider->resolveFromToken(new NullToken()));
    }

    public function testMissingAnonymousUser(): void
    {
        $provider = $this->createProvider(null, null);

        $this->assertNull($provider->getLoggedInUser());
        $this->assertNull($provider->getEffectiveUser());
    }

    public function testForeignUserTypeIsNotTreatedAsAnonymous(): void
    {
        $provider = $this->createProvider(new UsernamePasswordToken(new InMemoryUser('foreign', null), 'main'), new User());

        $this->assertNull($provider->getLoggedInUser());
        $this->assertNull($provider->getEffectiveUser());
    }

    public function testResolveFromTokenIgnoresCurrentUser(): void
    {
        $other = new User();
        $anonymous = new User();
        $provider = $this->createProvider(new UsernamePasswordToken(new User(), 'main'), $anonymous);

        $this->assertSame($other, $provider->resolveFromToken(new UsernamePasswordToken($other, 'main')));
        $this->assertSame($anonymous, $provider->resolveFromToken(new NullToken()));
    }

    public function testDisabledUserIsReturned(): void
    {
        $anonymous = (new User())->setDisabled(true);

        $this->assertSame($anonymous, $this->createProvider(null, $anonymous)->getEffectiveUser());
    }
}
