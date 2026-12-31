---
title: Console commands
layout: default
parent: Usage
---

# Console commands

Part-DB provides some console commands to display various information or perform some tasks.
The commands are invoked from the main directory of Part-DB with the command `php bin/console [command]` in the context
of the web server user (so usually the webserver user), so you may have to use `sudo` or `su` to execute the commands: 
  
```bash
sudo -u www-data php bin/console [command]
```

You can get help for every command with the parameter `--help`. See `php bin/console` for a list of all available
commands.

If you are running Part-DB in a Docker container, you must either execute the commands from a shell inside the container,
or use the `docker exec` command to execute the command directly inside the container. For example, if your Docker container
is named `partdb`, you can execute the command `php bin/console cache:clear` with the following command:

```bash
docker exec --user=www-data partdb php bin/console cache:clear
```

{: .warning }
> If you run a root console inside the docker container, and wanna execute commands on the webserver behalf, be sure to use `sudo -E` command (with the `-E` flag) to preserve env variables from the current shell.
> Otherwise Part-DB console might use the wrong configuration to execute commands.
>
> Newer Part-DB docker images configure sudo to always preserve the environment variables, so a plain `sudo -u www-data php bin/console [command]` works there too.
> Part-DB console shows a warning, if it detects that it was run inside the docker container via sudo without the environment variables.

## Troubleshooting

## User management commands

* `php bin/console partdb:users:list`: List all users of this Part-DB instance
* `php bin/console partdb:users:set-password [username]`: Set/Changes the password of the user with the given username.
  This allows administrators to reset a password of a user, if he forgot it. Use `--need-pw-change` to force the user to
  change the password on the next login, or `--no-need-pw-change` to remove this requirement. Without one of these options the setting stays unchanged. For scripts, pass
  the new password with `--password=...` together with `--no-interaction`.
* `php bin/console partdb:user:add [username] [--password=...] [--group=...]`: Creates a new local user. Missing values (username, group, password) are asked interactively; with `--no-interaction` the username and `--password` are required, and `--group` (name or ID), `--email`, `--first-name`, `--last-name` and `--need-pw-change` can be given as options.
* `php bin/console partdb:users:enable [username]`: Enable/Disable the user with the given username (use `--disable` to
  disable the user, which prevents login)
* `php bin/console partdb:users:permissions`: View/Change the permissions of the user with the given username
* `php bin/console partdb:users:upgrade-permissions-schema`: Upgrade the permissions schema of users to the latest
  version (this is normally automatically done when the user visits a page)
* `php bin/console partdb:logs:show`: Show the most recent entries of the Part-DB event log / recent activity
* `php bin/console partdb:logs:purge --older-than="90 days"`: Delete old entries from the event log, to reduce the size of
  the database. By default, only logins, failed logins, logouts and denied accesses are deleted. Use `--type` (multiple times) or `--all`
  to delete other entries too. Please note that changes can not be viewed or undone anymore, after their log entries were
  deleted. Use `--dry-run` to only show how many entries would be deleted, and `--no-interaction` to run it in a cronjob.
* `php bin/console partdb:user:convert-to-saml-user` (or `partdb:user:convert-to-sso-user`): Convert a local user to an SSO user (SAML or OIDC). This is needed, if you
  want to use SAML/SSO authentication for a user, which was created before you enabled SAML/SSO authentication.

## Currency commands

* `php bin/console partdb:currencies:update-exchange-rates`: Update the exchange rates of all currencies from the
  internet. Pass one or more ISO codes (e.g. `USD`) to only update these currencies.

## Update Manager commands

{: .note }
> The Update Manager is an experimental feature. See the [Update Manager documentation](update_manager.md) for details.

* `php bin/console partdb:update`: Check for and perform updates to Part-DB. Use `--check` to only check for updates without installing.
* `php bin/console partdb:maintenance-mode`: Enable, disable, or check the status of maintenance mode. Use `--enable`, `--disable`, or `--status`.

## Installation/Maintenance commands

* `php bin/console partdb:backup`: Backup the database and the attachments
* `php bin/console partdb:version`: Display the current version of Part-DB and the used PHP version
* `php bin/console partdb:check-requirements`: Check if the requirements for Part-DB are met (PHP version, PHP
  extensions, database version, etc.) and make suggestions what could be improved
* `partdb:migrations:convert-bbcode`: Migrate the old BBCode markup codes used in legacy Part-DB versions (< 1.0.0) to
  the new Markdown syntax
* `partdb:attachments:clean-unused`: Remove all attachments which are not used by any database entry (e.g. orphaned
  attachments). Files directly in the `uploads/` folder (like the OAuth keys) and the SQLite database are never removed.
* `partdb:cache:clear`: Clears all caches, so the next page load will be slower, but the cache will be rebuilt. This can
  maybe fix some issues when the cache was corrupted. This command is also needed after changing things in
  the `parameters.yaml` file or upgrading Part-DB.
* `partdb:migrations:import-partkeepr`: Imports a mysqldump XML dump of a PartKeepr database into Part-DB. This is only
  needed for users, which want to migrate from PartKeepr to Part-DB. *All existing data in the Part-DB database is
  deleted!*
* `settings:migrate-env-to-settings`: Migrate configuration from environment variables to the settings interface.
The value of the environment variable is copied to the settings database, so the environment variable can be removed afterwards without losing the configuration.
* `partdb:migrations:convert-db-platform`: Convert the database platform (e.g. from SQLite to MySQL/MariaDB or PostgreSQL, or vice versa).

## Database commands

* `php bin/console doctrine:migrations:migrate`: Migrate the database to the latest version
* `php bin/console doctrine:migrations:up-to-date`: Check if the database is up-to-date
* `php bin/console partdb:database:check-sqlite-foreign-keys`: For SQLite databases only: check for rows that already
  violate a foreign key constraint (e.g. reference a deleted parent row), using SQLite's `PRAGMA foreign_key_check`.
  Part-DB enforces foreign keys on SQLite, but databases created with Part-DB 2.x may still contain such inconsistent
  rows, and operations on them may be rejected. The command exits with a non-zero
  status code if any violations were found, so it can be used in scripts. Use the `--fix` option to try to
  automatically resolve the found violations: rows referenced by a foreign key declared `ON DELETE CASCADE` are
  deleted (retroactively applying the cascade that would have happened had enforcement been on when the now-missing
  parent row was deleted), other rows with a nullable foreign key column have that column set to `NULL`. Rows that
  are neither (a `NOT NULL` foreign key column without `ON DELETE CASCADE`) cannot be fixed automatically and are
  reported separately for manual handling. The command shows exactly what it is about to change and asks for
  confirmation before applying anything. **Make sure you have a backup of your database before using `--fix`.**

## Attachment commands

* `php bin/console partdb:attachments:download`: Download all attachments that are not already downloaded to the
  local filesystem. This is useful to create local backups of the attachments, no matter what happens on the remote, and
  also makes picture thumbnails available for the frontend for them.
* `php bin/console partdb:attachments:download-footprint-images`: Download the rendered images of the KiCad footprint
  library into the custom footprints folder (`public/custom/footprints/KiCad`), where they can be used via the
  `%FOOTPRINTS_C%` placeholder. An existing `KiCad` folder is replaced.

## EDA integration commands
* `php bin/console partdb:kicad:populate`: Populate KiCad footprint paths and symbol paths for footprints and categories based on their names. Use `--dry-run` to preview changes without applying them, and `--list` to list current values. See the [EDA integration documentation](eda_integration.md) for more details.
