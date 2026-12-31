<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261231180000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add the scheduled_task_states table, which contains the result of the last run of each scheduled task';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE scheduled_task_states (
              name VARCHAR(64) NOT NULL,
              last_run DATETIME NOT NULL,
              duration INT NOT NULL,
              error LONGTEXT DEFAULT NULL,
              PRIMARY KEY (name)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`
        SQL);
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE scheduled_task_states');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE scheduled_task_states (
              name VARCHAR(64) NOT NULL,
              last_run DATETIME NOT NULL,
              duration INTEGER NOT NULL,
              error CLOB DEFAULT NULL,
              PRIMARY KEY (name)
            )
        SQL);
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE scheduled_task_states');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE scheduled_task_states (
              name VARCHAR(64) NOT NULL,
              last_run TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              duration INT NOT NULL,
              error TEXT DEFAULT NULL,
              PRIMARY KEY (name)
            )
        SQL);
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE scheduled_task_states');
    }
}
