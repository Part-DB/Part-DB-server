<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261228120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'SQLite: Remove the unused alternative_names columns and add the missing index of the part_custom_states table';
    }

    // Discriminator values match AbstractAlternativeName::DiscriminatorMap
    private const TABLES = [
        'categories' => 0,
        'footprints' => 1,
        'manufacturers' => 2,
        'suppliers' => 3,
        'storelocations' => 4,
        'measurement_units' => 5,
        'attachment_types' => 6,
        'part_custom_states' => 7,
        'groups' => 8,
        'currencies' => 9,
        'projects' => 10,
    ];

    public function mySQLUp(Schema $schema): void
    {
        $this->warnIf(true, 'Migration not needed for MySQL. Skipping...');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->warnIf(true, 'Migration not needed for MySQL. Skipping...');
    }

    public function sqLiteUp(Schema $schema): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            // The column can be missing already, if the schema was updated manually
            $columns = array_column($this->connection->fetchAllAssociative(sprintf('PRAGMA table_info("%s")', $table)), 'name');
            if (in_array('alternative_names', $columns, true)) {
                $this->addSql(sprintf('ALTER TABLE "%s" DROP COLUMN alternative_names', $table));
            }
        }

        $this->addSql('CREATE INDEX IF NOT EXISTS IDX_F552745DEA7100A1 ON part_custom_states (id_preview_attachment)');
    }

    public function sqLiteDown(Schema $schema): void
    {
        foreach (self::TABLES as $table => $type) {
            $this->addSql(sprintf('ALTER TABLE "%s" ADD COLUMN alternative_names CLOB DEFAULT NULL', $table));
            // Restore the comma separated list (with a trailing comma), as previous versions read the names from it
            $this->addSql(sprintf(
                'UPDATE "%1$s" SET alternative_names = (SELECT GROUP_CONCAT(name, \',\') || \',\' FROM (SELECT name FROM alternative_names a WHERE a.type = %2$d AND a.element_id = "%1$s".id ORDER BY a.sort_index, a.id))',
                $table, $type
            ));
        }

        $this->addSql('DROP INDEX IDX_F552745DEA7100A1');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->warnIf(true, 'Migration not needed for Postgres. Skipping...');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->warnIf(true, 'Migration not needed for Postgres. Skipping...');
    }
}
