<?php

declare(strict_types=1);

namespace App\Tests\Command\User;

use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SetPasswordCommandTest extends KernelTestCase
{
    public static function flagProvider(): iterable
    {
        yield 'unchanged when set' => [true, [], true];
        yield 'unchanged when unset' => [false, [], false];
        yield 'enabled' => [false, ['--need-pw-change' => true], true];
        yield 'disabled' => [true, ['--no-need-pw-change' => true], false];
    }

    #[DataProvider('flagProvider')]
    public function testNeedPwChangeOption(bool $before, array $options, bool $expected): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->setNeedPwChange($before);
        $em->flush();

        $tester = new CommandTester((new Application(self::$kernel))->find('partdb:user:set-password'));
        $tester->setInputs(['yes', 'newpassword123', 'newpassword123']);
        $tester->execute(['user' => 'user'] + $options);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($expected, $user->isNeedPwChange());
    }

    public function testNonInteractive(): void
    {
        self::bootKernel();
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['name' => 'user']);
        $tester = new CommandTester((new Application(self::$kernel))->find('partdb:user:set-password'));
        $tester->execute(['user' => 'user', '--password' => 'scripted123'], ['interactive' => false]);

        $this->assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'scripted123'));
    }

    public function testNonInteractiveWithoutPasswordFails(): void
    {
        self::bootKernel();
        $tester = new CommandTester((new Application(self::$kernel))->find('partdb:user:set-password'));
        $tester->execute(['user' => 'user'], ['interactive' => false]);

        $this->assertSame(1, $tester->getStatusCode());
        $this->assertStringContainsString('--password', $tester->getDisplay());
    }
}
