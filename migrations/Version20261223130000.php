<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261223130000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Allow to share remote clients (e.g. print agents) with other users';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remote_clients ADD shared TINYINT DEFAULT 0 NOT NULL');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remote_clients DROP shared');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remote_clients ADD COLUMN shared BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remote_clients DROP COLUMN shared');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remote_clients ADD shared BOOLEAN DEFAULT false NOT NULL');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE remote_clients DROP shared');
    }
}
