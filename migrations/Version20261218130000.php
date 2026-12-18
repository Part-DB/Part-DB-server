<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261218130000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add the lead time of the manufacturer (and a note about it) to parts';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `parts` ADD manufacturer_lead_time_weeks INT DEFAULT NULL, ADD manufacturer_lead_time_note LONGTEXT NOT NULL');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `parts` DROP manufacturer_lead_time_weeks, DROP manufacturer_lead_time_note');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts ADD COLUMN manufacturer_lead_time_weeks INTEGER DEFAULT NULL');
        $this->addSql("ALTER TABLE parts ADD COLUMN manufacturer_lead_time_note CLOB NOT NULL DEFAULT ''");
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts DROP COLUMN manufacturer_lead_time_weeks');
        $this->addSql('ALTER TABLE parts DROP COLUMN manufacturer_lead_time_note');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts ADD manufacturer_lead_time_weeks INT DEFAULT NULL');
        $this->addSql("ALTER TABLE parts ADD manufacturer_lead_time_note TEXT DEFAULT '' NOT NULL");
        $this->addSql('ALTER TABLE parts ALTER manufacturer_lead_time_note DROP DEFAULT');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE parts DROP manufacturer_lead_time_weeks');
        $this->addSql('ALTER TABLE parts DROP manufacturer_lead_time_note');
    }
}
