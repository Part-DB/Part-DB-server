<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * The column always contained if the element is visible, so the values stay the same.
 */
final class Version20261231120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Rename the misleading eda_info_invisible columns to eda_info_visibility';
    }

    private function renameColumns(string $from, string $to): void
    {
        foreach (['parts', 'categories'] as $table) {
            $this->addSql("ALTER TABLE $table RENAME COLUMN $from TO $to");
        }
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->renameColumns('eda_info_invisible', 'eda_info_visibility');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->renameColumns('eda_info_visibility', 'eda_info_invisible');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->renameColumns('eda_info_invisible', 'eda_info_visibility');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->renameColumns('eda_info_visibility', 'eda_info_invisible');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->renameColumns('eda_info_invisible', 'eda_info_visibility');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->renameColumns('eda_info_visibility', 'eda_info_invisible');
    }
}
