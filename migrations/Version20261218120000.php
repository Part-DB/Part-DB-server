<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261218120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add the date until which the supply is secured (and a note about it) to parts and projects';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `parts` ADD supply_secured_until DATETIME DEFAULT NULL, ADD supply_secured_note LONGTEXT NOT NULL');
        $this->addSql('ALTER TABLE projects ADD supply_secured_until DATETIME DEFAULT NULL, ADD supply_secured_note LONGTEXT NOT NULL');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `parts` DROP supply_secured_until, DROP supply_secured_note');
        $this->addSql('ALTER TABLE projects DROP supply_secured_until, DROP supply_secured_note');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts ADD COLUMN supply_secured_until DATETIME DEFAULT NULL');
        $this->addSql("ALTER TABLE parts ADD COLUMN supply_secured_note CLOB NOT NULL DEFAULT ''");
        $this->addSql('ALTER TABLE projects ADD COLUMN supply_secured_until DATETIME DEFAULT NULL');
        $this->addSql("ALTER TABLE projects ADD COLUMN supply_secured_note CLOB NOT NULL DEFAULT ''");
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts DROP COLUMN supply_secured_until');
        $this->addSql('ALTER TABLE parts DROP COLUMN supply_secured_note');
        $this->addSql('ALTER TABLE projects DROP COLUMN supply_secured_until');
        $this->addSql('ALTER TABLE projects DROP COLUMN supply_secured_note');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts ADD supply_secured_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql("ALTER TABLE parts ADD supply_secured_note TEXT DEFAULT '' NOT NULL");
        $this->addSql('ALTER TABLE parts ALTER supply_secured_note DROP DEFAULT');
        $this->addSql('ALTER TABLE projects ADD supply_secured_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql("ALTER TABLE projects ADD supply_secured_note TEXT DEFAULT '' NOT NULL");
        $this->addSql('ALTER TABLE projects ALTER supply_secured_note DROP DEFAULT');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts DROP supply_secured_until');
        $this->addSql('ALTER TABLE parts DROP supply_secured_note');
        $this->addSql('ALTER TABLE projects DROP supply_secured_until');
        $this->addSql('ALTER TABLE projects DROP supply_secured_note');
    }
}
