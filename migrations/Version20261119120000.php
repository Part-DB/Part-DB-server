<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261119120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Migrate alternative_names from CSV column to relational alternative_names table';
    }

    // Discriminator values match AbstractAlternativeName::DiscriminatorMap
    private const ENTITY_SOURCES = [
        ['table' => 'categories',         'type' => 0],
        ['table' => 'footprints',         'type' => 1],
        ['table' => 'manufacturers',      'type' => 2],
        ['table' => 'suppliers',          'type' => 3],
        ['table' => 'storelocations',     'type' => 4],
        ['table' => 'measurement_units',  'type' => 5],
        ['table' => 'attachment_types',   'type' => 6],
        ['table' => 'part_custom_states', 'type' => 7],
        ['table' => 'groups',             'type' => 8],
        ['table' => 'currencies',         'type' => 9],
        ['table' => 'projects',           'type' => 10],
    ];

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE alternative_names (
                id INT AUTO_INCREMENT NOT NULL,
                element_id INT NOT NULL,
                type SMALLINT NOT NULL,
                name VARCHAR(255) NOT NULL,
                sort_index INT NOT NULL DEFAULT 0,
                PRIMARY KEY(id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB
        SQL);
        $this->addSql('CREATE INDEX idx_altname_lookup ON alternative_names (type, name)');
        $this->addSql('CREATE INDEX idx_altname_element ON alternative_names (type, element_id)');
        $this->addSql('CREATE INDEX IDX_D81ABF221F1F2A24 ON alternative_names (element_id)');
        // Old columns dropped in postUp() after data migration
    }

    public function mySQLDown(Schema $schema): void
    {
        foreach (self::ENTITY_SOURCES as $source) {
            $this->addSql(sprintf("ALTER TABLE `%s` ADD COLUMN alternative_names LONGTEXT DEFAULT NULL", $source['table']));
        }
        // GROUP_CONCAT() cuts its result to 1024 bytes by default
        $this->addSql('SET SESSION group_concat_max_len = 4294967295');
        foreach (self::ENTITY_SOURCES as $source) {
            // The old format has a trailing comma
            $this->addSql(sprintf(
                "UPDATE `%s` e SET e.alternative_names = (SELECT CONCAT(GROUP_CONCAT(a.name ORDER BY a.sort_index, a.id SEPARATOR ','), ',') FROM alternative_names a WHERE a.type = %d AND a.element_id = e.id)",
                $source['table'], $source['type']
            ));
        }
        $this->addSql('DROP TABLE alternative_names');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE alternative_names (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                element_id INTEGER NOT NULL,
                type SMALLINT NOT NULL,
                name VARCHAR(255) NOT NULL,
                sort_index INTEGER NOT NULL DEFAULT 0
            )
        SQL);
        $this->addSql('CREATE INDEX idx_altname_lookup ON alternative_names (type, name)');
        $this->addSql('CREATE INDEX idx_altname_element ON alternative_names (type, element_id)');
        $this->addSql('CREATE INDEX IDX_D81ABF221F1F2A24 ON alternative_names (element_id)');

        // The old columns are dropped later by Version20261228120000
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE alternative_names');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE alternative_names (
                id SERIAL NOT NULL,
                element_id INT NOT NULL,
                type SMALLINT NOT NULL,
                name VARCHAR(255) NOT NULL,
                sort_index INT NOT NULL DEFAULT 0,
                PRIMARY KEY(id)
            )
        SQL);
        $this->addSql('CREATE INDEX idx_altname_lookup ON alternative_names (type, name)');
        $this->addSql('CREATE INDEX idx_altname_element ON alternative_names (type, element_id)');
        $this->addSql('CREATE INDEX IDX_D81ABF221F1F2A24 ON alternative_names (element_id)');
        // Old columns dropped in postUp() after data migration
    }

    public function postgreSQLDown(Schema $schema): void
    {
        foreach (self::ENTITY_SOURCES as $source) {
            $this->addSql(sprintf('ALTER TABLE %s ADD COLUMN alternative_names TEXT DEFAULT NULL', $source['table']));
            // The old format has a trailing comma
            $this->addSql(sprintf(
                "UPDATE %1$s SET alternative_names = (SELECT STRING_AGG(a.name, ',' ORDER BY a.sort_index, a.id) || ',' FROM alternative_names a WHERE a.type = %2$d AND a.element_id = %1$s.id)",
                $source['table'], $source['type']
            ));
        }
        $this->addSql('DROP TABLE alternative_names');
    }

    public function postUp(Schema $schema): void
    {
        parent::postUp($schema);
        // Data migration must happen before column drops, since addSql() drops
        // are deferred and would have already run if placed in up() — leaving
        // nothing to read from.
        $this->migrateData();
        $this->dropOldColumns();
    }

    private function migrateData(): void
    {
        $dbType = $this->getDatabaseType();

        foreach (self::ENTITY_SOURCES as $source) {
            $table = $source['table'];
            $type  = $source['type'];

            $rows = $this->connection->fetchAllAssociative(
                sprintf(
                    'SELECT id, alternative_names FROM %s WHERE alternative_names IS NOT NULL AND alternative_names != %s AND alternative_names != %s',
                    $dbType === 'mysql' ? "`{$table}`" : $table,
                    $this->connection->quote(''),
                    $this->connection->quote(',')
                )
            );

            foreach ($rows as $row) {
                $csv = rtrim(trim((string) $row['alternative_names']), ', ');
                if ($csv === '') {
                    continue;
                }

                $sortIndex = 0;
                $longNames = [];
                foreach (explode(',', $csv) as $name) {
                    $name = trim($name);
                    if ($name === '') {
                        continue;
                    }
                    // The old column was a text without a length limit, but a single name has at most 255 characters
                    if (mb_strlen($name) > 255) {
                        $longNames[] = $name;
                        $name = rtrim(mb_substr($name, 0, 255));
                    }

                    $this->connection->executeStatement(
                        'INSERT INTO alternative_names (element_id, type, name, sort_index) VALUES (?, ?, ?, ?)',
                        [(int) $row['id'], $type, $name, $sortIndex]
                    );
                    ++$sortIndex;
                }

                // The full names are kept in the comment of the element, so they are not lost
                if ($longNames !== []) {
                    $quotedTable = $dbType === 'mysql' ? "`{$table}`" : $table;
                    $comment = (string) $this->connection->fetchOne(sprintf('SELECT comment FROM %s WHERE id = ?', $quotedTable), [$row['id']]);
                    $this->connection->executeStatement(
                        sprintf('UPDATE %s SET comment = ? WHERE id = ?', $quotedTable),
                        [ltrim($comment."\n\nShortened from the alternative name(s):\n\n".implode("\n\n", $longNames)), $row['id']]
                    );
                    $this->write(sprintf('Table %s, element #%d: the alternative name(s) "%s" were longer than 255 characters and have been shortened. The full name(s) are kept in the comment of the element.',
                        $table, $row['id'], implode('", "', $longNames)));
                }
            }
        }
    }

    private function dropOldColumns(): void
    {
        $dbType = $this->getDatabaseType();

        // On SQLite the columns are dropped later by Version20261228120000
        if ($dbType === 'sqlite') {
            return;
        }

        foreach (self::ENTITY_SOURCES as $source) {
            $table = $source['table'];
            $sql = $dbType === 'mysql'
                ? sprintf('ALTER TABLE `%s` DROP COLUMN alternative_names', $table)
                : sprintf('ALTER TABLE %s DROP COLUMN alternative_names', $table);
            $this->connection->executeStatement($sql);
        }
    }
}
