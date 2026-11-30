<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use App\Migration\AbstractMultiPlatformMigration;
use Doctrine\DBAL\Schema\Schema;

/**
 * The previous migration (Version20261201120000) introduced two new permission operations
 * ("parts_stock.reserve"/"parts_stock.release") and an entirely new permission ("planned_projects"). Existing
 * groups/users have no stored value at all for these (their permissions_data JSON blob predates them), which
 * resolves to INHERIT and is then treated as DENY - silently hiding the "Plan" button and the "Planned Projects"
 * sidebar section for every already-existing installation, even for otherwise fully-privileged admin accounts.
 *
 * This migration backfills sensible values for existing rows, derived from permissions they already have:
 *  - Any holder that already has parts_stock.withdraw or parts_stock.add explicitly allowed also gets
 *    reserve/release allowed (reservations are just another stock operation, like withdraw/add/move/stocktake).
 *  - Every explicitly set value (allow and deny) of a holder's "projects" permission tier (read/edit/create/.../import)
 *    is mirrored onto "planned_projects", since planned projects are modeled directly after, and are exactly as
 *    sensitive as, projects. Inherited (unset) values stay unset.
 * This is done directly via DBAL (not the ORM), reading/writing the raw permissions_data JSON column (including its
 * schema version), mirroring the
 * approach already used elsewhere in this codebase for permission-data migrations (see WithPermPresetsTrait).
 */
final class Version20261201130000 extends AbstractMultiPlatformMigration
{
    private const PROJECTS_OPERATIONS = ['read', 'edit', 'create', 'delete', 'show_history', 'revert_element', 'import'];

    public function getDescription(): string
    {
        return 'Backfill the new parts_stock.reserve/release and planned_projects permissions onto existing groups and users';
    }

    public function mySQLUp(Schema $schema): void
    {
        $this->backfillPermissions();
    }

    public function sqLiteUp(Schema $schema): void
    {
        $this->backfillPermissions();
    }

    public function postgreSQLUp(Schema $schema): void
    {
        $this->backfillPermissions();
    }

    public function mySQLDown(Schema $schema): void
    {
        //Intentionally a no-op: reverting would mean stripping permissions that an administrator might have
        //further customized in the meantime, which is not a safe operation to automate.
    }

    public function sqLiteDown(Schema $schema): void
    {
        //Intentionally a no-op: reverting would mean stripping permissions that an administrator might have
        //further customized in the meantime, which is not a safe operation to automate.
    }

    public function postgreSQLDown(Schema $schema): void
    {
        //Intentionally a no-op: reverting would mean stripping permissions that an administrator might have
        //further customized in the meantime, which is not a safe operation to automate.
    }

    private function backfillPermissions(): void
    {
        foreach (['groups', 'users'] as $table_name) {
            //"groups" is a reserved word in MySQL 8, so the table name has to be quoted for the used platform
            $table = $this->connection->quoteIdentifier($table_name);
            $rows = $this->connection->fetchAllAssociative(sprintf('SELECT id, permissions_data FROM %s', $table));

            foreach ($rows as $row) {
                if (empty($row['permissions_data'])) {
                    continue;
                }

                //Work on the raw decoded JSON instead of PermissionData: its serialization drops non-array
                //entries like the schema version ("$ver"), which would make the permission upgrades of older
                //schema versions run again for the rewritten rows.
                $data = json_decode($row['permissions_data'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($data)) {
                    continue;
                }

                $changed = false;

                //reservations are just another stock operation, like withdraw/add: whoever may withdraw or add
                //stock, may also reserve and release it
                if (true === $this->getValue($data, 'parts_stock', 'withdraw') || true === $this->getValue($data, 'parts_stock', 'add')) {
                    foreach (['reserve', 'release'] as $operation) {
                        $changed = $this->copyValue($data, 'parts_stock', $operation, true) || $changed;
                    }
                }

                //Mirror every explicitly defined value (allow AND deny) of the projects permission. Values that
                //are only inherited (not set) must stay unset, so that they are still inherited afterwards.
                foreach (self::PROJECTS_OPERATIONS as $operation) {
                    $value = $this->getValue($data, 'projects', $operation);
                    if (null !== $value) {
                        $changed = $this->copyValue($data, 'planned_projects', $operation, $value) || $changed;
                    }
                }

                if ($changed) {
                    $this->connection->executeStatement(
                        sprintf('UPDATE %s SET permissions_data = ? WHERE id = ?', $table),
                        [json_encode($data, JSON_THROW_ON_ERROR), $row['id']]
                    );
                }
            }
        }
    }

    /**
     * Returns the explicitly defined (boolean) value of the given permission operation, or null if it is not set.
     */
    private function getValue(array $data, string $permission, string $operation): ?bool
    {
        $value = $data[$permission][$operation] ?? null;

        return is_bool($value) ? $value : null;
    }

    /**
     * Sets the given value, unless the operation already has an explicitly defined value. Returns true if the data was changed.
     */
    private function copyValue(array &$data, string $permission, string $operation, bool $value): bool
    {
        if (null !== $this->getValue($data, $permission, $operation)) {
            return false;
        }

        if (!isset($data[$permission]) || !is_array($data[$permission])) {
            $data[$permission] = [];
        }
        $data[$permission][$operation] = $value;

        return true;
    }
}
