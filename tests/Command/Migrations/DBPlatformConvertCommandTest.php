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

namespace App\Tests\Command\Migrations;

use App\Entity\Parts\Part;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

#[Group('DB')]
final class DBPlatformConvertCommandTest extends KernelTestCase
{
    private string $source;
    private string $target;
    private string $old_database_url;

    /**
     * The conversion is done between two copies of the test database. It can not be tested inside the transaction, which
     * is used to isolate the tests, as SQLite can not disable the foreign key checks for the purge there.
     */
    protected function setUp(): void
    {
        self::bootKernel();
        $connection = $this->em()->getConnection();
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->markTestSkipped('The databases are copies of the test database file, which only exists for SQLite.');
        }
        $database = $connection->getParams()['path'];
        self::ensureKernelShutdown();

        $this->source = tempnam(sys_get_temp_dir(), 'partdb_convert_');
        $this->target = tempnam(sys_get_temp_dir(), 'partdb_convert_');
        copy($database, $this->source);
        copy($database, $this->target);
        $this->source()->exec("UPDATE parts SET last_modified = '2020-01-02 03:04:05'");

        StaticDriver::setKeepStaticConnections(false);
        $this->old_database_url = $_ENV['DATABASE_URL'];
        $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = 'sqlite:///'.$this->target;
        self::bootKernel();
    }

    protected function tearDown(): void
    {
        if (isset($this->old_database_url)) {
            //The command changes the metadata of the entities, and the cache is shared between all tests
            $this->em()->getConfiguration()->getMetadataCache()?->clear();
            $this->em()->getConnection()->close();

            $_ENV['DATABASE_URL'] = $_SERVER['DATABASE_URL'] = $this->old_database_url;
            StaticDriver::setKeepStaticConnections(true);
            unlink($this->source);
            unlink($this->target);
        }

        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function source(): \PDO
    {
        return new \PDO('sqlite:'.$this->source);
    }

    private function convert(): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel))->find('partdb:migrations:convert-db-platform'));
        $tester->setInputs(['yes', 'DELETE ALL DATA']);
        $tester->execute(['url' => 'sqlite:///'.$this->source]);

        return $tester;
    }

    public function testAllDataIsConverted(): void
    {
        $this->convert()->assertCommandIsSuccessful();

        $target = $this->em()->getConnection();
        foreach (['parts', 'parts_tags', 'part_lots', 'orderdetails', 'categories', 'tags', 'attachments', 'users', 'log'] as $table) {
            $expected = (int) $this->source()->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
            $this->assertSame($expected, (int) $target->fetchOne('SELECT COUNT(*) FROM '.$table), $table);
        }
        $this->assertGreaterThan(1, (int) $target->fetchOne('SELECT COUNT(*) FROM parts'));

        $this->em()->clear();
        foreach ($this->em()->getRepository(Part::class)->findAll() as $part) {
            $this->assertSame('2020-01-02', $part->getLastModified()->format('Y-m-d'));
        }
    }

    public function testMissingRowsAreReported(): void
    {
        //The part of this lot does not exist, so it can not be converted
        $this->source()->exec('UPDATE part_lots SET id_part = 99999 WHERE id = (SELECT MIN(id) FROM part_lots)');

        $tester = $this->convert();
        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('part_lots', $tester->getDisplay());
        $this->assertStringNotContainsString('completed successfully', $tester->getDisplay());
    }
}
