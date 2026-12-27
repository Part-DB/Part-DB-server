<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261227130000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add an index to the log table, to speed up showing the history of an element';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('CREATE INDEX log_idx_target_datetime ON log (target_type, target_id, datetime)');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('DROP INDEX log_idx_target_datetime ON log');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('CREATE INDEX log_idx_target_datetime ON log (target_type, target_id, datetime)');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('DROP INDEX log_idx_target_datetime');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('CREATE INDEX log_idx_target_datetime ON log (target_type, target_id, datetime)');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('DROP INDEX log_idx_target_datetime');
    }
}
