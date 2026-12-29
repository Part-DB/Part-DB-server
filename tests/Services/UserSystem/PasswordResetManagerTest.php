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

namespace App\Tests\Services\UserSystem;

use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Entity\UserSystem\User;
use App\Services\UserSystem\PasswordResetManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;

final class PasswordResetManagerTest extends KernelTestCase
{
    /**
     * An error would only be shown for existing users, so it would reveal which users exist.
     */
    public function testMailErrorIsNotShownAndTokenIsSavedBefore(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->setEmail('user@invalid.invalid');
        $em->flush();

        $savedToken = null;
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects($this->once())->method('send')->willReturnCallback(function () use ($em, $user, &$savedToken): void {
            $savedToken = $em->createQuery('SELECT u.pw_reset_token FROM '.User::class.' u WHERE u.id = :id')
                ->setParameter('id', $user->getID())->getSingleScalarResult();
            throw new TransportException('Connection refused');
        });
        self::getContainer()->set(MailerInterface::class, $mailer);

        self::getContainer()->get(PasswordResetManager::class)->request('user');

        $this->assertNotNull($savedToken);
    }

    public static function usersWithoutPasswordProvider(): \Iterator
    {
        yield 'SAML user' => [true, false];
        yield 'disabled user' => [false, true];
    }

    #[DataProvider('usersWithoutPasswordProvider')]
    public function testUsersWhoCanNotUseAPassword(bool $saml, bool $disabled): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $manager = self::getContainer()->get(PasswordResetManager::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->setSamlUser($saml)->setDisabled($disabled);
        $em->flush();

        $manager->request('user');
        $this->assertNull($user->getPwResetToken());
        $this->assertCount(0, self::getMailerMessages());

        //The user was changed after the mail was sent
        $this->setToken($user);
        $this->assertFalse($manager->setNewPassword('user', 'token', 'new password'));
    }

    public function testPasswordDoesNotHaveToBeChangedAgain(): void
    {
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->setNeedPwChange(true);
        $this->setToken($user);

        $this->assertTrue(self::getContainer()->get(PasswordResetManager::class)->setNewPassword('user', 'token', 'new password'));
        $this->assertFalse($user->isNeedPwChange());
    }

    private function setToken(User $user): void
    {
        $hasher = self::getContainer()->get(PasswordHasherFactoryInterface::class)->getPasswordHasher(User::class);
        $user->setPwResetToken($hasher->hash('token'))->setPwResetExpires(new \DateTimeImmutable('+1 hour'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }
}
