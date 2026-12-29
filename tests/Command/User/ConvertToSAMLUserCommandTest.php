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

namespace App\Tests\Command\User;

use App\Entity\UserSystem\User;
use App\Security\SamlUserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ConvertToSAMLUserCommandTest extends KernelTestCase
{
    /**
     * @param list<string> $answers
     */
    private function convert(array $answers): User
    {
        $command = (new Application(self::bootKernel()))->find('partdb:users:convert-to-saml-user');
        $tester = new CommandTester($command);
        $tester->setInputs($answers);
        $tester->execute(['user' => 'user']);
        $tester->assertCommandIsSuccessful();

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->clear();

        return $em->getRepository(User::class)->findOneBy(['name' => 'user']);
    }

    public function testNothingIsChangedIfNotConfirmed(): void
    {
        //SAML is not configured in the test environment, so there are two questions
        foreach ([['no'], ['yes', 'no']] as $answers) {
            $user = $this->convert($answers);
            $this->assertFalse($user->isSamlUser());
            $this->assertNotSame(SamlUserFactory::SAML_PASSWORD_PLACEHOLDER, $user->getPassword());
        }
    }

    public function testConvert(): void
    {
        $user = $this->convert(['yes', 'yes']);
        $this->assertTrue($user->isSamlUser());
        $this->assertSame(SamlUserFactory::SAML_PASSWORD_PLACEHOLDER, $user->getPassword());
    }

    public function testPasswordChangeIsNotNeededAfterwards(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->getRepository(User::class)->findOneBy(['name' => 'user'])->setNeedPwChange(true);
        $em->flush();
        self::ensureKernelShutdown();

        $this->assertFalse($this->convert(['yes', 'yes'])->isNeedPwChange());
    }

    public function testPasswordOfLocalUserIsNotRemoved(): void
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('partdb:users:convert-to-saml-user'));
        $tester->setInputs(['yes', 'yes']);

        $this->assertSame(1, $tester->execute(['user' => 'user', '--to-local' => true]));
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'user']);
        $this->assertNotSame(SamlUserFactory::SAML_PASSWORD_PLACEHOLDER, $user->getPassword());
    }
}
