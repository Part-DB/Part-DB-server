<?php

declare(strict_types=1);

/*
 * This file is part of Part-DB (https://github.com/Part-DB/Part-DB-symfony).
 *
 *  Copyright (C) 2019 - 2023 Jan Böhmer (https://github.com/jbtronics)
 *
 *  This program is free software: you can redistribute it and/or modify
 *  it under the terms of the GNU Affero General Public License as published
 *  by the Free Software Foundation, either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU Affero General Public License for more details.
 *
 *  You should have received a copy of the GNU Affero General Public License
 *  along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */
namespace App\Services\ImportExportSystem\PartKeeprImporter;

use App\Doctrine\Purger\ResetAutoIncrementORMPurger;
use App\Entity\UserSystem\Group;
use App\Entity\UserSystem\User;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;

/**
 * This service contains various helper functions for the PartKeeprImporter (like purging the database).
 */
class PKImportHelper
{
    /** Tables which must exist (but can be empty). "partcustomstate" is missing here, as not all installations have it. */
    private const REQUIRED_TABLES = [
        'distributor', 'partunit', 'manufacturer', 'manufacturericlogo', 'partcategory',
        'footprint', 'footprintcategory', 'footprintattachment', 'footprintimage',
        'storagelocation', 'storagelocationcategory', 'storagelocationimage',
        'part', 'partattachment', 'partmanufacturer', 'partparameter', 'partdistributor', 'unit', 'siprefix',
    ];
    private const REQUIRED_PROJECT_TABLES = ['project', 'projectpart', 'projectattachment'];
    private const REQUIRED_USER_TABLES = ['fosuser'];

    public function __construct(protected EntityManagerInterface $em)
    {
    }

    /**
     * Purges the database tables for the import, so that all data can be created from scratch.
     * Existing users and groups are not purged, but lose their preferred currency and preview image, as these get deleted.
     * This is needed to avoid ID collisions.
     */
    public function purgeDatabaseForImport(?EntityManagerInterface $entityManager = null, array $excluded_tables = ['users', 'groups', 'u2f_keys', 'internal', 'migration_versions']): void
    {
        $entityManager ??= $this->em;

        //The elements which are kept must not reference elements that get deleted. The database can not do this on its own,
        //as the purger disables the foreign key checks on MySQL and SQLite.
        if (in_array('users', $excluded_tables, true)) {
            $entityManager->createQuery('UPDATE '.User::class.' u SET u.currency = NULL, u.master_picture_attachment = NULL')->execute();
        }
        if (in_array('groups', $excluded_tables, true)) {
            $entityManager->createQuery('UPDATE '.Group::class.' g SET g.master_picture_attachment = NULL')->execute();
        }

        //We use the ResetAutoIncrementORMPurger to reset the auto increment values of the tables. Also it normalizes table names before checking for exclusion.
        $purger = new ResetAutoIncrementORMPurger($entityManager, $excluded_tables);
        $purger->purge();
    }

    /**
     * Advances the counters used to generate new IDs to at least the highest existing ID of each table. They are never
     * set back, so that IDs of deleted elements do not get reused.
     * This must be called after elements were created with predefined IDs: PostgreSQL does not notice these, and would
     * use the same IDs again for new elements. The other platforms do this on their own.
     */
    public function fixAutoIncrements(?EntityManagerInterface $entityManager = null): void
    {
        $connection = ($entityManager ?? $this->em)->getConnection();
        $platform = $connection->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            $connection->executeStatement(
            //See https://github.com/Part-DB/Part-DB-server/issues/1362
                <<<SQL
                DO $$
                DECLARE
                    rec    RECORD;
                    max_id BIGINT;
                    seq    TEXT;
                BEGIN
                    FOR rec IN
                        SELECT c.table_name
                        FROM information_schema.columns c
                        JOIN pg_tables t
                          ON t.tablename = c.table_name AND t.schemaname = 'public'
                        WHERE c.column_name = 'id'
                          AND c.table_schema = 'public'
                    LOOP
                        BEGIN
                            seq := pg_get_serial_sequence(rec.table_name, 'id');
                            IF seq IS NOT NULL THEN
                                EXECUTE format('SELECT MAX(id) FROM %I', rec.table_name) INTO max_id;
                                IF max_id IS NOT NULL THEN
                                    PERFORM setval(seq, GREATEST(nextval(seq), max_id));
                                    RAISE NOTICE 'Advanced: %.id to at least %', rec.table_name, max_id;
                                END IF;
                            END IF;
                        EXCEPTION WHEN OTHERS THEN
                            RAISE NOTICE 'Skipped %: %', rec.table_name, SQLERRM;
                        END;
                    END LOOP;
                END;
                $$;
                SQL);
        }
    }

    /**
     * Extracts the current database schema version from the PartKeepr XML dump.
     */
    public function getDatabaseSchemaVersion(array $data): string
    {
        if (empty($data['schemaversions'])) {
            throw new \RuntimeException('Could not find schema version in XML dump!');
        }

        return end($data['schemaversions'])['version'];
    }

    /**
     * Checks that the database schema of the PartKeepr XML dump is compatible with the importer
     * @return bool True if the schema is compatible, false otherwise
     */
    public function checkVersion(array $data): bool
    {
        return $this->getDatabaseSchemaVersion($data) === '20170601175559';
    }

    /**
     * Returns the names of the tables which are needed for the import, but do not exist in the PartKeepr XML dump.
     * @return string[]
     */
    public function getMissingTables(array $data, bool $import_projects, bool $import_users): array
    {
        $required = [
            ...self::REQUIRED_TABLES,
            ...($import_projects ? self::REQUIRED_PROJECT_TABLES : []),
            ...($import_users ? self::REQUIRED_USER_TABLES : []),
        ];

        return array_values(array_diff($required, array_keys($data)));
    }
}
