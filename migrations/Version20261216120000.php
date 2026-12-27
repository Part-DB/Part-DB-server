<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261216120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add an internal part number (IPN) to projects';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projects ADD ipn VARCHAR(100) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5C93B3A43D721C14 ON projects (ipn)');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_5C93B3A43D721C14 ON projects');
        $this->addSql('ALTER TABLE projects DROP ipn');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projects ADD COLUMN ipn VARCHAR(100) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5C93B3A43D721C14 ON projects (ipn)');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_5C93B3A43D721C14');
        $this->addSql('ALTER TABLE projects DROP COLUMN ipn');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE projects ADD ipn VARCHAR(100) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5C93B3A43D721C14 ON projects (ipn)');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_5C93B3A43D721C14');
        $this->addSql('ALTER TABLE projects DROP ipn');
    }
}
