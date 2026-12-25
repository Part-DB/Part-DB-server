# Development

Two methods are available for setting up a development environment.
1. [Direct PHP environment](#direct-php-environment-setup)
2. [Docker based environment](#docker-based-environment-setup)

If you want to add a new entity type, see the checklist in [Adding a new entity type](#adding-a-new-entity-type).


# Direct PHP Environment Setup


For setting up a native PHP development environment, you will need to install PHP, Composer, a database server (MySQL or MariaDB) and yarn (which needs a Node.js environment).
* Copy `.env` to `.env.local` and change `APP_ENV` to `APP_ENV=dev`. That way you will get development tools (Symfony profiler) and other features that
  will simplify development.
* Run `composer install` (without -o) to install PHP dependencies and `yarn install` to install frontend dependencies.
* Run `yarn watch`. The program will run in the background and compile the frontend files whenever you change something in the CSS or TypeScript files.
* For running Part-DB, it is recommended to use [Symfony CLI](https://symfony.com/download).
  That way you can run a correctly configured webserver with `symfony serve`.


# Docker Based Environment Setup


This document describes how to set up a complete Docker-based development environment for Part-DB.


## Requirements

The following software is required:

* Docker
* Docker Compose
* Git

No local installation of PHP, Composer, Node.js, Yarn or a database server is required.

---

## Development Environment

The development environment consists of two Docker images:

* **Dockerfile** – the upstream production image used as the development base.
* **Dockerfile.dev** – a lightweight development image layered on top of the production image that provides:

    * Composer development support
    * Node.js and Yarn
    * Live frontend rebuilding
    * Development PHP configuration
    * Automatic permission handling for bind-mounted source code

The development environment uses:

* SQLite database
* Symfony development mode
* Webpack Encore live asset rebuilding (`yarn watch`)

All application source code remains on the host machine.

---

## Initial Setup

Clone the repository:

```bash
git clone https://github.com/Part-DB/Part-DB-server.git
cd Part-DB-server
```

### Visual Studio Code Dev Container

The first setup can take several minutes. When it finishes, open either:

```
http://localhost:8080/
https://localhost:8443/
```

The HTTPS endpoint uses a self-signed development certificate. Your browser will show a certificate warning until you explicitly accept the certificate or add it to your local trust store. The command-line Docker setup only exposes HTTP.

During the first database migration an administrator account is created. To retrieve its generated password, open a local terminal and inspect the setup service logs:

```bash
docker compose -f compose.dev.yaml \
    -f .devcontainer/compose.devcontainer.yaml logs setup
```

The automatic setup runs again when the Dev Container is rebuilt. Docker, Composer, and Yarn reuse their caches, and database migrations only apply migrations that have not already run.

### Command-line Setup

Build the upstream production base image:

```bash
docker build --file Dockerfile --tag partdb-local-dev-base .
```

Build the development image:

```bash
docker compose -f compose.dev.yaml build
```

Install Composer dependencies:

```bash
docker compose -f compose.dev.yaml run --rm partdb composer install
```

Verify that Symfony is correctly configured:

```bash
docker compose -f compose.dev.yaml run --rm partdb php bin/console about
```

The output should report:

```text
Environment    dev
Debug          true
```

Build the frontend assets:

```bash
docker compose -f compose.dev.yaml run --rm assets \
    sh -lc 'yarn install --network-timeout 600000 && yarn build'
```

Create the development database:

```bash
docker compose -f compose.dev.yaml run --rm partdb \
    php bin/console doctrine:migrations:migrate
```

During the initial migration an administrator account is created.

The output contains the generated password:

```text
[warning] The initial password for the "admin" user is: ********
```

Record this password for the initial login.

Start the development environment:

```bash
docker compose -f compose.dev.yaml up -d partdb assets
```

Confirm both services are running:

```bash
docker compose -f compose.dev.yaml ps
```

Inspect the application logs:

```bash
docker compose -f compose.dev.yaml logs --tail=100 partdb
```

Inspect the frontend build logs:

```bash
docker compose -f compose.dev.yaml logs --tail=100 assets
```

Open Part-DB in your workstation browser:

```
http://localhost:8080/
```

---

## Daily Development Workflow

Start the development environment:

```bash
docker compose -f compose.dev.yaml up -d
```

Restart the services:

```bash
docker compose -f compose.dev.yaml restart
```

Check service status:

```bash
docker compose -f compose.dev.yaml ps
```

Watch the application log:

```bash
docker compose -f compose.dev.yaml logs -f partdb
```

Watch the frontend asset compiler:

```bash
docker compose -f compose.dev.yaml logs -f assets
```

Stop the development environment:

```bash
docker compose -f compose.dev.yaml down
```

---

## Composer

Install or update PHP dependencies:

```bash
docker compose -f compose.dev.yaml run --rm partdb composer install
```

Run any Composer command:

```bash
docker compose -f compose.dev.yaml run --rm partdb \
    composer <command>
```

Examples:

```bash
docker compose -f compose.dev.yaml run --rm partdb \
    composer update

docker compose -f compose.dev.yaml run --rm partdb \
    composer require vendor/package
```

---

## Symfony Console

Run any Symfony command:

```bash
docker compose -f compose.dev.yaml run --rm partdb \ 
    php bin/console <command>
```

Examples:

```bash
docker compose -f compose.dev.yaml run --rm partdb \
    php bin/console cache:clear

docker compose -f compose.dev.yaml run --rm partdb \
    php bin/console about
```

---

## Frontend Development

The `assets` service runs `yarn watch` and automatically rebuilds frontend assets 
whenever CSS or TypeScript files change.

To monitor the asset compiler:

```bash
docker compose -f compose.dev.yaml logs -f assets
```

To perform a one-off production build:

```bash
docker compose -f compose.dev.yaml run --rm assets yarn build
```

---

## Testing

To run phpunit testing:

```bash
docker compose -f compose.dev.yaml run --rm partdb php bin/phpunit <test file>
```


To run code coverage test:

```bash
docker compose -f compose.dev.yaml run --rm \
    -e XDEBUG_MODE=coverage partdb php bin/phpunit --coverage-text \
    <test file>
```

Examples:

```bash
docker compose -f compose.dev.yaml run --rm partdb php bin/phpunit \
  tests/Services/ImportExportSystem/BOMImporterTest.php

docker compose -f compose.dev.yaml run --rm -e XDEBUG_MODE=coverage \
    partdb php bin/phpunit --coverage-text \
    tests/Services/ImportExportSystem/BOMImporterTest.php
```

---

## Database

The development environment uses SQLite.

The database is stored on the host at:

```
var/db/app.db
```

The database is **not** removed when containers are recreated.

Run migrations only when:

* creating a new development environment
* new Doctrine migrations have been added
* the SQLite database has been deleted

Run migrations:

```bash
docker compose -f compose.dev.yaml run --rm partdb \
    php bin/console doctrine:migrations:migrate
```

---

## Logs

Application logs:

```bash
docker compose -f compose.dev.yaml logs -f partdb
```

Frontend logs:

```bash
docker compose -f compose.dev.yaml logs -f assets
```

---

## Docker Images

The development environment uses two images.

### Base image

Built from the upstream Dockerfile:

```bash
docker build --file Dockerfile --tag partdb-local-dev-base .
```

This image only needs rebuilding when:

* the upstream Dockerfile changes
* PHP packages change
* system packages change

### Development image

Built from `Dockerfile.dev`:

```bash
docker compose -f compose.dev.yaml build
```

Rebuild this image after changing:

* `Dockerfile.dev`
* `compose.dev.yaml`
* `.docker/dev/`

---

## Troubleshooting

### Rebuild the development image

```bash
docker compose -f compose.dev.yaml build
docker compose -f compose.dev.yaml up -d --force-recreate
```

### View container logs

```bash
docker compose -f compose.dev.yaml logs -f partdb

docker compose -f compose.dev.yaml logs -f assets
```

### Remove containers

```bash
docker compose -f compose.dev.yaml down
```

### Clean generated files

```bash
rm -rf \
    vendor \
    node_modules \
    var/cache \
    var/log \
    var/db \
    var/share \
    public/build \
    public/bundles
```

The tracked files under `uploads/` and `public/media/` should not be removed.

---

## Notes

The Docker development environment intentionally differs from the native development workflow described in `CONTRIBUTING.md`.

Specifically:

* No `.env.local` file is required.
* Symfony configuration is supplied through Docker environment variables.
* No local PHP installation is required.
* No local Composer installation is required.
* No local Node.js or Yarn installation is required.
* No local database server is required.
* Live frontend rebuilding is provided automatically by the `assets` service.

---

# Adding a new entity type

This is a checklist of everything that has to be touched when a new entity type is added to Part-DB. Entities take part
in the application to different degrees, so the list is split into levels. Start at the top and stop at the level your
entity needs: a simple data entity only needs the first section, while a structural element like a category needs
nearly all of them.

The commit that turned part tags into entities of their own (`ba8dac572`, "Store the tags of parts as entities of their
own") is a complete real-world example covering most of the sections below.

Many integration points are derived automatically from the `#[EntityConfig]` attribute (see
[Pages, URLs and icons](#2-pages-urls-and-icons-entityconfig)), the Doctrine associations and the `ElementTypes` enum.
These are listed as "automatic" below, so you don't have to look for them.

## 1. Every entity

* **Entity class and repository** in `src/Entity/...`. Choose the base class by what the entity should support:
  * `AbstractDBElement`: just an ID.
  * `AbstractNamedDBElement`: adds a name and timestamps.
  * `AttachmentContainingDBElement`: adds attachments (e.g. `LabelProfile`).
  * `AbstractStructuralDBElement`: adds the tree structure, parameters and alternative names (e.g. `Currency`).
  * `AbstractPartsContainingDBElement`: a structural element that parts are assigned to (e.g. `Category`, `Tag`).
* **Doctrine migration** in `migrations/`, for both MySQL and SQLite/PostgreSQL like the existing migrations.
* **Element type**: add a case to `App\Services\ElementTypes` and an entry in its `CLASS_MAPPING` (child classes have to
  come before their parent classes). The enum value is the identifier of the type in the whole application.
* **Type label translations**: add `<value>.label` and `<value>.labelp` (singular and plural) to
  `translations/messages.en.xlf`. The keys are derived from the enum value, so no code change is needed for them.
  `ElementTypeNameGeneratorTest::testEveryElementTypeHasLabelTranslations` fails if they are missing.
  * Automatic: the `type_label()` / `type_label_p()` Twig functions, the `[value]` / `[[value]]` synonym placeholders
    (see `CONTRIBUTING.md`), the synonym settings and `entity_type()` in label templates.
* **Event log**: add a case to `App\Entity\LogSystem\LogTargetType` with the next free number and map it in `toClass()`.
  Also add a label for it in the target type filter of `App\Form\Filters\LogFilterType`.
* **Serializer type**: add `#[DiscriminatorMapType('x', class: AbstractDBElement::class)]` (from the Symfony serializer) to
  the entity. This is the type name used by the import/export and the API.

> [!WARNING]
> The values of the `LogTargetType` cases, the Doctrine discriminator maps and the serializer/API type names are stored
> in the database or are part of the public API. Never change or reuse an existing value; only add new ones.

## 2. Pages, URLs and icons (`#[EntityConfig]`)

Needed as soon as the entity has its own pages, attachments or parameters.

* Add `#[EntityConfig(routeBase: '...', icon: 'fa-...')]` to the entity class (`App\Entity\Attribute\EntityConfig`):
  * `routeBase`: the prefix of the routes of the entity (`<routeBase>_new`, `<routeBase>_edit`, ...).
  * `icon`: a Font Awesome (solid) icon like `fa-tag`.
  * `attachmentFolder`: only needed if uploaded attachments should not be stored in a folder named like the route base.
* Automatic, via `App\Services\EntitySystem\EntityConfigRegistry`:
  * URL generation with `EntityURLGenerator` and the `entity_url()` Twig function (info, edit, new, clone, delete and
    time travel URLs).
  * The icon in `helper.entity_icon()`, in the root node of the sidebar tree, in the tools tree and in the admin page
    header.
  * Attachment and parameter classes are detected from the Doctrine associations named `attachments` and `parameters`.

## 3. Attachments

Needed if the entity extends `AttachmentContainingDBElement` (directly or indirectly).

* Create `XAttachment extends Attachment` in `src/Entity/Attachments/` with `ALLOWED_ELEMENT_CLASS` and the `element`
  mapping (see `TagAttachment`).
* In the entity, map the `attachments` association (the name is required for the automatic detection) and the
  `master_picture_attachment` association.
* Register the attachment class in `Attachment::ORM_DISCRIMINATOR_MAP`.
* Add `#[DiscriminatorMapType('x_attachment', class: AbstractDBElement::class)]` and
  `#[DiscriminatorMapType('X', class: Attachment::class)]` to the attachment class. The latter is the `_type` used by the
  API, and should be the same as the API Platform short name of the owning entity.
* Automatic: the upload folder, the target type choices of the attachment list filter, the resolution of deleted
  attachments when undoing log entries, and attachment permissions (they are delegated to the owning element).

## 4. Parameters

Needed if the entity extends `AbstractStructuralDBElement`.

* Create `XParameter extends AbstractParameter` in `src/Entity/Parameters/` with `ALLOWED_ELEMENT_CLASS` and the
  `element` mapping (see `TagParameter`).
* In the entity, map the `parameters` association (the name is required for the automatic detection).
* Register the parameter class in the `#[ORM\DiscriminatorMap]` of `AbstractParameter` (next free number).
* Add `#[DiscriminatorMapType('X', class: AbstractParameter::class)]` to the parameter class. This is the `_type` used by
  the API, and should be the same as the API Platform short name of the owning entity.
* Add a branch for the parameter class to `App\Security\Voter\ParameterVoter` (permission used when no concrete
  element is known).
* Automatic: the parameter name autocomplete (`ParameterType` and the typeahead endpoint) and the resolution of deleted
  parameters when undoing log entries.

## 5. Alternative names

Needed if the entity extends `AbstractStructuralDBElement`.

* Create `XAlternativeName extends AbstractAlternativeName` in `src/Entity/AlternativeNames/` (see
  `TagAlternativeName`).
* Register it in the `#[ORM\DiscriminatorMap]` of `AbstractAlternativeName` (next free number).
* In the entity, map the `alternative_names` association to it.

## 6. Permissions

* Add a permission for the entity to `config/permissions.yaml` (copy an existing data structure entry like `tags`) and
  add translations for its label.
* Existing users and groups don't have the new permission yet. Bump `PermissionData::CURRENT_SCHEMA_VERSION` and add an
  `upgradeSchemaToVersionX()` method to `App\Services\UserSystem\PermissionSchemaUpdater`, which derives sensible values
  from existing permissions. Add a test for it to `PermissionSchemaUpdaterTest`.
* Add the permission to the presets in `App\Services\UserSystem\PermissionPresetsHelper`.
* Map the entity to the permission in `App\Security\Voter\StructureVoter::OBJ_PERM_MAP` (or write a voter of its own).

## 7. Admin page

Needed if the entity should be managed in the generic admin pages (like categories or footprints).

* Add `#[AdminCrud(...)]` to the entity class (`App\Entity\Attribute\AdminCrud`), usually with a `formClass` that
  extends `App\Form\AdminPages\BaseEntityAdminForm` (see `TagAdminForm`). Entity-specific behaviour (extra template
  variables, pre/post-save hooks) goes into an `AdminPageExtensionInterface` service set as `extensionClass`.
* Create the template `templates/admin/<routeBase>_admin.html.twig`, extending `admin/base_admin.html.twig`. The header
  (icon and plural type label) is generated automatically; override the `card_title_label` block to change its text.
* Add an entry to the "Edit" node in `App\Services\Trees\ToolsTreeBuilder::getEditNodes()`.
* Automatic: all admin routes (`App\Routing\AdminPageRouteLoader`), the controller (`AdminPageController`), export and
  import, and the admin sidebar tree.
* Tests: add the entity to the expected list in `AdminCrudRegistryTest` and add an admin page test extending
  `tests/Controller/AdminPages/AbstractAdminController.php`. Name the file `*Test.php`, otherwise PHPUnit doesn't run it.

## 8. Sidebar tree and part lists

Needed for structural elements that parts are assigned to and that should be selectable in the sidebar.

* `App\Controller\TreeController`: add the `tree_<name>` and `tree_<name>_root` routes.
* `templates/components/tree_macros.html.twig`: add the data source to the sidebar dropdown.
* `App\Settings\BehaviorSettings\SidebarItems`: add a case (and its label), and decide in `App\Twig\SidebarExtension`
  when it is visible.
* `App\Controller\PartListsController`: add the `part_list_<name>` route showing the parts of the element, and map it
  in `EntityURLGenerator::listPartsURL()`.
* Automatic: the tree content, its root node icon and the "new" link of the root node (`TreeViewGenerator`).

## 9. Optional integrations

* **REST API**: add `#[ApiResource]` (and the API Platform filters) to the entity, like `Category`. The API type names
  come from the `#[DiscriminatorMapType]` attributes of section 1, 3 and 4.
* **Label templates**: to allow methods of the entity in user-defined Twig label templates, add them to
  `ALLOWED_METHODS` in `App\Services\LabelSystem\SandboxedTwigFactory`.
* **Statistics page**: `App\Services\Tools\StatisticsHelper::getDataStructuresCount()` and
  `templates/tools/statistics/statistics.html.twig`.
* **Test fixtures**: add some instances to `App\DataFixtures\DataStructureFixtures`, so tests can use them.

## 10. Before finishing

Run the checks listed in `AGENTS.md`, in particular:

```bash
php bin/console doctrine:schema:validate --skip-sync
php bin/console translation:touch-catalog
composer phpstan
php -d xdebug.mode=off bin/phpunit
```
