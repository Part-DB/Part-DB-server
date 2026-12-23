<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261223120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Add the tables for remote clients (e.g. print agents) and the messages to and from them';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_clients (
                id INT AUTO_INCREMENT NOT NULL,
                id_owner INT NOT NULL,
                uuid VARCHAR(36) NOT NULL,
                client_key VARCHAR(32) NOT NULL,
                name VARCHAR(255) NOT NULL,
                label VARCHAR(255) DEFAULT NULL,
                software_name VARCHAR(100) DEFAULT NULL,
                software_version VARCHAR(50) DEFAULT NULL,
                capabilities JSON NOT NULL,
                metadata JSON NOT NULL,
                approved TINYINT NOT NULL,
                created_at DATETIME NOT NULL,
                last_seen_at DATETIME DEFAULT NULL,
                UNIQUE INDEX UNIQ_44439913AD34380D (client_key),
                UNIQUE INDEX remote_clients_owner_uuid (id_owner, uuid),
                INDEX IDX_4443991321E5A74C (id_owner),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`
        SQL);
        $this->addSql('ALTER TABLE remote_clients ADD CONSTRAINT FK_4443991321E5A74C FOREIGN KEY (id_owner) REFERENCES `users` (id) ON DELETE CASCADE');
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_messages (
                id VARCHAR(36) NOT NULL,
                client_id INT NOT NULL,
                type VARCHAR(100) NOT NULL,
                body LONGTEXT NOT NULL,
                reply_to VARCHAR(100) DEFAULT NULL,
                state VARCHAR(20) NOT NULL,
                attempts INT NOT NULL,
                created_at DATETIME NOT NULL,
                available_at DATETIME NOT NULL,
                expires_at DATETIME DEFAULT NULL,
                finished_at DATETIME DEFAULT NULL,
                result LONGTEXT DEFAULT NULL,
                reason LONGTEXT DEFAULT NULL,
                INDEX remote_messages_due (client_id, state, available_at),
                INDEX remote_messages_finished (client_id, finished_at),
                INDEX IDX_89061DA19EB6921 (client_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`
        SQL);
        $this->addSql('ALTER TABLE remote_messages ADD CONSTRAINT FK_89061DA19EB6921 FOREIGN KEY (client_id) REFERENCES remote_clients (id) ON DELETE CASCADE');
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_received_messages (
                message_id VARCHAR(36) NOT NULL,
                client_id INT NOT NULL,
                received_at DATETIME NOT NULL,
                INDEX IDX_683C6E7719EB6921 (client_id),
                PRIMARY KEY (client_id, message_id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`
        SQL);
        $this->addSql('ALTER TABLE remote_received_messages ADD CONSTRAINT FK_683C6E7719EB6921 FOREIGN KEY (client_id) REFERENCES remote_clients (id) ON DELETE CASCADE');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE remote_received_messages');
        $this->addSql('DROP TABLE remote_messages');
        $this->addSql('DROP TABLE remote_clients');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_clients (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                id_owner INTEGER NOT NULL,
                uuid VARCHAR(36) NOT NULL,
                client_key VARCHAR(32) NOT NULL,
                name VARCHAR(255) NOT NULL,
                label VARCHAR(255) DEFAULT NULL,
                software_name VARCHAR(100) DEFAULT NULL,
                software_version VARCHAR(50) DEFAULT NULL,
                capabilities CLOB NOT NULL,
                metadata CLOB NOT NULL,
                approved BOOLEAN NOT NULL,
                created_at DATETIME NOT NULL,
                last_seen_at DATETIME DEFAULT NULL,
                CONSTRAINT FK_4443991321E5A74C FOREIGN KEY (id_owner) REFERENCES "users" (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_44439913AD34380D ON remote_clients (client_key)');
        $this->addSql('CREATE UNIQUE INDEX remote_clients_owner_uuid ON remote_clients (id_owner, uuid)');
        $this->addSql('CREATE INDEX IDX_4443991321E5A74C ON remote_clients (id_owner)');
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_messages (
                id VARCHAR(36) NOT NULL,
                client_id INTEGER NOT NULL,
                type VARCHAR(100) NOT NULL,
                body CLOB NOT NULL,
                reply_to VARCHAR(100) DEFAULT NULL,
                state VARCHAR(20) NOT NULL,
                attempts INTEGER NOT NULL,
                created_at DATETIME NOT NULL,
                available_at DATETIME NOT NULL,
                expires_at DATETIME DEFAULT NULL,
                finished_at DATETIME DEFAULT NULL,
                result CLOB DEFAULT NULL,
                reason CLOB DEFAULT NULL,
                PRIMARY KEY (id),
                CONSTRAINT FK_89061DA19EB6921 FOREIGN KEY (client_id) REFERENCES remote_clients (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE
            )
        SQL);
        $this->addSql('CREATE INDEX remote_messages_due ON remote_messages (client_id, state, available_at)');
        $this->addSql('CREATE INDEX remote_messages_finished ON remote_messages (client_id, finished_at)');
        $this->addSql('CREATE INDEX IDX_89061DA19EB6921 ON remote_messages (client_id)');
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_received_messages (
                message_id VARCHAR(36) NOT NULL,
                client_id INTEGER NOT NULL,
                received_at DATETIME NOT NULL,
                PRIMARY KEY (client_id, message_id),
                CONSTRAINT FK_683C6E7719EB6921 FOREIGN KEY (client_id) REFERENCES remote_clients (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_683C6E7719EB6921 ON remote_received_messages (client_id)');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE remote_received_messages');
        $this->addSql('DROP TABLE remote_messages');
        $this->addSql('DROP TABLE remote_clients');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_clients (
                id INT GENERATED BY DEFAULT AS IDENTITY NOT NULL,
                id_owner INT NOT NULL,
                uuid VARCHAR(36) NOT NULL,
                client_key VARCHAR(32) NOT NULL,
                name VARCHAR(255) NOT NULL,
                label VARCHAR(255) DEFAULT NULL,
                software_name VARCHAR(100) DEFAULT NULL,
                software_version VARCHAR(50) DEFAULT NULL,
                capabilities JSON NOT NULL,
                metadata JSON NOT NULL,
                approved BOOLEAN NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                last_seen_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_44439913AD34380D ON remote_clients (client_key)');
        $this->addSql('CREATE UNIQUE INDEX remote_clients_owner_uuid ON remote_clients (id_owner, uuid)');
        $this->addSql('CREATE INDEX IDX_4443991321E5A74C ON remote_clients (id_owner)');
        $this->addSql('ALTER TABLE remote_clients ADD CONSTRAINT FK_4443991321E5A74C FOREIGN KEY (id_owner) REFERENCES "users" (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_messages (
                id VARCHAR(36) NOT NULL,
                client_id INT NOT NULL,
                type VARCHAR(100) NOT NULL,
                body TEXT NOT NULL,
                reply_to VARCHAR(100) DEFAULT NULL,
                state VARCHAR(20) NOT NULL,
                attempts INT NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                available_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                result TEXT DEFAULT NULL,
                reason TEXT DEFAULT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX remote_messages_due ON remote_messages (client_id, state, available_at)');
        $this->addSql('CREATE INDEX remote_messages_finished ON remote_messages (client_id, finished_at)');
        $this->addSql('CREATE INDEX IDX_89061DA19EB6921 ON remote_messages (client_id)');
        $this->addSql('ALTER TABLE remote_messages ADD CONSTRAINT FK_89061DA19EB6921 FOREIGN KEY (client_id) REFERENCES remote_clients (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql(<<<'SQL'
            CREATE TABLE remote_received_messages (
                message_id VARCHAR(36) NOT NULL,
                client_id INT NOT NULL,
                received_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                PRIMARY KEY (client_id, message_id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_683C6E7719EB6921 ON remote_received_messages (client_id)');
        $this->addSql('ALTER TABLE remote_received_messages ADD CONSTRAINT FK_683C6E7719EB6921 FOREIGN KEY (client_id) REFERENCES remote_clients (id) ON DELETE CASCADE NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('DROP TABLE remote_received_messages');
        $this->addSql('DROP TABLE remote_messages');
        $this->addSql('DROP TABLE remote_clients');
    }
}
