<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * All existing tokens are personal access tokens ("tcp"), as this is the only type that ever existed.
 *
 * The hashes can not be converted back to tokens, so the down migration has to delete all tokens. The hashes must not be
 * kept in the old token column, as previous versions compare its content directly with the token sent by the client.
 */
final class Version20261229120000 extends AbstractMultiPlatformMigration
{
    private const COMMON_COLUMNS = 'id, user_id, name, valid_until, level, last_time_used, last_modified, datetime_added';

    public function getDescription(): string
    {
        return 'Store API tokens as SHA-256 hashes instead of plain text';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql("ALTER TABLE api_tokens ADD token_hash VARCHAR(64) DEFAULT '' NOT NULL, ADD token_type VARCHAR(3) DEFAULT 'tcp' NOT NULL, ADD last_token_chars VARCHAR(4) DEFAULT '' NOT NULL");
        $this->addSql('UPDATE api_tokens SET token_hash = SHA2(token, 256), last_token_chars = RIGHT(token, 4)');
        //Dropping the column also removes its index
        $this->addSql('ALTER TABLE api_tokens DROP COLUMN token, CHANGE token_hash token_hash VARCHAR(64) NOT NULL, CHANGE token_type token_type VARCHAR(3) NOT NULL, CHANGE last_token_chars last_token_chars VARCHAR(4) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_2CAD560EB3BC57DA ON api_tokens (token_hash)');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->warnAboutDeletedTokens();
        $this->addSql('DELETE FROM api_tokens');
        $this->addSql('ALTER TABLE api_tokens DROP COLUMN token_hash, DROP COLUMN token_type, DROP COLUMN last_token_chars, ADD token VARCHAR(68) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_2CAD560E5F37A13B ON api_tokens (token)');
    }

    public function sqLiteUp(Schema $schema): void
    {
        //Otherwise the plain text tokens would remain readable in the freed areas of the database file
        $this->addSql('PRAGMA secure_delete = ON');

        $this->addSql('CREATE TEMPORARY TABLE __temp__api_tokens AS SELECT '.self::COMMON_COLUMNS.", '' AS token_hash, 'tcp' AS token_type, substr(token, -4) AS last_token_chars FROM api_tokens");
        //SQLite has no builtin hash functions, so the hashes are calculated here
        $this->addTokenHashes('__temp__api_tokens');

        $this->addSql('DROP TABLE api_tokens');
        $this->addSql(<<<'SQL'
            CREATE TABLE api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, name VARCHAR(255) NOT NULL, valid_until DATETIME DEFAULT NULL, token_hash VARCHAR(64) NOT NULL, token_type VARCHAR(3) NOT NULL, last_token_chars VARCHAR(4) NOT NULL, level SMALLINT NOT NULL, last_time_used DATETIME DEFAULT NULL, last_modified DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, datetime_added DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, CONSTRAINT FK_2CAD560EA76ED395 FOREIGN KEY (user_id) REFERENCES "users" (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)
        SQL);
        $columns = self::COMMON_COLUMNS.', token_hash, token_type, last_token_chars';
        $this->addSql("INSERT INTO api_tokens ($columns) SELECT $columns FROM __temp__api_tokens");
        $this->addSql('DROP TABLE __temp__api_tokens');
        $this->addSql('CREATE INDEX IDX_2CAD560EA76ED395 ON api_tokens (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_2CAD560EB3BC57DA ON api_tokens (token_hash)');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->warnAboutDeletedTokens();
        $this->addSql('DROP TABLE api_tokens');
        $this->addSql(<<<'SQL'
            CREATE TABLE api_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL, name VARCHAR(255) NOT NULL, valid_until DATETIME DEFAULT NULL, token VARCHAR(68) NOT NULL, level SMALLINT NOT NULL, last_time_used DATETIME DEFAULT NULL, last_modified DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, datetime_added DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, CONSTRAINT FK_2CAD560EA76ED395 FOREIGN KEY (user_id) REFERENCES "users" (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE)
        SQL);
        $this->addSql('CREATE INDEX IDX_2CAD560EA76ED395 ON api_tokens (user_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_2CAD560E5F37A13B ON api_tokens (token)');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql("ALTER TABLE api_tokens ADD token_hash VARCHAR(64) DEFAULT '' NOT NULL, ADD token_type VARCHAR(3) DEFAULT 'tcp' NOT NULL, ADD last_token_chars VARCHAR(4) DEFAULT '' NOT NULL");
        $this->addSql('UPDATE api_tokens SET last_token_chars = RIGHT(token, 4)');
        //PostgreSQL has a builtin sha256 function only since version 11
        $this->addTokenHashes('api_tokens');
        //Dropping the column also removes its index
        $this->addSql('ALTER TABLE api_tokens DROP COLUMN token, ALTER token_hash DROP DEFAULT, ALTER token_type DROP DEFAULT, ALTER last_token_chars DROP DEFAULT');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_2CAD560EB3BC57DA ON api_tokens (token_hash)');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->warnAboutDeletedTokens();
        $this->addSql('DELETE FROM api_tokens');
        $this->addSql('ALTER TABLE api_tokens DROP COLUMN token_hash, DROP COLUMN token_type, DROP COLUMN last_token_chars, ADD token VARCHAR(68) NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_2CAD560E5F37A13B ON api_tokens (token)');
    }

    /**
     * Calculates the hashes of all existing tokens in PHP, and writes them to the token_hash column of the given table.
     */
    private function addTokenHashes(string $target_table): void
    {
        foreach ($this->connection->fetchAllAssociative('SELECT id, token FROM api_tokens') as $row) {
            $this->addSql("UPDATE $target_table SET token_hash = ? WHERE id = ?", [hash('sha256', $row['token']), $row['id']]);
        }
    }

    private function warnAboutDeletedTokens(): void
    {
        $this->warnIf(true, 'The API tokens can not be restored from their hashes. All API tokens are deleted and have to be created again.');
    }
}
