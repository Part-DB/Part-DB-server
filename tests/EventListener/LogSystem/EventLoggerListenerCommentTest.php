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

namespace App\Tests\EventListener\LogSystem;

use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\ElementCreatedLogEntry;
use App\Entity\LogSystem\ElementDeletedLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\LogTargetType;
use App\Entity\Parts\Category;
use App\Entity\Parts\Part;
use App\Entity\UserSystem\User;
use App\EventSubscriber\UserSystem\UpgradePermissionsSchemaSubscriber;
use App\Services\LogSystem\EventCommentHelper;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The comment of the user must be saved for all changes of a request.
 */
#[Group("DB")]
final class EventLoggerListenerCommentTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private EventCommentHelper $commentHelper;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->commentHelper = self::getContainer()->get(EventCommentHelper::class);
    }

    /**
     * @param  class-string<AbstractLogEntry>  $type
     */
    private function getComment(string $type, LogTargetType $target, int $id): ?string
    {
        $log = $this->em->getRepository($type)->findOneBy(['target_type' => $target, 'target_id' => $id], ['id' => 'DESC']);
        self::assertNotNull($log);

        return $log->getComment();
    }

    public function testCommentIsUsedForAllSteps(): void
    {
        $this->commentHelper->setMessage('Comment');
        $part = (new Part())->setName('Part')->setCategory($this->em->find(Category::class, 1))->setTags('comment-test-tag');
        $this->em->persist($part);
        $this->em->flush();
        $tag = $part->getTagEntities()->first()->getID();
        self::assertSame('Comment', $this->getComment(ElementCreatedLogEntry::class, LogTargetType::PART, $part->getID()));

        //The unused tag is deleted automatically in another step
        $part->setTags('');
        $this->em->flush();
        self::assertSame('Comment', $this->getComment(ElementEditedLogEntry::class, LogTargetType::PART, $part->getID()));
        self::assertSame('Comment', $this->getComment(ElementDeletedLogEntry::class, LogTargetType::TAG, $tag));

        //The services are reset between two requests
        $this->commentHelper->reset();
        $part->setName('Next request');
        $this->em->flush();
        self::assertNotSame('Comment', $this->getComment(ElementEditedLogEntry::class, LogTargetType::PART, $part->getID()));
    }

    public function testCommentOfPermissionUpdateIsNotUsedForOtherChanges(): void
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->getPermissions()->setSchemaVersion(1);
        $this->em->flush();
        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));
        $request = Request::create('/en/', 'POST');
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->commentHelper->setMessage('Comment');

        self::getContainer()->get(UpgradePermissionsSchemaSubscriber::class)
            ->onRequest(new RequestEvent(self::$kernel, $request, HttpKernelInterface::MAIN_REQUEST));

        self::assertSame('Automatic permission schema update', $this->getComment(ElementEditedLogEntry::class, LogTargetType::USER, $user->getID()));
        self::assertSame('Comment', $this->commentHelper->getMessage());
    }
}
