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

namespace App\Tests\Services\LogSystem;

use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\AccessMethod;
use App\Entity\LogSystem\LogLevel;
use App\Entity\LogSystem\UserLoginLogEntry;
use App\Entity\LogSystem\UserLogoutLogEntry;
use App\Entity\UserSystem\User;
use App\Services\LogSystem\EventLogger;
use App\Services\LogSystem\RequestContextHelper;
use App\Services\Misc\ConsoleInfoHelper;
use App\Services\UserSystem\CurrentUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Uuid;

final class EventLoggerTest extends WebTestCase
{
    /**
     * @var EventLogger
     */
    protected $service;

    protected function setUp(): void
    {
        //Get a service instance.
        self::bootKernel();
        $this->service = self::getContainer()->get(EventLogger::class);
    }

    public function testShouldBeAdded(): void
    {
        $event1 = new UserLoginLogEntry('127.0.0.1');
        $event2 = new UserLogoutLogEntry('127.0.0.1');
        $event2->setLevel(LogLevel::CRITICAL);

        //Test without restrictions
        $this->assertTrue($this->service->shouldBeAdded($event1, LogLevel::DEBUG, [], []));

        //Test minimum log level
        $this->assertFalse($this->service->shouldBeAdded($event1, LogLevel::CRITICAL, [], []));
        $this->assertTrue($this->service->shouldBeAdded($event2, LogLevel::CRITICAL, [], []));

        //Test blacklist
        $this->assertFalse($this->service->shouldBeAdded($event1, LogLevel::DEBUG, [UserLoginLogEntry::class], []));
        $this->assertTrue($this->service->shouldBeAdded($event2, LogLevel::DEBUG, [UserLoginLogEntry::class], []));

        //Test whitelist
        $this->assertFalse($this->service->shouldBeAdded($event1, LogLevel::DEBUG, [], [UserLogoutLogEntry::class]));
        $this->assertTrue($this->service->shouldBeAdded($event2, LogLevel::DEBUG, [], [UserLogoutLogEntry::class]));
    }

    public function testLogSetsAccessMethodAndRequestId(): void
    {
        //PHPUnit itself always runs as CLI (PHP_SAPI === 'cli'), so the real ConsoleInfoHelper/RequestContextHelper
        //genuinely detect a CLI context here. The WEB/API/MCP branches are covered by RequestContextHelperTest instead.
        $event = new UserLoginLogEntry('127.0.0.1');
        $this->assertNull($event->getAccessMethod());
        $this->assertNull($event->getRequestId());

        $this->service->log($event);

        $this->assertSame(AccessMethod::CLI, $event->getAccessMethod());
        $this->assertInstanceOf(Uuid::class, $event->getRequestId());

        //A second log entry logged in the same process must share the same request ID
        $event2 = new UserLogoutLogEntry('127.0.0.1');
        $this->service->log($event2);
        $this->assertTrue($event->getRequestId()->equals($event2->getRequestId()));
    }

    /**
     * Creates a logger, which behaves like in a web request, as CLI log entries are never associated with a user.
     */
    private function createWebLogger(?UserInterface $loggedIn, ?User $anonymous): EventLogger
    {
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($loggedIn);
        $security->method('getToken')->willReturn($loggedIn === null ? null : new UsernamePasswordToken($loggedIn, 'main'));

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

        $consoleInfoHelper = $this->createStub(ConsoleInfoHelper::class);
        $consoleInfoHelper->method('isCLI')->willReturn(false);

        return new EventLogger($entityManager, $security, $consoleInfoHelper,
            self::getContainer()->get(RequestContextHelper::class), new CurrentUserProvider($security, $entityManager));
    }

    public function testLogUsesLoggedInUser(): void
    {
        $user = new User();
        $event = new UserLoginLogEntry('127.0.0.1');
        $this->assertTrue($this->createWebLogger($user, new User())->log($event));
        $this->assertSame($user, $event->getUser());
    }

    public function testLogUsesAnonymousUserIfNotLoggedIn(): void
    {
        $anonymous = new User();
        $event = new UserLoginLogEntry('127.0.0.1');
        $this->assertTrue($this->createWebLogger(null, $anonymous)->log($event));
        $this->assertSame($anonymous, $event->getUser());
    }

    public function testLogIsSkippedIfAnonymousUserIsMissing(): void
    {
        $this->assertFalse($this->createWebLogger(null, null)->log(new UserLoginLogEntry('127.0.0.1')));
    }

    public function testForeignUserTypeIsLoggedWithoutUser(): void
    {
        $event = new UserLoginLogEntry('127.0.0.1');
        $this->assertTrue($this->createWebLogger(new InMemoryUser('foreign', null), new User())->log($event));
        $this->assertNull($event->getUser());
    }

    public function testExplicitUserIsKept(): void
    {
        $user = new User();
        $event = new UserLoginLogEntry('127.0.0.1');
        $event->setUser($user);
        $this->assertTrue($this->createWebLogger(new User(), new User())->log($event));
        $this->assertSame($user, $event->getUser());
    }
}
