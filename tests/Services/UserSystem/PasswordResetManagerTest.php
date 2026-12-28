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
}
