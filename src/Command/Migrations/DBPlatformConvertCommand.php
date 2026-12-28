<?php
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

declare(strict_types=1);


namespace App\Command\Migrations;

use App\Entity\UserSystem\User;
use App\Services\ImportExportSystem\PartKeeprImporter\PKImportHelper;
use Doctrine\Bundle\DoctrineBundle\ConnectionFactory;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\Migrations\Configuration\EntityManager\ExistingEntityManager;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\ORM\Id\AssignedGenerator;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\ManyToManyOwningSideMapping;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand('partdb:migrations:convert-db-platform', 'Convert the database to a different platform')]
class DBPlatformConvertCommand extends Command
{

    public function __construct(
        private readonly EntityManagerInterface $targetEM,
        private readonly PKImportHelper $importHelper,
        private readonly DependencyFactory $dependencyFactory,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $kernelProjectDir,
    )
    {
        parent::__construct();
    }

    public function configure(): void
    {
        $this
            ->setHelp('This command allows you to migrate the database from one database platform to another (e.g. from MySQL to PostgreSQL).')
            ->addArgument('url', InputArgument::REQUIRED, 'The database connection URL of the source database to migrate from');
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $sourceEM = $this->getSourceEm($input->getArgument('url'));

        //Check that both databases are not using the same driver
        if ($sourceEM->getConnection()->getDatabasePlatform()::class === $this->targetEM->getConnection()->getDatabasePlatform()::class) {
            $io->warning('Source and target database are using the same database platform / driver. This command is only intended to migrate between different database platforms (e.g. from MySQL to PostgreSQL).');
            if (!$io->confirm('Do you want to continue anyway?', false)) {
                $io->info('Aborting migration process.');
                return Command::SUCCESS;
            }
        }


        $this->ensureVersionUpToDate($sourceEM);

        $io->note('This command is still in development. If you encounter any problems, please report them to the issue tracker on GitHub.');
        $io->warning(sprintf('This command will delete all existing data in the target database "%s". Make sure that you have no important data in the database before you continue!',
            $this->targetEM->getConnection()->getDatabase() ?? 'unknown'
        ));

        $io->ask('Please type "DELETE ALL DATA" to continue.', '', function ($answer) {
            if (strtoupper($answer) !== 'DELETE ALL DATA') {
                throw new \RuntimeException('You did not type "DELETE ALL DATA"!');
            }
            return $answer;
        });


        // Example migration logic (to be replaced with actual migration code)
        $io->info('Starting database migration...');

        //Disable all event listeners on target EM to avoid unwanted side effects
        $eventManager = $this->targetEM->getEventManager();
        foreach ($eventManager->getAllListeners() as $event => $listeners) {
            foreach ($listeners as $listener) {
                $eventManager->removeEventListener($event, $listener);
            }
        }

        $io->info('Clear target database...');
        $this->importHelper->purgeDatabaseForImport($this->targetEM, ['internal', 'migration_versions']);

        $metadata = $this->targetEM->getMetadataFactory()->getAllMetadata();

        $io->info('Modifying entity metadata for migration...');
        //First we modify each entity metadata to have an persist cascade on all relations
        foreach ($metadata as $metadatum) {
            //The callbacks would overwrite the last modified dates with the time of the conversion
            $metadatum->lifecycleCallbacks = [];

            $entityClass = $metadatum->getName();
            $io->writeln('Modifying cascade and ID settings for entity: ' . $entityClass, OutputInterface::VERBOSITY_VERBOSE);

            foreach ($metadatum->getAssociationNames() as $fieldName) {
                $mapping = $metadatum->getAssociationMapping($fieldName);
                $mapping->cascade = array_unique(array_merge($mapping->cascade, ['persist']));
                $mapping->fetch = ClassMetadata::FETCH_EAGER; //Avoid lazy loading issues during migration

                $metadatum->setIdGeneratorType(ClassMetadata::GENERATOR_TYPE_NONE);
                $metadatum->setIdGenerator(new AssignedGenerator());
            }
        }


        $io->progressStart(count($metadata));

        //First we migrate users to avoid foreign key constraint issues
        $io->info('Migrating users first to avoid foreign key constraint issues...');
        $this->fixUsers($sourceEM);

        //Afterward we migrate all entities
        foreach ($metadata as $metadatum) {
            //skip all superclasses
            if ($metadatum->isMappedSuperclass) {
                continue;
            }

            $entityClass = $metadatum->getName();

            $io->note('Migrating entity: ' . $entityClass);

            foreach ($this->findAll($sourceEM, $entityClass) as $item) {
                $this->targetEM->persist($item);
            }
            $this->targetEM->flush();
        }

        $io->progressFinish();

        $io->info('Migrating the links between the elements (e.g. the tags of the parts)...');
        $this->copyJoinTables($sourceEM, $metadata);


        //Fix sequences / auto increment values on target database
        $io->info('Fixing sequences / auto increment values on target database...');
        $this->fixAutoIncrements($this->targetEM);

        $incomplete = $this->findIncompleteTables($sourceEM, $metadata);
        if ($incomplete !== []) {
            $io->error('Not all data was migrated! Do not delete the source database. The number of rows differs in the following tables:');
            $io->table(['Table', 'Rows in source', 'Rows in target'], $incomplete);

            return Command::FAILURE;
        }

        $io->success('Database migration completed successfully.');

        if ($io->isVerbose()) {
            $io->info('Process took peak memory: ' . round(memory_get_peak_usage(true) / 1024 / 1024, 2) . ' MB');
        }

        return Command::SUCCESS;
    }

