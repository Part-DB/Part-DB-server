<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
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

use App\Entity\Attachments\AttachmentType;
use App\Entity\Attachments\GroupAttachment;
use App\Entity\Attachments\UserAttachment;
use App\Entity\Base\AbstractNamedDBElement;
use App\Entity\Parts\Category;
use App\Entity\Parts\Footprint;
use App\Entity\Parts\Manufacturer;
use App\Entity\Parts\Part;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Currency;
use App\Entity\UserSystem\User;
use App\Services\ImportExportSystem\PartKeeprImporter\MySQLDumpXMLConverter;
use App\Services\ImportExportSystem\PartKeeprImporter\PKImportHelper;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportPartKeeprCommandTest extends KernelTestCase
{
    private const FILE = __DIR__.'/../../assets/partkeepr_import_test.xml';
    private const CLASSES = [Category::class, Footprint::class, Manufacturer::class, StorageLocation::class, Supplier::class, Part::class];

    private EntityManagerInterface $em;
    private ?string $reduced_file = null;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);

        if ($this->em->getConnection()->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            //Resetting the auto increment values commits the transaction, so the fixtures would be lost for all other tests
            self::markTestSkipped('The import can not be rolled back on MySQL.');
        }
    }

    public function testElementsCanBeCreatedAfterImport(): void
    {
        $this->import();

        foreach (self::CLASSES as $class) {
            $max_id = (int) $this->em->createQuery("SELECT MAX(e.id) FROM $class e")->getSingleScalarResult();
            $this->assertGreaterThan(0, $max_id, "No $class was imported");

            /** @var AbstractNamedDBElement $element */
            $element = new $class();
            $element->setName('Created after import');
            if ($element instanceof Part) {
                $element->setCategory($this->em->getRepository(Category::class)->findOneBy([]));
            }
            $this->em->persist($element);
            $this->em->flush();

            $this->assertGreaterThan($max_id, $element->getID());
        }
    }

    public function testKeptUsersAndGroupsDoNotReferenceDeletedElements(): void
    {
        $currency = (new Currency())->setName('Preferred')->setIsoCode('ISK');
        $this->em->persist($currency);

        $user = $this->em->getRepository(User::class)->findOneBy(['name' => 'user']);
        $user->setCurrency($currency);
        $group = $user->getGroup();
        $this->assertNotNull($group);

        foreach ([[$user, new UserAttachment()], [$group, new GroupAttachment()]] as [$element, $attachment]) {
            $attachment->setName('Picture');
            $attachment->setAttachmentType($this->em->getRepository(AttachmentType::class)->findOneBy([]));
            $attachment->setURL('https://example.com/picture.png');
            $element->addAttachment($attachment);
            $element->setMasterPictureAttachment($attachment);
        }
        $this->em->flush();

        $this->import();

        $connection = $this->em->getConnection();
        $user_row = $connection->fetchAssociative('SELECT currency_id, id_preview_attachment, group_id FROM users WHERE id = ?', [$user->getID()]);
        $this->assertSame(['currency_id' => null, 'id_preview_attachment' => null, 'group_id' => $group->getID()], $user_row);
        $this->assertNull($connection->fetchOne(
            'SELECT id_preview_attachment FROM '.$connection->quoteSingleIdentifier('groups').' WHERE id = ?', [$group->getID()]
        ));
    }

    public static function invalidFileProvider(): \Generator
    {
        $dump = static fn (string $tables): string => '<?xml version="1.0"?><mysqldump><database name="partkeepr">'.$tables.'</database></mysqldump>';
        $version = static fn (string $version): string => '<table_data name="SchemaVersions"><row><field name="version">'.$version.'</field></row></table_data>';

        yield 'missing file' => [null, 'could not be read'];
        yield 'empty file' => ['', 'not a valid XML file'];
        yield 'no XML' => ['Not XML', 'not a valid XML file'];
        yield 'truncated file' => [substr($dump($version('20170601175559')), 0, -20), 'not a valid XML file'];
        yield 'other XML' => ['<html></html>', 'not a valid MySQL dump'];
        yield 'no version' => [$dump(''), 'Could not find schema version'];
        yield 'empty version table' => [$dump('<table_data name="SchemaVersions"></table_data>'), 'Could not find schema version'];
        yield 'unsupported version' => [$dump($version('20150101000000')), 'Version: 20150101000000'];
        yield 'missing tables' => [$dump($version('20170601175559')), 'tables are missing'];
    }

    #[DataProvider('invalidFileProvider')]
    public function testNothingIsDeletedIfFileCanNotBeImported(?string $content, string $expected_error): void
    {
        $file = tempnam(sys_get_temp_dir(), 'partkeepr');
        try {
            if ($content === null) {
                unlink($file);
            } else {
                file_put_contents($file, $content);
            }

            $parts = $this->em->getRepository(Part::class)->count();
            $this->assertGreaterThan(0, $parts);

            $tester = new CommandTester((new Application(self::$kernel))->find('partdb:migrations:import-partkeepr'));
            $tester->setInputs(['DELETE ALL DATA']);
            $tester->execute(['file' => $file]);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        //The output is wrapped
        $this->assertStringContainsString($expected_error, preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->assertSame($parts, $this->em->getRepository(Part::class)->count());
    }

    /**
     * The import must be refused if one of the tables it needs is missing, instead of failing after everything was deleted.
     */
    public function testAllTablesNeededByTheImportAreChecked(): void
    {
        $data = (new MySQLDumpXMLConverter())->convertMySQLDumpXMLDataToArrayStructure(file_get_contents(self::FILE));
        $helper = self::getContainer()->get(PKImportHelper::class);

        $this->assertSame([], $helper->getMissingTables($data, true, true));

        $needed = $helper->getMissingTables([], true, true);
        $this->import($this->createReducedFile($needed));
        $this->assertGreaterThan(0, $this->em->getRepository(Part::class)->count());
    }

    /**
     * Creates a copy of the test file which only contains the given tables
     */
    private function createReducedFile(array $tables): string
    {
        $dom = new \DOMDocument();
        $dom->load(self::FILE);
        foreach (iterator_to_array($dom->getElementsByTagName('table_data')) as $table) {
            if (!in_array(strtolower($table->getAttribute('name')), [...$tables, 'schemaversions'], true)) {
                $table->parentNode->removeChild($table);
            }
        }
        $this->reduced_file = tempnam(sys_get_temp_dir(), 'partkeepr');
        $dom->save($this->reduced_file);

        return $this->reduced_file;
    }

    protected function tearDown(): void
    {
        if ($this->reduced_file !== null) {
            unlink($this->reduced_file);
        }
        parent::tearDown();
    }

    private function import(string $file = self::FILE): void
    {
        //The import changes how IDs are generated for the rest of the process, which would also affect the other tests
        $generators = [];
        foreach ($this->em->getMetadataFactory()->getAllMetadata() as $metadata) {
            $generators[] = [$metadata, $metadata->generatorType, $metadata->idGenerator];
        }

        try {
            $tester = new CommandTester((new Application(self::$kernel))->find('partdb:migrations:import-partkeepr'));
            $tester->setInputs(['DELETE ALL DATA']);
            $tester->execute(['file' => $file, '--import-users' => true]);
            $tester->assertCommandIsSuccessful();
        } finally {
            foreach ($generators as [$metadata, $type, $generator]) {
                $metadata->setIdGeneratorType($type);
                $metadata->setIdGenerator($generator);
            }
        }
        $this->em->clear();
    }
}
