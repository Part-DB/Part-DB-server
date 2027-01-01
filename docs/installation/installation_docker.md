---
title: Installation using Docker
layout: default
parent: Installation
nav_order: 2
---

# Installation of Part-DB via docker

Part-DB can be installed containerized via docker. This is the easiest way to get Part-DB up and running and works on
all platforms,
where docker is available (especially recommended for Windows and macOS).

{: .warning }
> The methods described here, configure PHP without HTTPS and therefore should only be used locally in a trusted
> network.
> If you want to expose Part-DB to the internet, you have to configure a reverse proxy with an SSL certificate!

It is recommended to install Part-DB on a 64-bit system, as the 32-bit version of PHP is affected by the
[Year 2038 problem](https://en.wikipedia.org/wiki/Year_2038_problem) and can not handle dates after 2038 correctly.

{: .info }
> The docker image was previously only available as `jbtronics/part-db1`. This name still works and receives the same
> updates and tags as `partdborg/part-db-apache`, so existing installations do not have to be changed. To switch to the
> new name, just replace the image name in your `docker-compose.yaml`.

## Available images

Part-DB is available as two different docker images, which contain the same Part-DB version and use the same tags
(e.g. `latest`, `3` or `master`):

| Image                       | Web server                                                    | Notes                                                                   |
|-----------------------------|---------------------------------------------------------------|-------------------------------------------------------------------------|
| `partdborg/part-db-apache`  | Apache with PHP-FPM                                           | The image used in the examples on this page                             |
| `partdborg/part-db`         | [FrankenPHP](https://frankenphp.dev/) (based on Caddy)        | Much faster, as Part-DB is kept in memory, and can provide HTTPS itself |

The images use different paths inside the container, so you can not just replace the image name to switch between them.
See [FrankenPHP based image](#frankenphp-based-image) for how to use the FrankenPHP image.

{: .note }
> The examples use the `3` tag, which follows all releases of the 3.x series, but will never jump to a new major
> version (which can contain breaking changes and needs manual migration steps) on its own. `latest` always points to the
> newest release, including future major versions. You can also pin an exact version (e.g. `3.0.0`) or a minor series
> (e.g. `3.0`).

## `docker compose`

`docker compose` configures the needed images and automatically creates the needed containers and volumes.

1. Install docker as described under https://docs.docker.com/compose/install/
2. Create a folder where the Part-DB data should live
3. Create a file named `docker-compose.yaml` with the following content:

```yaml
services:
  partdb:
    container_name: partdb
    # By default Part-DB will be running under Port 8080, you can change it here
    ports:
      - '8080:80'
    volumes:
      # By default
      - ./uploads:/var/www/html/uploads
      - ./public_media:/var/www/html/public/media
      - ./db:/var/www/html/var/db
    restart: unless-stopped
    image: partdborg/part-db-apache:3
    environment:
      # Put SQLite database in our mapped folder. You can configure some other kind of database here too.
      - DATABASE_URL=sqlite:///%kernel.project_dir%/var/db/app.db
      # In docker env logs will be redirected to stderr
      - APP_ENV=docker
      # Secret key used to sign cookies and CSRF tokens. MUST be changed to a unique random value before going live!
      # Generate one with: openssl rand -hex 32
      - APP_SECRET=CHANGE_ME

      # Uncomment this, if you want to use the automatic database migration feature. With this you have you do not have to
      # run the doctrine:migrations:migrate commands on installation or upgrade. A database backup is written to the uploads/
      # folder (under .automigration-backup), so you can restore it, if the migration fails. Only the 10 newest backups are kept.
      # This feature is currently experimental, so use it at your own risk!
      # - DB_AUTOMIGRATE=true

      # You can configure Part-DB using environment variables
      # Below you can find the most essential ones predefined
      # However you can add any other environment configuration you want here
      # See .env file for all available options or https://docs.part-db.de/configuration.html
      # !!! Do not use quotes around the values, as they will be interpreted as part of the value and this will lead to errors !!!

      # The language to use serverwide as default (en, de, ru, etc.)
      - DEFAULT_LANG=en
      # The default timezone to use serverwide (e.g. Europe/Berlin)
      - DEFAULT_TIMEZONE=Europe/Berlin
      # The currency that is used inside the DB (and is assumed when no currency is set). This can not be changed later, so be sure to set it the currency used in your country
      - BASE_CURRENCY=EUR
      # The name of this installation. This will be shown as title in the browser and in the header of the website
      - INSTANCE_NAME=Part-DB

      # Allow users to download attachments to the server by providing an URL
      # This could be a potential security issue, as the user can retrieve any file the server has access to (via internet)
      - ALLOW_ATTACHMENT_DOWNLOADS=0
      # Use gravatars for user avatars, when user has no own avatar defined
      - USE_GRAVATAR=0

      # Override value if you want to show a given text on homepage.
      # When this is empty the content of config/banner.md is used as banner
      #- BANNER=This is a test banner<br>with a line break
    
      # If you use a reverse proxy in front of Part-DB, you must configure the trusted proxies IP addresses here (see reverse proxy documentation for more information):
      # - TRUSTED_PROXIES=127.0.0.0/8,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16

      # To prevent HTTP Host header attacks, set this to a regex matching all host names Part-DB should be reachable under.
      # By default (unset) Part-DB accepts requests for any host name, which is not recommended for production use.
      # IMPORTANT: Unlike in .env files, the value here must NOT be wrapped in quotes.
      # - TRUSTED_HOSTS=^(part-db\.example\.invalid)$

      # If you need to install additional composer packages (e.g., for specific mailer transports), you can specify them here:
      # The packages will be installed automatically when the container starts
      # - COMPOSER_EXTRA_PACKAGES=symfony/mailgun-mailer symfony/sendgrid-mailer
```

4. Customize the settings by changing the environment variables (or adding new ones). See [Configuration]({% link
   configuration.md %}) for more information.
5. Make sure to change the `APP_SECRET` variable to a unique random value (32 characters). You can generate one with the following command:
```bash
openssl rand -hex 32
```
6. Uncomment and set the `TRUSTED_HOSTS` variable to a regex matching the host name(s) Part-DB should be reachable under
   (e.g. `^(part-db\.example\.invalid)$`), to prevent HTTP Host header attacks. Note that, unlike in `.env` files, the
   value must **not** be quoted in `docker-compose.yaml`. See [Configuration]({% link configuration.md %})
   for more information.
7. Inside the folder, run

```bash
   docker compose up -d
```    

{: .warning }
> If you run a root console inside the docker container, and wanna execute commands on the webserver behalf, be sure to use `sudo -E` command (with the `-E` flag) to preserve env variables from the current shell.
> Otherwise Part-DB console might use the wrong configuration to execute commands.


8. Create the initial database with

 ```bash
docker exec --user=www-data partdb php bin/console doctrine:migrations:migrate
 ```

and watch for the password output

9. Part-DB is available under `http://localhost:8080` and you can log in with the username `admin` and the password shown
   before

The docker image uses a SQLite database and all data (database, uploads, and other media) is put into folders relative to
the `docker-compose.yml`.

### MariaDB

If you want to use a database server instead of SQLite, MariaDB is recommended over MySQL, as it supports
[natural sorting]({% link installation/choosing_database.md %}#natural-sorting) natively (so that e.g. `R2` is sorted before
`R10`). You can use the following `docker-compose.yaml`, and follow the steps from above:

{: .warning }
> You have to replace the values for MARIADB_ROOT_PASSWORD and MARIADB_PASSWORD with your own passwords!!
> You have to change MARIADB_PASSWORD in the database section and for the DATABASE_URL in the partdb section.
> Generate a random string for APP_SECRET.

```yaml
services:
  partdb:
    container_name: partdb
    # By default Part-DB will be running under Port 8080, you can change it here
    ports:
      - '8080:80'
    volumes:
      # By default
      - ./uploads:/var/www/html/uploads
      - ./public_media:/var/www/html/public/media
      - ./db:/var/www/html/var/db
    restart: unless-stopped
    image: partdborg/part-db-apache:3
    depends_on:
      - database
    environment:
      # Replace SECRET_USER_PASSWORD with the value of MARIADB_PASSWORD from below
      - DATABASE_URL=mysql://partdb:SECRET_USER_PASSWORD@database:3306/partdb

      # Secret key used to sign cookies. MUST be changed to a unique random value before going live!
      # Generate one with: openssl rand -hex 32
      - APP_SECRET=CHANGE_ME
    
      # In docker env logs will be redirected to stderr
      - APP_ENV=docker
      
      # Uncomment this, if you want to use the automatic database migration feature. With this you do not have to
      # run the doctrine:migrations:migrate commands on installation or upgrade. A database backup is written to the uploads/
      # folder (under .automigration-backup), so you can restore it, if the migration fails. Only the 10 newest backups are kept.
      # This feature is currently experimental, so use it at your own risk!
      # - DB_AUTOMIGRATE=true

      # You can configure Part-DB using the webUI or environment variables
      # However you can add any other environment configuration you want here
      # See .env file for all available options or https://docs.part-db.de/configuration.html

      # Override value if you want to show a given text on homepage.
      # When this is commented out the webUI can be used to configure the banner
      #- BANNER=This is a test banner<br>with a line break

      # To prevent HTTP Host header attacks, set this to a regex matching all host names Part-DB should be reachable under.
      # By default (unset) Part-DB accepts requests for any host name, which is not recommended for production use.
      # IMPORTANT: Unlike in .env files, the value here must NOT be wrapped in quotes.
      # - TRUSTED_HOSTS=^(part-db\.example\.invalid)$

      # If you need to install additional composer packages (e.g., for specific mailer transports), you can specify them here:
      # - COMPOSER_EXTRA_PACKAGES=symfony/mailgun-mailer symfony/sendgrid-mailer

  database:
    container_name: partdb_database
    image: mariadb:11.8
    restart: unless-stopped
    environment:
      # Change this Password
      MARIADB_ROOT_PASSWORD: SECRET_ROOT_PASSWORD
      MARIADB_DATABASE: partdb
      MARIADB_USER: partdb
      MARIADB_PASSWORD: SECRET_USER_PASSWORD
    # Uncomment the following line if you need to access your MariaDB database from outside of docker (e.g. for debugging), normally you should leave that disabled
    #ports:
    #  - '4306:3306'
    volumes:
      - ./mariadb:/var/lib/mysql

```

{: .warning }
> If you already use the `mysql:8.0` image from an older version of this guide, do **not** just replace the image name.
> MariaDB can not use the data folder of MySQL 8.0, so you have to export your database and import it into a new, empty
> MariaDB container. MySQL still works with Part-DB, but MySQL 8.0 does not receive security updates anymore since April 2026.

### Installing additional composer packages

If you need to use specific mailer transports or other functionality that requires additional composer packages, you can 
install them automatically at container startup using the `COMPOSER_EXTRA_PACKAGES` environment variable.

For example, if you want to use Mailgun as your email provider, you need to install the `symfony/mailgun-mailer` package.
Add the following to your `docker-compose.yaml` environment section:

```yaml
environment:
  - COMPOSER_EXTRA_PACKAGES=symfony/mailgun-mailer
  - MAILER_DSN=mailgun+api://API_KEY:DOMAIN@default
```

You can specify multiple packages by separating them with spaces:

```yaml
environment:
  - COMPOSER_EXTRA_PACKAGES=symfony/mailgun-mailer symfony/sendgrid-mailer
```

{: .info }
> The packages will be installed when the container starts. This may increase the container startup time on the first run.
> The installed packages will persist in the container until it is recreated.

Common mailer packages you might need:
- `symfony/mailgun-mailer` - For Mailgun email service
- `symfony/sendgrid-mailer` - For SendGrid email service  
- `symfony/brevo-mailer` - For Brevo (formerly Sendinblue) email service
- `symfony/amazon-mailer` - For Amazon SES email service
- `symfony/postmark-mailer` - For Postmark email service

### Update Part-DB

You can update Part-DB by pulling the latest image and restarting the container.
Then you have to run the database migrations again

```bash
docker compose pull
docker compose up -d
docker exec --user=www-data partdb php bin/console doctrine:migrations:migrate
```

### Automatic updates via Watchtower (Web UI)

Part-DB supports triggering Docker container updates directly from the web interface using [Watchtower](https://github.com/nicholas-fedor/watchtower).
When configured, administrators can check for and apply updates from the **System > Update Manager** page.

{: .info }
> The original `containrrr/watchtower` project is no longer maintained (last release November 2023). These docs use the actively maintained community fork at [`nicholas-fedor/watchtower`](https://github.com/nicholas-fedor/watchtower), which is drop-in compatible with the original HTTP API.

To enable this feature, add a Watchtower service to your `docker-compose.yaml` and configure the connection:

```yaml
services:
  partdb:
    container_name: partdb
    image: partdborg/part-db-apache:3
    labels:
      - com.centurylinklabs.watchtower.enable=true
    environment:
      # ... your existing environment variables ...

      # Watchtower integration for web-based updates
      - WATCHTOWER_API_URL=http://watchtower:8080
      - WATCHTOWER_API_TOKEN=your-secret-token
    # ... your existing ports/volumes ...

  watchtower:
    image: ghcr.io/nicholas-fedor/watchtower:latest
    container_name: watchtower
    restart: unless-stopped
    volumes:
      - /var/run/docker.sock:/var/run/docker.sock
    environment:
      - WATCHTOWER_HTTP_API_UPDATE=true
      - WATCHTOWER_HTTP_API_TOKEN=your-secret-token
      - WATCHTOWER_LABEL_ENABLE=true
      - WATCHTOWER_CLEANUP=true
```

{: .important }
> Replace `your-secret-token` with a strong, unique token. The same token must be set in both the Part-DB (`WATCHTOWER_API_TOKEN`) and Watchtower (`WATCHTOWER_HTTP_API_TOKEN`) environment variables.

{: .info }
> `WATCHTOWER_LABEL_ENABLE=true` ensures Watchtower only manages containers with the `com.centurylinklabs.watchtower.enable=true` label, preventing it from updating other containers on the same host.

Once configured, the Update Manager page will show the Watchtower connection status and provide an **Update via Watchtower** button when a new version is available. Clicking it triggers Watchtower to pull the latest image and recreate the Part-DB container automatically.

## FrankenPHP based image

The `partdborg/part-db` image uses [FrankenPHP](https://frankenphp.dev/) instead of Apache and PHP-FPM, and is **much
faster** than the Apache based image. With PHP-FPM, Part-DB has to be started again for every single request: the framework
is booted and all needed services are created, before the actual work begins. FrankenPHP runs in worker mode instead, where
Part-DB is started only once and then stays in memory to handle many requests. This removes the startup time from every
request, so that pages, tables and API requests respond noticeably quicker.

How much you gain depends on your system and the page. Time spent on database queries stays the same, so pages which are
slow because of a very large database or a slow database server benefit less.

Follow the [`docker compose` steps](#docker-compose) from above, but use the following `docker-compose.yaml`:

```yaml
services:
  partdb:
    container_name: partdb
    # By default Part-DB will be running under Port 8080, you can change it here
    ports:
      - '8080:80'
    volumes:
      # The paths inside the container are different from the ones of the Apache based image!
      - ./uploads:/app/uploads
      - ./public_media:/app/public/media
      - ./db:/app/var/db
    restart: unless-stopped
    image: partdborg/part-db:3
    environment:
      # Serve Part-DB via HTTP on port 80 for all host names. See below for how to use HTTPS.
      - SERVER_NAME=:80
      # Put SQLite database in our mapped folder. You can configure some other kind of database here too.
      - DATABASE_URL=sqlite:///%kernel.project_dir%/var/db/app.db
      # In docker env logs will be redirected to stderr
      - APP_ENV=docker
      # Secret key used to sign cookies and CSRF tokens. MUST be changed to a unique random value before going live!
      # Generate one with: openssl rand -hex 32
      - APP_SECRET=CHANGE_ME

      # Database migrations are executed automatically on startup. Uncomment this, if you want to run them yourself
      # - DB_AUTOMIGRATE=false

      # All other environment variables from the examples above can be used here too
```

{: .important }
> Your data must be mapped to the folders below `/app`. If you use the `/var/www/html` paths of the Apache based image,
> your data is not saved in the mapped folders, and is lost when the container is recreated.

### Differences to the Apache based image

* **Paths**: Part-DB is located in `/app` instead of `/var/www/html`.
* **Database migrations**: The database is created and migrated automatically when the container starts, so you can skip
  the `doctrine:migrations:migrate` steps on installation and updates. Before existing databases are migrated, a backup is
  written to `uploads/.automigration-backup/` (only the 10 newest backups are kept). If the backup fails, the migration is not executed and the container
  stops. Set `DB_AUTOMIGRATE=false` to disable the automatic migration.
* **Initial password**: The password of the `admin` user is printed to the container log on the first start. You can show it
  with `docker compose logs partdb`.
* **File permissions**: Part-DB runs as `www-data` (UID 33), like in the Apache based image. The container changes the owner of
  the mounted folders on startup. If this is not possible (e.g. on some network shares), you have to ensure that this
  user can write to them.

### HTTPS

If you set `SERVER_NAME` to a domain name, the image provides HTTPS and requests a certificate from Let's Encrypt
automatically. For this the domain must point to your server, and the ports 80 and 443 must be reachable from the
internet:

```yaml
services:
  partdb:
    # ... your existing options ...
    ports:
      - '80:80'
      - '443:443'
      - '443:443/udp'
    volumes:
      # ... your existing volumes ...

      # The certificates are stored here
      - ./caddy_data:/data
      - ./caddy_config:/config
    environment:
      # ... your existing environment variables ...
      - SERVER_NAME=part-db.example.invalid
      - DEFAULT_URI=https://part-db.example.invalid/
```

If you do not set `SERVER_NAME`, it defaults to `localhost` and uses a self-signed certificate, so Part-DB is only
reachable via `https://localhost`. If you use a [reverse proxy]({% link installation/reverse-proxy.md %}) which handles
HTTPS, keep `SERVER_NAME=:80`.

### Switch from the Apache based image

1. Make a backup of your database and data folders.
2. Stop the container with `docker compose down`.
3. Change the image to `partdborg/part-db`, replace `/var/www/html` with `/app` in all volumes and add `SERVER_NAME=:80` to
   the environment variables.
4. If `DATABASE_URL` contains an absolute path below `/var/www/html`, adjust it too. Paths using `%kernel.project_dir%` can
   stay unchanged.
5. Start the container with `docker compose up -d`. Pending database migrations are executed automatically.

## Direct use of docker image

You can use the `partdborg/part-db-apache:master` image directly. You have to expose port 80 to a host port and configure
volumes for `/var/www/html/uploads` and `/var/www/html/public/media`.

If you want to use SQLite database (which is default), you have to configure Part-DB to put the database file in a
mapped volume via the `DATABASE_URL` environment variable.
For example, if you set `DATABASE_URL=sqlite:///%kernel.project_dir%/var/db/app.db` then you will have to map
the `/var/www/html/var/db/` folder to the docker container (see `docker-compose.yaml` for example).

You also have to create the database as described above in step 4.

## Compression

The Part-DB docker image compresses responses with Brotli or gzip out of the box (depending on what the browser
supports), so you do not have to configure anything for it. If you use a reverse proxy in front of the container, it
does not need to compress the responses again.

## Running console commands

You can run the console commands described in README by
executing `docker exec --user=www-data -it partdb bin/console [command]`

{: .warning }
> If you run a root console inside the container, and wanna execute commands on the webserver behalf, be sure to use `sudo -E` command (with the `-E` flag) to preserve env variables from the current shell.
> Otherwise Part-DB console might use the wrong configuration to execute commands.

## Troubleshooting

*Login is not possible. Login page is just reloading and no error message is shown or something like "CSFR token invalid"*:

Clear all cookies in your browser or use an incognito tab for Part-DB.
This is related to the fact that Part-DB can not set cookies via HTTP after some webpages have set cookies before under
localhost via HTTPS. This is a security mechanism of the browser and can not be bypassed by Part-DB.