    /**
     * Construct a source EntityManager based on the given connection URL
     * @param  string  $url
     * @return EntityManagerInterface
     */
    private function getSourceEm(string $url): EntityManagerInterface
    {
        //Replace any %kernel.project_dir% placeholders
        $url = str_replace('%kernel.project_dir%', $this->kernelProjectDir, $url);

        $connectionFactory = new ConnectionFactory();
        $connection = $connectionFactory->createConnection(['url' => $url]);
        return new EntityManager($connection, $this->targetEM->getConfiguration());
    }

    private function ensureVersionUpToDate(EntityManagerInterface $sourceEM): void
    {
        //Ensure that target database is up to date
        $migrationStatusCalculator = $this->dependencyFactory->getMigrationStatusCalculator();
        $newMigrations = $migrationStatusCalculator->getNewMigrations();
        if (count($newMigrations->getItems()) > 0) {
            throw new \RuntimeException("Target database is not up to date. Please run all migrations (with doctrine:migrations:migrate) before starting the migration process.");
        }

        $sourceDependencyLoader = DependencyFactory::fromEntityManager(new ExistingConfiguration($this->dependencyFactory->getConfiguration()), new ExistingEntityManager($sourceEM));
        $sourceMigrationStatusCalculator = $sourceDependencyLoader->getMigrationStatusCalculator();
        $sourceNewMigrations = $sourceMigrationStatusCalculator->getNewMigrations();
        if (count($sourceNewMigrations->getItems()) > 0) {
            throw new \RuntimeException("Source database is not up to date. Please run all migrations (with doctrine:migrations:migrate) on the source database before starting the migration process.");
        }
    }

    /**
     * Retrieve all entities of the given class from the given entity manager.
     * EntityManager::getRepository() can not be used for the source database, as repositories which are services
     * (like the PartRepository) always use the default entity manager, which is the target database.
     * @template T of object
     * @param  class-string<T>  $class
     * @return list<T>
     */
    private function findAll(EntityManagerInterface $em, string $class): array
    {
        return (new EntityRepository($em, $em->getClassMetadata($class)))->findAll();
    }

    /**
     * Get the join tables of all many-to-many associations.
     * @param  ClassMetadata<object>[]  $metadata
     * @return array<string, array{ClassMetadata<object>, ManyToManyOwningSideMapping}> The owning class and its association, by the name of the table
     */
    private function getJoinTables(array $metadata): array
    {
        $result = [];
        foreach ($metadata as $class) {
            if ($class->isMappedSuperclass) {
                continue;
            }
            foreach ($class->associationMappings as $association) {
                if ($association instanceof ManyToManyOwningSideMapping) {
                    $result[$association->joinTable->name] ??= [$class, $association];
                }
            }
        }

        return $result;
    }

