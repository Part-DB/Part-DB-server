<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

final class Version20261227120000 extends AbstractMultiPlatformMigration
{
    public function getDescription(): string
    {
        return 'Update the webauthn_keys table for web-auth/webauthn-lib 5.4 and add a flag for keys which can be used for passwordless logins';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webauthn_keys ADD rp_id VARCHAR(255) DEFAULT NULL, ADD passwordless_login TINYINT DEFAULT 0 NOT NULL, CHANGE counter counter BIGINT NOT NULL');
    }

    public function mySQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webauthn_keys DROP rp_id, DROP passwordless_login, CHANGE counter counter INT NOT NULL');
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->addSql('CREATE TEMPORARY TABLE __temp__webauthn_keys AS SELECT id, user_id, public_key_credential_id, type, transports, attestation_type, trust_path, aaguid, credential_public_key, user_handle, counter, name, last_modified, datetime_added, other_ui, backup_eligible, backup_status, uv_initialized, last_time_used FROM webauthn_keys');
        $this->addSql('DROP TABLE webauthn_keys');
        $this->addSql(<<<'SQL'
            CREATE TABLE webauthn_keys (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                user_id INTEGER DEFAULT NULL,
                public_key_credential_id CLOB NOT NULL,
                type VARCHAR(255) NOT NULL,
                transports CLOB NOT NULL,
                attestation_type VARCHAR(255) NOT NULL,
                trust_path CLOB NOT NULL,
                aaguid CLOB NOT NULL,
                credential_public_key CLOB NOT NULL,
                user_handle VARCHAR(255) NOT NULL,
                counter BIGINT NOT NULL,
                name VARCHAR(255) NOT NULL,
                last_modified DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
                datetime_added DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
                other_ui CLOB DEFAULT NULL,
                backup_eligible BOOLEAN DEFAULT NULL,
                backup_status BOOLEAN DEFAULT NULL,
                uv_initialized BOOLEAN DEFAULT NULL,
                last_time_used DATETIME DEFAULT NULL,
                rp_id VARCHAR(255) DEFAULT NULL,
                passwordless_login BOOLEAN DEFAULT 0 NOT NULL,
                CONSTRAINT FK_799FD143A76ED395 FOREIGN KEY (user_id) REFERENCES "users" (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE
            )
        SQL);
        $this->addSql('INSERT INTO webauthn_keys (id, user_id, public_key_credential_id, type, transports, attestation_type, trust_path, aaguid, credential_public_key, user_handle, counter, name, last_modified, datetime_added, other_ui, backup_eligible, backup_status, uv_initialized, last_time_used) SELECT id, user_id, public_key_credential_id, type, transports, attestation_type, trust_path, aaguid, credential_public_key, user_handle, counter, name, last_modified, datetime_added, other_ui, backup_eligible, backup_status, uv_initialized, last_time_used FROM __temp__webauthn_keys');
        $this->addSql('DROP TABLE __temp__webauthn_keys');
        $this->addSql('CREATE INDEX IDX_799FD143A76ED395 ON webauthn_keys (user_id)');
    }

    public function sqLiteDown(Schema $schema): void
    {
        $this->addSql('CREATE TEMPORARY TABLE __temp__webauthn_keys AS SELECT id, user_id, public_key_credential_id, type, transports, attestation_type, trust_path, aaguid, credential_public_key, user_handle, counter, name, last_modified, datetime_added, other_ui, backup_eligible, backup_status, uv_initialized, last_time_used FROM webauthn_keys');
        $this->addSql('DROP TABLE webauthn_keys');
        $this->addSql(<<<'SQL'
            CREATE TABLE webauthn_keys (
                id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                user_id INTEGER DEFAULT NULL,
                public_key_credential_id CLOB NOT NULL,
                type VARCHAR(255) NOT NULL,
                transports CLOB NOT NULL,
                attestation_type VARCHAR(255) NOT NULL,
                trust_path CLOB NOT NULL,
                aaguid CLOB NOT NULL,
                credential_public_key CLOB NOT NULL,
                user_handle VARCHAR(255) NOT NULL,
                counter INTEGER NOT NULL,
                name VARCHAR(255) NOT NULL,
                last_modified DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
                datetime_added DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL,
                other_ui CLOB DEFAULT NULL,
                backup_eligible BOOLEAN DEFAULT NULL,
                backup_status BOOLEAN DEFAULT NULL,
                uv_initialized BOOLEAN DEFAULT NULL,
                last_time_used DATETIME DEFAULT NULL,
                CONSTRAINT FK_799FD143A76ED395 FOREIGN KEY (user_id) REFERENCES "users" (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE
            )
        SQL);
        $this->addSql('INSERT INTO webauthn_keys (id, user_id, public_key_credential_id, type, transports, attestation_type, trust_path, aaguid, credential_public_key, user_handle, counter, name, last_modified, datetime_added, other_ui, backup_eligible, backup_status, uv_initialized, last_time_used) SELECT id, user_id, public_key_credential_id, type, transports, attestation_type, trust_path, aaguid, credential_public_key, user_handle, counter, name, last_modified, datetime_added, other_ui, backup_eligible, backup_status, uv_initialized, last_time_used FROM __temp__webauthn_keys');
        $this->addSql('DROP TABLE __temp__webauthn_keys');
        $this->addSql('CREATE INDEX IDX_799FD143A76ED395 ON webauthn_keys (user_id)');
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webauthn_keys ADD rp_id VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE webauthn_keys ADD passwordless_login BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE webauthn_keys ALTER counter TYPE BIGINT');
    }

    public function postgreSQLDown(Schema $schema): void
    {
        $this->addSql('ALTER TABLE webauthn_keys DROP rp_id');
        $this->addSql('ALTER TABLE webauthn_keys DROP passwordless_login');
        $this->addSql('ALTER TABLE webauthn_keys ALTER counter TYPE INT');
    }
}
