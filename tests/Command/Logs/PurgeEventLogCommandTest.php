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

namespace App\Tests\Command\Logs;

use App\Entity\LogSystem\AbstractLogEntry;
use App\Entity\LogSystem\ElementEditedLogEntry;
use App\Entity\LogSystem\UserLoginLogEntry;
use App\Entity\Parts\Category;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('DB')]
final class PurgeEventLogCommandTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private CommandTester $tester;

    /** @var array<string, int> */
    private array $ids = [];

    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $this->tester = new CommandTester($application->find('partdb:logs:purge'));
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        $category = $this->em->find(Category::class, 1);
        $entries = [];
        foreach (['old' => '-100 days', 'new' => '-80 days'] as $age => $time) {
            $entries["login_$age"] = new UserLoginLogEntry('127.0.0.1');
            $entries["edit_$age"] = new ElementEditedLogEntry($category);
            foreach (['login', 'edit'] as $type) {
                $this->em->persist($entries["{$type}_$age"]->setTimestamp(new \DateTimeImmutable($time)));
            }
        }
        $this->em->flush();
        $this->ids = array_map(static fn(AbstractLogEntry $entry): int => $entry->getID(), $entries);
        $this->em->clear();
    }

    /**
     * @param  string[]  $expected The entries that must still exist
     */
    private function assertRemaining(array $expected): void
    {
        $remaining = array_filter($this->ids, fn(int $id): bool => $this->em->find(AbstractLogEntry::class, $id) !== null);
        self::assertEqualsCanonicalizing($expected, array_keys($remaining));
    }

    public static function purgeProvider(): \Iterator
    {
        yield 'only logins by default' => [[], ['login_new', 'edit_old', 'edit_new']];
        yield 'selected type' => [['--type' => ['element_edited']], ['login_old', 'login_new', 'edit_new']];
        yield 'all types' => [['--all' => true], ['login_new', 'edit_new']];
        yield 'dry run' => [['--all' => true, '--dry-run' => true], ['login_old', 'login_new', 'edit_old', 'edit_new']];
    }

    /**
     * @param array<string, mixed> $options
     * @param string[] $remaining
     */
    #[DataProvider('purgeProvider')]
    public function testPurge(array $options, array $remaining): void
    {
        self::assertSame(Command::SUCCESS, $this->tester->execute(['--older-than' => '90 days', ...$options], ['interactive' => false]));
        $this->assertRemaining($remaining);
    }

    public function testNothingIsDeletedWithoutConfirmation(): void
    {
        $this->tester->setInputs(['no']);
        $this->tester->execute(['--older-than' => '90 days', '--all' => true]);

        self::assertStringContainsString('history of your elements', $this->tester->getDisplay());
        $this->assertRemaining(array_keys($this->ids));
    }

    public static function invalidProvider(): \Iterator
    {
        yield 'no age' => [[]];
        yield 'invalid age' => [['--older-than' => 'abc']];
        yield 'negative age' => [['--older-than' => '-90 days']];
        yield 'no time span' => [['--older-than' => 'yesterday']];
        yield 'zero' => [['--older-than' => '0 days']];
        yield 'unknown type' => [['--older-than' => '90 days', '--type' => ['unknown']]];
        yield 'type and all' => [['--older-than' => '90 days', '--type' => ['user_login'], '--all' => true]];
    }

    /**
     * @param array<string, mixed> $options
     */
    #[DataProvider('invalidProvider')]
    public function testInvalidOptionsAreRejected(array $options): void
    {
        self::assertSame(Command::INVALID, $this->tester->execute($options, ['interactive' => false]));
        $this->assertRemaining(array_keys($this->ids));
    }
}