    /**
     * Copy the rows of all join tables. Doctrine does not write them when the entities are persisted, as it considers the
     * collections loaded from the source database as unchanged.
     * @param  ClassMetadata<object>[]  $metadata
     */
    private function copyJoinTables(EntityManagerInterface $sourceEM, array $metadata): void
    {
        $source = $sourceEM->getConnection();
        $target = $this->targetEM->getConnection();
        $source_strategy = $sourceEM->getConfiguration()->getQuoteStrategy();
        $target_strategy = $this->targetEM->getConfiguration()->getQuoteStrategy();

        foreach ($this->getJoinTables($metadata) as [$class, $association]) {
            $source_table = $source_strategy->getJoinTableName($association, $class, $source->getDatabasePlatform());
            $target_table = $target_strategy->getJoinTableName($association, $class, $target->getDatabasePlatform());

            $target->transactional(static function () use ($source, $target, $source_table, $target_table): void {
                $target->executeStatement('DELETE FROM '.$target_table);
                foreach ($source->iterateAssociative('SELECT * FROM '.$source_table) as $row) {
                    $target->insert($target_table, $row);
                }
            });
        }
    }

    /**
     * Compare the number of rows in all tables of the source and the target database.
     * @param  ClassMetadata<object>[]  $metadata
     * @return list<array{string, int, int}> The name and the number of rows in source and target, for all tables where they differ
     */
    private function findIncompleteTables(EntityManagerInterface $sourceEM, array $metadata): array
    {
        $count = static fn (EntityManagerInterface $em, string $table): int =>
            (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table);

        $source_strategy = $sourceEM->getConfiguration()->getQuoteStrategy();
        $source_platform = $sourceEM->getConnection()->getDatabasePlatform();
        $target_strategy = $this->targetEM->getConfiguration()->getQuoteStrategy();
        $target_platform = $this->targetEM->getConnection()->getDatabasePlatform();

        $result = [];
        foreach ($metadata as $class) {
            if ($class->isMappedSuperclass || $class->isEmbeddedClass) {
                continue;
            }

            $source = $count($sourceEM, $source_strategy->getTableName($class, $source_platform));
            $target = $count($this->targetEM, $target_strategy->getTableName($class, $target_platform));
            if ($source !== $target) {
                //Subclasses share the table with their parent, so it must only be listed once
                $result[$class->getTableName()] = [$class->getTableName(), $source, $target];
            }
        }

        foreach ($this->getJoinTables($metadata) as $name => [$class, $association]) {
            $source = $count($sourceEM, $source_strategy->getJoinTableName($association, $class, $source_platform));
            $target = $count($this->targetEM, $target_strategy->getJoinTableName($association, $class, $target_platform));
            if ($source !== $target) {
                $result[$name] = [$name, $source, $target];
            }
        }

        return array_values($result);
    }

    private function fixUsers(EntityManagerInterface $sourceEM): void
    {
        //To avoid a problem with (Column 'settings' cannot be null) in MySQL we need to migrate the user entities first
        //and fix the settings and backupCodes fields

        $reflClass = new \ReflectionClass(User::class);
        foreach ($this->findAll($sourceEM, User::class) as $user) {
            foreach (['settings', 'backupCodes'] as $field) {
                $property = $reflClass->getProperty($field);
                if (!$property->isInitialized($user) || $property->getValue($user) === null) {
                    $property->setValue($user, []);
                }
            }
            $this->targetEM->persist($user);
        }
    }

    private function fixAutoIncrements(EntityManagerInterface $em): void
    {
        $connection = $em->getConnection();
        $platform = $connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            $connection->executeStatement(
            //See https://github.com/Part-DB/Part-DB-server/issues/1362
                <<<SQL
                DO $$
                DECLARE
                    rec    RECORD;
                    max_id BIGINT;
                    seq    TEXT;
                BEGIN
                    FOR rec IN
                        SELECT c.table_name
                        FROM information_schema.columns c
                        JOIN pg_tables t
                          ON t.tablename = c.table_name AND t.schemaname = 'public'
                        WHERE c.column_name = 'id'
                          AND c.table_schema = 'public'
                    LOOP
                        BEGIN
                            seq := pg_get_serial_sequence(rec.table_name, 'id');
                            IF seq IS NOT NULL THEN
                                EXECUTE format('SELECT MAX(id) FROM %I', rec.table_name) INTO max_id;
                                IF max_id IS NOT NULL THEN
                                    PERFORM setval(seq, max_id);
                                    RAISE NOTICE 'Reset: %.id → %', rec.table_name, max_id;
                                END IF;
                            END IF;
                        EXCEPTION WHEN OTHERS THEN
                            RAISE NOTICE 'Skipped %: %', rec.table_name, SQLERRM;
                        END;
                    END LOOP;
                END;
                $$;
                SQL);
        }
    }
}
