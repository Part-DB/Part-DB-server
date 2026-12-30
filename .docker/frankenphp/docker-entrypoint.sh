#!/bin/sh
set -e

if [ "$1" = 'frankenphp' ] || [ "$1" = 'php' ] || [ "$1" = 'bin/console' ]; then
	# Install the project the first time PHP is started
	# After the installation, the following block can be deleted
	if [ ! -f composer.json ]; then
		rm -Rf tmp/
		composer create-project "symfony/skeleton $SYMFONY_VERSION" tmp --stability="$STABILITY" --prefer-dist --no-progress --no-interaction --no-install

		cd tmp
		cp -Rp . ..
		cd -
		rm -Rf tmp/

		composer require "php:>=$PHP_VERSION" runtime/frankenphp-symfony
		composer config --json extra.symfony.docker 'true'

		if grep -q ^DATABASE_URL= .env; then
			echo "To finish the installation please press Ctrl+C to stop Docker Compose and run: docker compose up --build -d --wait"
			sleep infinity
		fi
	fi

	if [ -z "$(ls -A 'vendor/' 2>/dev/null)" ]; then
		composer install --prefer-dist --no-progress --no-interaction
	fi

	# Install additional composer packages if COMPOSER_EXTRA_PACKAGES is set
	if [ -n "$COMPOSER_EXTRA_PACKAGES" ]; then
		echo "Installing additional composer packages: $COMPOSER_EXTRA_PACKAGES"
		# Note: COMPOSER_EXTRA_PACKAGES is intentionally not quoted to allow word splitting
		# This enables passing multiple package names separated by spaces
		# shellcheck disable=SC2086
		composer require $COMPOSER_EXTRA_PACKAGES --no-install --no-interaction --no-progress
		if [ $? -eq 0 ]; then
			echo "Running composer install to install packages without dev dependencies..."
			composer install --no-dev --no-interaction --no-progress --optimize-autoloader
			if [ $? -eq 0 ]; then
				echo "Successfully installed additional composer packages"
			else
				echo "Failed to install composer dependencies"
				exit 1
			fi
		else
			echo "Failed to add additional composer packages to composer.json"
			exit 1
		fi
	fi

	if grep -q ^DATABASE_URL= .env; then
		echo "Waiting for database to be ready..."
		ATTEMPTS_LEFT_TO_REACH_DATABASE=60
		until [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ] || DATABASE_ERROR=$(php bin/console dbal:run-sql -q "SELECT 1" 2>&1); do
			if [ $? -eq 255 ]; then
				# If the Doctrine command exits with 255, an unrecoverable error occurred
				ATTEMPTS_LEFT_TO_REACH_DATABASE=0
				break
			fi
			sleep 1
			ATTEMPTS_LEFT_TO_REACH_DATABASE=$((ATTEMPTS_LEFT_TO_REACH_DATABASE - 1))
			echo "Still waiting for database to be ready... Or maybe the database is not reachable. $ATTEMPTS_LEFT_TO_REACH_DATABASE attempts left."
		done

		if [ $ATTEMPTS_LEFT_TO_REACH_DATABASE -eq 0 ]; then
			echo "The database is not up or not reachable:"
			echo "$DATABASE_ERROR"
			exit 1
		else
			echo "The database is now ready and reachable"
		fi

		# Run the migrations automatically, unless it is disabled via the env variable DB_AUTOMIGRATE.
		# In contrast to the Apache based image this is enabled by default, as this image always migrated on startup
		if [ "${DB_AUTOMIGRATE:-true}" = "true" ]; then
			# The command returns a non-zero exit code, if there are migrations to execute
			if php bin/console doctrine:migrations:up-to-date --no-interaction; then
				echo "Database is up to date, no migrations necessary."
			else
				echo "Migrations available..."
				echo "Do backup of database..."

				# The container is not started if the backup fails, so that we never migrate without a backup
				mkdir -p uploads/.automigration-backup/
				php bin/console partdb:backup -n --database "uploads/.automigration-backup/backup-$(date +%Y-%m-%d_%H-%M-%S).zip"

				php bin/console doctrine:migrations:migrate --no-interaction
			fi
		fi
	fi

	# Create the file watched by FrankenPHP (see worker.Caddyfile), which is rewritten to restart the workers
	mkdir -p var/frankenphp
	touch var/frankenphp/frankenphp_restart.trigger
fi

exec docker-php-entrypoint "$@"