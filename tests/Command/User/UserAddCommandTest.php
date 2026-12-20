<?php

declare(strict_types=1);

namespace App\Tests\Command\User;

use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserAddCommandTest extends KernelTestCase
{
    private CommandTester $commandTester;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->commandTester = new CommandTester((new Application(self::$kernel))->find('partdb:user:add'));
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
    }

    private function findUser(string $name): ?User
    {
        return $this->em->getRepository(User::class)->findOneBy(['name' => $name]);
    }

    public function testNonInteractive(): void
    {
        $this->commandTester->execute([
            'username' => 'cli_new_user', '--password' => 'secret123', '--group' => 'users',
            '--email' => 'cli@invalid.invalid', '--first-name' => 'Cli',
        ], ['interactive' => false]);

        $this->assertSame(0, $this->commandTester->getStatusCode(), $this->commandTester->getDisplay());
        $user = $this->findUser('cli_new_user');
        $this->assertInstanceOf(User::class, $user);
        $this->assertSame('users', $user->getGroup()?->getName());
        $this->assertSame('cli@invalid.invalid', $user->getEmail());
        $this->assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'secret123'));
    }

    public function testNonInteractiveRequiresPassword(): void
    {
        $this->commandTester->execute(['username' => 'cli_nopw'], ['interactive' => false]);
        $this->assertSame(1, $this->commandTester->getStatusCode());
        $this->assertNull($this->findUser('cli_nopw'));
    }

    public function testUnknownGroupFails(): void
    {
        $this->commandTester->execute(['username' => 'cli_nogroup', '--password' => 'x1234567', '--group' => 'doesnotexist'], ['interactive' => false]);
        $this->assertSame(1, $this->commandTester->getStatusCode());
        $this->assertNull($this->findUser('cli_nogroup'));
    }

    public function testDuplicateUsernameFails(): void
    {
        $this->commandTester->execute(['username' => 'admin', '--password' => 'x1234567', '--no-group' => true], ['interactive' => false]);
        $this->assertSame(1, $this->commandTester->getStatusCode());
    }

    public function testInteractive(): void
    {
        $this->commandTester->setInputs(['cli_inter', 'admins', 'pw123456', 'pw123456']);
        $this->commandTester->execute([]);

        $this->assertSame(0, $this->commandTester->getStatusCode(), $this->commandTester->getDisplay());
        $this->assertStringContainsString('admins', $this->commandTester->getDisplay());
        $user = $this->findUser('cli_inter');
        $this->assertInstanceOf(Group::class, $user?->getGroup());
        $this->assertSame('admins', $user->getGroup()->getName());
    }
}
