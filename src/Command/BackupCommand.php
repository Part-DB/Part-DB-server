<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\System\SQLiteDatabaseFile;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Spatie\DbDumper\Databases\PostgreSql;
use Symfony\Component\Console\Attribute\AsCommand;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\ORM\EntityManagerInterface;
use PhpZip\Constants\ZipCompressionMethod;
use PhpZip\Exception\ZipException;
use PhpZip\ZipFile;
use Spatie\DbDumper\Databases\MariaDb;
use Spatie\DbDumper\Databases\MySql;
use Spatie\DbDumper\DbDumper;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Process\ExecutableFinder;

#[AsCommand('partdb:backup', 'Backup the files and the database of Part-DB')]
class BackupCommand extends Command
{
    /** @var string[] The database dumps, which can only be deleted after the ZIP file was written, as they are read then */
    private array $temporary_files = [];

    public function __construct(
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $project_dir,
        private readonly EntityManagerInterface $entityManager,
    )
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp('This command allows you to backup the files and database of Part-DB.');

        $this
            ->addArgument('output', InputArgument::REQUIRED, 'The file to which the backup should be written')
            ->addOption('overwrite', null, InputOption::VALUE_NONE, 'Overwrite the output file, if it already exists without asking')
            ->addOption('database', null, InputOption::VALUE_NONE, 'Backup the database')
            ->addOption('attachments', null, InputOption::VALUE_NONE, 'Backup the attachments files')
            ->addOption('config', null, InputOption::VALUE_NONE, 'Backup the config files')
            ->addOption('full', null, InputOption::VALUE_NONE, 'Backup database, attachments and config files')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return $this->createBackup($input, $output);
        } catch (ZipException|\RuntimeException $e) { //E.g. if a file is not readable
            (new SymfonyStyle($input, $output))->error('The backup could not be created: '.$e->getMessage());
            return Command::FAILURE;
        } finally {
            foreach ($this->temporary_files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            $this->temporary_files = [];
        }
    }

    private function createBackup(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $output_filepath = $input->getArgument('output');
        $backup_database = $input->getOption('database');
        $backup_attachments = $input->getOption('attachments');
        $backup_config = $input->getOption('config');
        $backup_full = $input->getOption('full');
        $overwrite = $input->getOption('overwrite');

        if ($backup_full) {
            $backup_database = true;
            $backup_attachments = true;
            $backup_config = true;
        }

        //When all options are false, we abort and show an error message
        if (! $backup_database && ! $backup_attachments && ! $backup_config) {
            $io->error('You have to select at least one option what to backup! Use --full to backup everything.');

            return Command::FAILURE;
        }

        $io->info('Backup Part-DB to '.$output_filepath);

        //Check if the file already exists
        //Then ask the user, if he wants to overwrite the file
        if (!$overwrite
            && file_exists($output_filepath)
            && !$io->confirm('The file '.realpath($output_filepath).' already exists. Do you want to overwrite it?', false)) {
            $io->error('Backup aborted!');
            return Command::FAILURE;
        }

        $output_dir = dirname((string) $output_filepath);
        if (!is_dir($output_dir) || !is_writable($output_dir)) {
            $io->error(sprintf('The folder "%s" does not exist or is not writable!', $output_dir));

            return Command::FAILURE;
        }

        $io->note('Starting backup...');

        //Open ZIP file
        $zip = new ZipFile();

        if ($backup_config) {
            $this->backupConfig($zip, $io);
        }
        if ($backup_attachments) {
            $this->backupAttachments($zip, $io);
        }
        if ($backup_database && !$this->backupDatabase($zip, $io)) {
            $zip->close();
            $io->error('Backup aborted, as the database could not be backed up! No backup file was written.');

            return Command::FAILURE;
        }

        $zip->setArchiveComment('Part-DB Backup of '.date('Y-m-d H:i:s'));

        //Write and close ZIP file
        try {
            $zip->saveAsFile($output_filepath);
        } catch (ZipException $e) {
            $io->error('Could not write ZIP file: '.$e->getMessage());

            return Command::FAILURE;
        }
        $zip->close();

        $io->success('Backup finished! You can find the backup file at '.$output_filepath);

        return Command::SUCCESS;
    }

    /**
     * Constructs the MySQL PDO DSN.
     * Taken from https://github.com/doctrine/dbal/blob/3.5.x/src/Driver/PDO/MySQL/Driver.php
     */
    private function configureDumper(array $params, DbDumper $dumper): void
    {
        if (isset($params['host']) && $params['host'] !== '') {
            $dumper->setHost($params['host']);
        }

        if (isset($params['port'])) {
            $dumper->setPort($params['port']);
        }

        if (isset($params['dbname'])) {
            $dumper->setDbName($params['dbname']);
        }

        if (isset($params['unix_socket'])) {
            $dumper->setSocket($params['unix_socket']);
        }

        if (isset($params['user'])) {
            $dumper->setUserName($params['user']);
        }

        if (isset($params['password'])) {
            $dumper->setPassword($params['password']);
        }
    }

    /**
     * MariaDB deprecated the "mysqldump" name, so use the tool matching the server, if it is installed.
     */
    private function createMySQLDumper(AbstractMySQLPlatform $platform): MySql
    {
        [$preferred, $fallback] = $platform instanceof MariaDBPlatform ? [MariaDb::class, MySql::class] : [MySql::class, MariaDb::class];
        $binaries = [MariaDb::class => 'mariadb-dump', MySql::class => 'mysqldump'];

        $finder = new ExecutableFinder();
        if ($finder->find($binaries[$preferred]) === null && $finder->find($binaries[$fallback]) !== null) {
            return $fallback::create();
        }

        return $preferred::create();
    }

    private function runSQLDumper(DbDumper $dumper, ZipFile $zip, array $connectionParams): void
    {
        $this->configureDumper($connectionParams, $dumper);

        $tmp_file = $this->createTemporaryFile();

        $dumper->dumpToFile($tmp_file);
        $zip->addFile($tmp_file, 'database.sql');
    }

    /**
     * Adds the database to the backup ZIP file.
     * @return bool True if the database was successfully backed up, false otherwise
     */
    protected function backupDatabase(ZipFile $zip, SymfonyStyle $io): bool
    {
        $io->note('Backup database...');

        //Determine if we use MySQL or SQLite
        $connection = $this->entityManager->getConnection();
        $params = $connection->getParams();
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            try {
                $dumper = $this->createMySQLDumper($platform);
                $io->note('MySQL database detected. Dump DB to SQL using '.($dumper instanceof MariaDb ? 'mariadb-dump' : 'mysqldump').'...');
                $this->runSQLDumper($dumper->includeRoutines(), $zip, $params);
            } catch (\Exception $e) {
                $io->error('Could not dump database: '.$e->getMessage());
                $io->error('This can maybe be fixed by installing the mariadb-dump or mysqldump binary and adding it to the PATH variable!');

                return false;
            }
        } elseif ($platform instanceof PostgreSQLPlatform) {
            try {
                $io->note('PostgreSQL database detected. Dump DB to SQL using pg_dump...');
                //The backup should be restorable with another database user
                $dumper = PostgreSql::create()->addExtraOption('--no-owner')->addExtraOption('--no-privileges');
                $this->runSQLDumper($dumper, $zip, $params);
            } catch (\Exception $e) {
                $io->error('Could not dump database: '.$e->getMessage());
                $io->error('This can maybe be fixed by installing the pg_dump binary (with a version at least as new as your PostgreSQL server) and adding it to the PATH variable!');

                return false;
            }
        } elseif ($platform instanceof SQLitePlatform) {
            $io->note('SQLite database detected. Copy DB file to ZIP...');
            try {
                $tmp_file = $this->createTemporaryFile();
                //Copying the file directly gives a corrupt database, if something is written to it at the same time
                $connection->executeStatement('VACUUM INTO '.$connection->quote($tmp_file));
            } catch (\Exception $e) {
                $io->error('Could not copy database: '.$e->getMessage());

                return false;
            }
            $zip->addFile($tmp_file, 'var/app.db');
        } else {
            $io->error('Unknown database platform. Could not backup database!');

            return false;
        }

        return true;
    }

    /**
     * Creates an empty temporary file, which is deleted after the backup.
     */
    private function createTemporaryFile(): string
    {
        $tmp_file = tempnam(sys_get_temp_dir(), 'partdb_sql_dump');
        if ($tmp_file === false) {
            throw new \RuntimeException('Could not create a temporary file for the database dump!');
        }
        $this->temporary_files[] = $tmp_file;

        return $tmp_file;
    }

    protected function backupConfig(ZipFile $zip, SymfonyStyle $io): void
    {
        $io->note('Backing up config files...');

        //Add .env.local file if it exists
        $env_local_filepath = $this->project_dir.'/.env.local';
        if (file_exists($env_local_filepath)) {
            $zip->addFile($env_local_filepath, '.env.local');
        } else {
            $io->warning('Could not find .env.local file. You maybe use env variables, then you have to backup them manually!!');
        }

        //Add config/parameters.yaml and config/banner.md files
        $config_dir = $this->project_dir.'/config';
        foreach (['parameters.yaml', 'banner.md'] as $file) {
            if (file_exists($config_dir.'/'.$file)) {
                $zip->addFile($config_dir.'/'.$file, 'config/'.$file);
            } else {
                $io->warning('Could not find config/'.$file.'. It is not part of the backup.');
            }
        }

        //Add kicad custom footprints and symbols files (they are generated, so they do not have to exist)
        foreach (['public/kicad/footprints_custom.txt', 'public/kicad/symbols_custom.txt'] as $file) {
            if (file_exists($this->project_dir.'/'.$file)) {
                $zip->addFile($this->project_dir.'/'.$file, $file);
            }
        }
    }

    protected function backupAttachments(ZipFile $zip, SymfonyStyle $io): void
    {
        $io->note('Backing up attachments files...');

        //Add public attachments directory
        //The thumbnails are generated again when needed
        $this->addAttachmentFolder($zip, $io, 'public/media', 'cache');

        //Add private attachments directory
        //The docker container puts a backup of the database there before each migration
        $this->addAttachmentFolder($zip, $io, 'uploads', '.automigration-backup');
    }

    /**
     * @param  string  $folder The folder relative to the project directory
     * @param  string  $excluded The folder inside $folder, which should not be part of the backup
     */
    private function addAttachmentFolder(ZipFile $zip, SymfonyStyle $io, string $folder, string $excluded): void
    {
        $path = $this->project_dir.'/'.$folder;
        if (!is_dir($path)) {
            $io->warning('Could not find the folder '.$folder.'. It is not part of the backup.');
            return;
        }

        $finder = (new Finder())->files()->in($path)->ignoreDotFiles(false)->ignoreVCS(false)
            ->notPath('#^'.preg_quote($excluded, '#').'/#')
            //The database is backed up separately
            ->filter(fn (\SplFileInfo $file): bool => !SQLiteDatabaseFile::matches($this->entityManager->getConnection(), $file->getPathname()));

        foreach ($finder as $file) {
            $zip->addFile($file->getPathname(), $folder.'/'.str_replace('\\', '/', $file->getRelativePathname()), ZipCompressionMethod::DEFLATED);
        }
    }
}
