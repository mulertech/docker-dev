
# MulerTech Docker-dev

[![Latest Version on Packagist](https://img.shields.io/packagist/v/mulertech/docker-dev.svg?style=flat-square)](https://packagist.org/packages/mulertech/docker-dev)
[![GitHub PHPStan Action Status](https://img.shields.io/github/actions/workflow/status/mulertech/docker-dev/phpstan.yml?branch=main&label=phpstan&style=flat-square)](https://github.com/mulertech/docker-dev/actions/workflows/phpstan.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/mulertech/docker-dev.svg?style=flat-square)](https://packagist.org/packages/mulertech/docker-dev)


The **MulerTech Docker-dev** package provides complete Docker-based development environments for web projects with a modular, composable architecture (Apache, MySQL/PostgreSQL/PostGIS, Symfony, Redis, MailPit, Ollama, Valhalla, Photon...) and includes integrated testing capabilities.

## Description

This package simplifies web development by providing pre-configured Docker environments for different project types. It uses a **modular system** where each service (database, cache, mail...) is an independent module that can be freely combined. It includes integrated testing tools (PHPUnit, PHPStan, PHP-CS-Fixer) that work seamlessly within the containerized environment.

## Prerequisites

### For PHP Projects
- Docker
- PHP
- Composer

### For Static HTML/CSS/JS Projects
- Docker only

## Installation

### For PHP Projects (Symfony, Apache-MySQL, Apache-Simple)

1. Include the package as a dev dependency with Composer :

    ```sh
    composer require --dev mulertech/docker-dev
    ```

### For Static HTML/CSS/JS Projects (Apache-HTML)

Since static projects don't use PHP or Composer, the modular system (`mtdocker`) is not available. A standalone template is provided with two setup options:

#### Option 1: Quick Setup with Install Script (Recommended)

```sh
# Download and run the installation script in the project directory
curl -sSL https://raw.githubusercontent.com/mulertech/docker-dev/main/install-apache-html.sh | bash
```

This script will:
- Download all necessary Docker files (`Dockerfile`, `docker-compose.yml`, `.env`)
- Auto-configure environment variables (USER_ID, GROUP_ID, unique ports)
- Create a sample `index.html` file (if none exists)
- Provide ready-to-use Docker environment

It installs nothing when the directory already holds a `Dockerfile`, a `docker-compose.yml` or a `.env`: move or delete them first.

#### Option 2: Manual Setup

1. Download the standalone template files from [`templates/apache-html/`](https://github.com/mulertech/docker-dev/tree/main/templates/apache-html)
2. Copy the 3 files to your project root:
   - `Dockerfile`
   - `compose.yml`
   - `.env.example` (rename to `.env` and adjust USER_ID, GROUP_ID, APACHE_PORT)
3. Run the Docker environment:
   ```sh
   docker compose up -d
   ```

## PHP Sandbox

A lightweight PHP sandbox mode for quick experimentation, learning, or exams. Uses a minimal `php:cli-alpine` Docker image (~30 MB) that starts in about 1 second.

### Getting Started with VS Code

```sh
git clone https://github.com/mulertech/docker-dev.git && cd docker-dev && ./mtdocker sandbox && code .
```

### Getting Started with PHPStorm

```sh
git clone https://github.com/mulertech/docker-dev.git && cd docker-dev && ./mtdocker sandbox && phpstorm .
```

This single command clones the repository, initializes the sandbox environment, executes `sandbox.php` in a Docker container, and opens your IDE. A `sandbox.php` file is created at the project root with `dump()` and `dd()` helper functions ready to use.

Edit `sandbox.php`, then run:

```sh
./run
```

### Available Helper Functions

- `dump($var)` — Pretty-prints a variable with type and color formatting (ANSI for CLI, HTML for web).
- `dd($var)` — Dump and die.

## Development logs

Bringing the stack up rotates `var/log/*.log` when a log was last written on an earlier day, or
when it exceeds a size ceiling. `dev.log` becomes `dev.log.1`, overwriting the previous
generation: one day of history is kept, nothing is deleted.

A running stack is left untouched by every other command, so bringing it up is the gesture that
opens a working session, and what a previous day wrote is no longer what anyone reads. Running
`up` again the same day leaves the running log alone.

The ceiling covers the other case, a single day verbose enough to reach hundreds of megabytes on
its own. It defaults to 50 MB and is set per project:

```dotenv
# .mtdocker/.env
LOG_ROTATE_MAX_MB=50   # 0 disables the ceiling, daily rotation still applies
```

## Usage

### Development Environment (Modular System)

**🚀 Zero-Configuration Mode:** No setup required. Just run any command and the environment is automatically created based on your `composer.json`:

```sh
./vendor/bin/mtdocker up -d
./vendor/bin/mtdocker test
./vendor/bin/mtdocker phpstan
```

The system detects your project type (Symfony, database, AI/RAG packages...) and activates the appropriate modules automatically.

**Manual initialization:** If you want to control which modules are activated, use `init` with a comma-separated list:

```sh
# Auto-detect modules
./vendor/bin/mtdocker init

# Or choose specific modules
./vendor/bin/mtdocker init frankenphp,symfony,postgres,mailpit,adminer
./vendor/bin/mtdocker init frankenphp,postgres,adminer
./vendor/bin/mtdocker init frankenphp

# View active modules
./vendor/bin/mtdocker modules
```

### Managing Your Development Environment

```sh
# Start your development environment
./vendor/bin/mtdocker up -d

# Stop your environment
./vendor/bin/mtdocker down

# Check environment status (never starts nor stops the stack)
./vendor/bin/mtdocker ps

# Update the Docker images (PHP, database, Redis...)
./vendor/bin/mtdocker update-images
```

`up` and `down` exit with the code of Docker Compose when the containers fail to start or stop, and `up -d` with 1 when they start but the first-time setup is incomplete. The other commands (`test`, `composer`, `symfony`, `sandbox`...) start a stopped stack themselves: when it fails to start, they exit with its code without running. `all` and `all-ai` start and stop it once for the whole series, and exit with 1 without running any check when the first-time setup is incomplete.

### Updating the Docker Images

A tag such as `php8.4` or `postgres:16` receives every patch release, but Docker keeps the image it has already downloaded. `mtdocker update-images`:

1. compares each image of the stack with its registry, without downloading anything;
2. downloads the service images that have a new version, and rebuilds the web image when its PHP or Apache base has one;
3. recreates the containers concerned when the stack is running (a stopped stack stays stopped);
4. removes the images it has just replaced, and only those. One that a container of another project still uses, or that has another tag, is kept and named.

Volumes, and so databases, are kept. The versions stay within the tags of the stack: PHP 8.4 moves to the latest 8.4, never to 8.5.

An image that cannot be checked (offline, registry quota reached) is named, the others are updated, and the command exits with 1. Composer is refreshed along with the web image; a new version of Composer alone does not trigger a rebuild.

### PhpStorm Project Setup

Points PhpStorm at the project's Docker image, so tests, Composer and PHP inspections run through the container instead of a local PHP:

```sh
./vendor/bin/mtdocker phpstorm
```

It writes the project's own `.idea` files — the Docker interpreter and its volume binding, the PHP language level read from `composer.json`, PHPUnit with the configuration file and autoloader as seen from inside the container, and PHPStan and PHP CS Fixer, when `vendor/bin` holds them, run through the interpreter from their container path. The interpreter is named after the image (`<project-name>-web:latest`) and attached to the IDE's Docker server, so nothing has to be picked in a dialog.

For a Symfony stack with a database module, it also writes `.env.test.local`. The container PhpStorm starts stands outside Docker Compose: it has neither the stack's network, nor its variables, nor its mounted secrets. The file gives Symfony a connection it can reach — `DATABASE_HOST=host.docker.internal`, the port the stack publishes, and `DATABASE_PASSWORD_FILE` pointing at `.mtdocker/secrets/db_password` through the project mount, the file the stack mounts as a secret. `doctrine.yaml` therefore reads the password from `DATABASE_PASSWORD_FILE` in every environment, tests included: inside the stack the variable comes from the compose file, which takes precedence over `.env.test.local`, so test migrations run in a fresh clone or worktree without this file. `mtdocker init` removes a `when@test` override of the password read from `DATABASE_PASSWORD`, which the stack never sets. Each later `mtdocker init` rewrites it, so it follows a port change; a `.env.test.local` the package did not write is never touched.

The command refuses to write a half-working configuration: it names the missing piece when no module carries PHP, when the image is not built yet, when no PHPUnit configuration file is present, when `composer.json` declares no PHP version, or when a `.env.test.local` it did not write is in the way.

**With the project open in the IDE, finish with `File | Reload All from Disk`.** PhpStorm rereads `php.xml` on its own, but the interpreter *selection* lives in `workspace.xml`, which it only rereads on demand — and quitting instead of reloading writes its in-memory copy back over that selection. Nothing to do when the project is closed.

### Testing and Code Quality Tools

Integrated testing tools work seamlessly within your development environment:

#### Running the tests

To run the tests, use the following command:

```sh
./vendor/bin/mtdocker test [arguments...]
```

You can pass any additional arguments to PHPUnit:

```sh
# Run specific test class
./vendor/bin/mtdocker test --filter=MyTestClass

# Run with verbose output
./vendor/bin/mtdocker test --verbose

# Run specific test method
./vendor/bin/mtdocker test --filter=MyTestClass::testMyMethod
```

To run the tests with code coverage, use the following command:

```sh
./vendor/bin/mtdocker test-coverage
```

The code coverage report will be generated in the `./.phpunit.cache/coverage` folder.

To get a plain text coverage report with code coverage (AI-optimized output):

```sh
./vendor/bin/mtdocker test-coverage-ai
```

The coverage report will be displayed directly in the terminal as plain text without colors, progress bar, or skipped/incomplete test noise.

The FrankenPHP server runs with `pcov` disabled, because an active `pcov` crashes it under load. The `test*` commands enable it for PHPUnit. To run PHPUnit yourself inside the container with coverage, use `php -d pcov.enabled=1 vendor/bin/phpunit`.

These commands will:
- Check if the Docker container is running.
- If the container is not running, it will be started.
- Run the PHPUnit tests in the container with all provided arguments.
- Stop the container if it was not running before the tests were executed.

### Running phpstan

To run phpstan, use the following command:

```sh
./vendor/bin/mtdocker phpstan [arguments...]
```

You can pass any additional arguments to phpstan:

```sh
# Run with custom memory limit
./vendor/bin/mtdocker phpstan analyse --memory-limit=2G

# Generate baseline
./vendor/bin/mtdocker phpstan analyse --generate-baseline
```

This command will:
- Check if the Docker container is running.
- If the container is not running, it will be started.
- Run phpstan in the container with all provided arguments.
- Stop the container if it was not running before phpstan was executed.

### Running php-cs-fixer

To run php-cs-fixer, use the following command:

```sh
./vendor/bin/mtdocker cs-fixer [arguments...]
```

You can pass any additional arguments to php-cs-fixer:

```sh
# Fix specific files
./vendor/bin/mtdocker cs-fixer fix src/MyClass.php

# Check only (dry-run)
./vendor/bin/mtdocker cs-fixer fix --dry-run
```

This command will:
- Check if the Docker container is running.
- If the container is not running, it will be started.
- Run php-cs-fixer in the container with all provided arguments.
- Stop the container if it was not running before php-cs-fixer was executed.

### AI Agent Commands

A set of commands optimized for use by AI agents: minimal output, no ANSI colors, no progress bars, machine-readable formats where applicable.

#### test-ai

Runs PHPUnit showing only failures, errors, deprecations, notices and warnings — suppresses progress bar, skipped and incomplete tests:

```sh
./vendor/bin/mtdocker test-ai [arguments...]
```

Additional PHPUnit arguments are supported:

```sh
# Run a specific test class
./vendor/bin/mtdocker test-ai --filter=MyTestClass

# Run a specific test method
./vendor/bin/mtdocker test-ai --filter=MyTestClass::testMyMethod
```

#### test-coverage-ai

Runs PHPUnit with a plain text coverage report, same noise suppression as `test-ai`:

```sh
./vendor/bin/mtdocker test-coverage-ai
```

#### phpstan-ai

Runs PHPStan with JSON output and no progress bar — directly parsable by an agent:

```sh
./vendor/bin/mtdocker phpstan-ai [arguments...]
```

#### cs-fixer-ai

Runs PHP CS Fixer silently (applies fixes, JSON report, no ANSI, no progress bar):

```sh
./vendor/bin/mtdocker cs-fixer-ai [arguments...]
```

#### all-ai

Runs `cs-fixer-ai`, `test-ai` and `phpstan-ai` in sequence, then two extra checks:

- `composer audit --format=summary` — security advisories, condensed to a severity summary (run `mtdocker composer audit` for the detailed report)
- `php bin/console doctrine:schema:validate --env=test` — only when the project is a Symfony application using Doctrine ORM: a bundle, which has no `bin/console`, is skipped

Each step is framed by `=== <step> ===` and `=== <step>: exit <code> ===`, so a failing step can be told apart without parsing its report. The command exits with the code of the first failing step.

```sh
./vendor/bin/mtdocker all-ai
```

#### ps-ai

Returns Docker Compose container status as JSON, one object per line. It neither starts nor stops the stack: an empty output means that no container is running, and a failed query exits with its own code.

```sh
./vendor/bin/mtdocker ps-ai
```

### Composer Commands

You can run Composer commands directly in the Docker container:

```sh
# Install dependencies
./vendor/bin/mtdocker composer install

# Update dependencies
./vendor/bin/mtdocker composer update

# Require a new package
./vendor/bin/mtdocker composer require vendor/package

# Remove a package
./vendor/bin/mtdocker composer remove vendor/package

# Any other Composer command
./vendor/bin/mtdocker composer [command] [arguments...]
```

This command will:
- Check if the Docker container is running.
- If the container is not running, it will be started.
- Run `composer [command]` in the container with all provided arguments.
- Stop the container if it was not running before the command was executed.

### Symfony Console Commands (Symfony projects only)

For Symfony projects, you can run console commands directly in the container:

```sh
# Create a new entity
./vendor/bin/mtdocker symfony make:entity MyEntity

# Run database migrations
./vendor/bin/mtdocker symfony doctrine:migrations:migrate

# Clear cache
./vendor/bin/mtdocker symfony cache:clear

# Any other Symfony console command
./vendor/bin/mtdocker symfony [command] [arguments...]
```

This command will:
- Check that your project is a Symfony project.
- Check if the Docker container is running.
- If the container is not running, it will be started.
- Run `php bin/console [command]` in the container with all provided arguments.
- Stop the container if it was not running before the command was executed.

### Running all the checks

To run php-cs-fixer, phpunit, phpstan, the Doctrine schema validation and the security audit of the dependencies, use the following command:

```sh
./vendor/bin/mtdocker all
```

This command will:
- Check if the Docker container is running.
- If the container is not running, it will be started.
- Run php-cs-fixer, phpunit and phpstan in the container, each one even if the previous one failed.
- Run `php bin/console doctrine:schema:validate` on the development database, only when the project is a Symfony application using Doctrine ORM. `all-ai` validates the test database instead.
- Run `composer audit`: a security advisory makes the command fail.
- Exit with the code of the first check that failed.
- Stop the container after the last check if it was not running before the first one.

For an AI-optimized version of this full pipeline, use:

```sh
./vendor/bin/mtdocker all-ai
```

### Advanced Configuration

#### Getting the project name

To get the project name used for Docker Compose (useful for PHPStorm configuration), use the following command:

```sh
./vendor/bin/mtdocker name
```

This command will output the project name that should be used in the `COMPOSE_PROJECT_NAME` environment variable when configuring PHPStorm.

#### Getting the application link

To get the clickable link to access your application, use the following command:

```sh
./vendor/bin/mtdocker link
```

This command will display a clickable link to your application (e.g., http://localhost:8080).

### Available Modules

Each module is an independent Docker Compose file that can be freely combined with others.

| Module | Services | Description |
|--------|----------|-------------|
| `frankenphp` | FrankenPHP (Caddy) | **Default.** Modern PHP app server built on Caddy. Defines the shared network. |
| `apache-php` | Apache + PHP | Alternative base web server with Apache + mod_php. Defines the shared network. |
| `apache-html` | Apache | Static web server without PHP (httpd:2.4-alpine). Defines the shared network. |
| `symfony` | *(overlay)* | Adds Symfony configuration: php.ini, Caddyfile/apache.conf, mailer and application secrets. |
| `postgres` | PostgreSQL 16 | PostgreSQL database with volume persistence and SQL init scripts. |
| `mysql` | MySQL 8 | MySQL database with volume persistence, UTF-8 charset, and SQL init scripts. Gives the web service the same `DATABASE_*` variables and mounted password secret as the PostgreSQL modules; on a Symfony stack, `mtdocker init` sets the Doctrine driver to `pdo_mysql`. |
| `pgvector` | PostgreSQL 17 + pgvector | PostgreSQL with vector embeddings extension for AI/RAG projects. |
| `postgis` | PostGIS 16 (PostgreSQL 16) | PostgreSQL with the PostGIS spatial extension enabled (main + test databases) for geospatial projects. With FrankenPHP + Symfony, the generated Caddyfile also serves `public/tiles/*` (PMTiles, glyphs) with a long immutable cache. |
| `redis` | Redis 7 | Redis cache server (Alpine). **Opt-in only** (see below); its data lives in memory and goes with the container. |
| `mailpit` | MailPit | Local mail server with SMTP capture and web interface. |
| `adminer` | Adminer | Database web administration interface with auto-login and dark theme. |
| `ollama` | Ollama | Local LLM server for AI/RAG projects. |
| `gotenberg` | Gotenberg 8 | Stateless PDF/document conversion API (runs as a separate container, reached by the web service via `GOTENBERG_URL`). |
| `valhalla` | Valhalla (official image) | Self-hosted routing engine for geospatial projects, reached via `VALHALLA_URL`. **Opt-in only** (see below) — serves a pre-built tile-pack from `var/dev/valhalla/custom_files/`. |
| `photon` | Photon (komoot) | Self-hosted geocoder for geospatial projects, reached via `PHOTON_URL`. **Opt-in only** (see below) — serves a pre-built search index from `var/dev/photon/data/`. |
| `sandbox` | PHP CLI (Alpine) | **Standalone.** Lightweight PHP sandbox for quick experimentation. Cannot be combined with other modules. |

#### Smart auto-detection

When running `./vendor/bin/mtdocker init` without arguments, modules are automatically selected based on your `composer.json`:

| Detection criteria | Modules activated |
|--------------------|-------------------|
| `symfony/framework-bundle`, `symfony/symfony`, or `symfony/kernel` detected **+ AI packages** (`pgvector`, `openai`, `anthropic`, `langchain`, `chromadb`, `yethee/tiktoken`) | `frankenphp`, `symfony`, `pgvector`, `ollama`, `mailpit`, `adminer` |
| `symfony/framework-bundle`, `symfony/symfony`, or `symfony/kernel` detected **+ spatial packages** (`longitude-one/doctrine-spatial`, `jsor/doctrine-postgis`, `postgis`) | `frankenphp`, `symfony`, `postgis`, `mailpit`, `adminer` |
| `symfony/framework-bundle`, `symfony/symfony`, or `symfony/kernel` detected | `frankenphp`, `symfony`, `postgres`, `mailpit`, `adminer` |
| `ext-pdo` requirement detected | `frankenphp`, `postgres`, `adminer` |
| PHP version detected (any PHP project) | `frankenphp` |
| No PHP detected | `apache-html` |

For Symfony projects, the packages in `composer.json` determine whether `pgvector` + `ollama` (AI/RAG), `postgis` (spatial), or standard `postgres` is activated. Independently of the database choice, the `gotenberg` module is added to the Symfony stack whenever `sensiolabs/gotenberg-bundle` is detected. To use Apache instead of FrankenPHP, pass the modules explicitly (e.g., `mtdocker init apache-php,symfony,postgres,mailpit,adminer`).

#### Explicit module opt-in (`extra.mtdocker.modules`)

Some modules back a service that has **no detectable composer dependency** (e.g. a self-hosted engine consumed through a hand-written client, or a Redis the application is configured to use). A project requests such a module explicitly in its `composer.json`, and it is merged into auto-detection — without affecting any other project:

```json
{
    "extra": {
        "mtdocker": {
            "modules": ["valhalla", "photon"]
        }
    }
}
```

The listed modules are appended (deduplicated) to whatever auto-detection resolves. This is the supported way to enable the `valhalla`, `photon` and `redis` modules.

#### PHP extensions (`ext-*` in `composer.json`)

Every `ext-*` the project requires, in `require` or `require-dev`, is installed into the web image on top of the extensions its Dockerfile carries. The image satisfies what Composer demands, so a requirement absent from the base PHP images — `ext-pcntl`, for instance — never makes Composer refuse a resolution inside the container.

- **Read from `composer.json` at every command**, and passed to the build as `PHP_EXTENSIONS`: adding a requirement needs no `init`.
- **Checked on `up`.** The image carries the list it was built with as its `mtdocker.php-extensions` label. When that label differs from `composer.json`, `mtdocker` asks the image which extensions it loads, and rebuilds it when one is missing.
- **A `.mtdocker/php/Dockerfile` that does not install them** is reported on `up`, with the missing extensions: `mtdocker init` regenerates it.
- **An extension the installer does not know fails the build**, naming it: a requirement the image cannot satisfy is refused while building, not at the first `composer install`.

#### The `valhalla` routing module

Enabled via the opt-in above, the `valhalla` module starts an official [valhalla/valhalla](https://github.com/valhalla/valhalla) container on the shared network and exposes `VALHALLA_URL=http://valhalla:8002` to the web service.

- **Pre-built tile-pack required.** Valhalla tiles are built outside Docker and dropped into `var/dev/valhalla/custom_files/` (configurable via `VALHALLA_TILES_PATH`). The folder must hold `valhalla.json` — carrying **container** paths, i.e. `/custom_files/valhalla_tiles.tar` — and the tar itself; the admin/timezone sqlite databases are build-time only. `var/dev/` is excluded from the image build context, so multi-gigabyte tile-packs never bloat the build.
- **The official image only serves.** It declares no `ENTRYPOINT` (its `CMD` is `/bin/bash`), so the serve command is explicit in the module. It never builds, extracts nor hashes anything on startup, unlike the former gis-ops entrypoint.
- **Image tag must match the tile-pack.** `VALHALLA_IMAGE_TAG` (default `3.8.2`) has to be the tag of the toolchain that produced the pack: Valhalla only compares the MAJOR digit at tile load and merely logs a warning, so a mismatched minor is read silently. Bumping the tag means rebuilding the pack.
- **Graceful pre-flight.** On `up`, the presence of the tile-pack is checked via a sentinel file (`VALHALLA_TILES_SENTINEL`, default `valhalla.json`). If the tiles are missing, `mtdocker` prints the build steps and **starts every other container without Valhalla** — the app degrades cleanly (routing returns 503) instead of crash-looping a tiles-less container.

#### The `photon` geocoding module

Enabled via the same opt-in, the `photon` module starts a [rtuszik/photon-docker](https://github.com/rtuszik/photon-docker) container ([Photon](https://github.com/komoot/photon) by komoot) on the shared network and exposes `PHOTON_URL=http://photon:2322` to the web service. It follows the exact same pattern as `valhalla`:

- **Pre-built search index required.** The Photon index is built/downloaded outside Docker and dropped into `var/dev/photon/data/` (configurable via `PHOTON_DATA_PATH`). The prebuilt dump (`.tar.bz2`) extracts to a `photon_data/` subdirectory. The mount is read-write because the embedded search engine writes lock/state files on startup. `var/dev/` is excluded from the image build context, so the multi-gigabyte index never bloats the build. Runtime updates are disabled (`UPDATE_STRATEGY=DISABLED`) — the container only serves what you drop in.
- **Graceful pre-flight.** On `up`, the presence of the index is checked via a sentinel (`PHOTON_DATA_SENTINEL`, default `photon_data`). If it is missing, `mtdocker` prints the steps and **starts every other container without Photon** — geocoding falls back instead of crash-looping an index-less container.

#### Module combinations examples

```sh
# Symfony standard stack (FrankenPHP)
./vendor/bin/mtdocker init frankenphp,symfony,postgres,mailpit,adminer

# Symfony AI/RAG stack
./vendor/bin/mtdocker init frankenphp,symfony,pgvector,ollama,mailpit,adminer

# Symfony spatial stack (PostGIS)
./vendor/bin/mtdocker init frankenphp,symfony,postgis,mailpit,adminer

# Symfony spatial stack with self-hosted routing (PostGIS + Valhalla)
./vendor/bin/mtdocker init frankenphp,symfony,postgis,valhalla,mailpit,adminer

# Symfony spatial stack with self-hosted routing + geocoding (PostGIS + Valhalla + Photon)
./vendor/bin/mtdocker init frankenphp,symfony,postgis,valhalla,photon,mailpit,adminer

# PHP + PostgreSQL + Adminer
./vendor/bin/mtdocker init frankenphp,postgres,adminer

# Minimal PHP only
./vendor/bin/mtdocker init frankenphp

# Symfony with Apache (instead of FrankenPHP)
./vendor/bin/mtdocker init apache-php,symfony,postgres,mailpit,adminer

# PHP + MySQL with Apache
./vendor/bin/mtdocker init apache-php,mysql,adminer

# Static HTML site
./vendor/bin/mtdocker init apache-html
```

#### Initialization process

- Creates a `.mtdocker/` directory in your project root
- Copies necessary build files (Dockerfile, configs, secrets, SQL scripts)
- Creates a `.env` file with auto-detected system settings (USER_ID, GROUP_ID, PHP version, absolute paths)
- Saves the active module list in `.mtdocker/modules.json`
- Generates deterministic ports based on project name to avoid conflicts
- Keeps the ports already written in `.mtdocker/.env` when the project is initialised again. To get other ports, for example when another program holds one of them, delete `.mtdocker/.env` before running `mtdocker init`
- **Automatically adds `.mtdocker/` to `.gitignore`** (best practice)
- **For Symfony projects**: Automatically configures Doctrine settings for PostgreSQL into `doctrine.yaml` (including `when@test` override for PHPStorm compatibility, and `server_version: '%env(default::DATABASE_SERVER_VERSION)%'` driven by the `DATABASE_SERVER_VERSION` variable so the same key works locally and in production)
- **PostgreSQL major version**: set by `DATABASE_SERVER_VERSION` in `.mtdocker/.env` (defaults to `16`). That single key drives the image tag, the data mount point and Doctrine's `server_version`; only the major is used, so `16` and `16.4` both resolve to `postgres:16`. PostgreSQL 18+ is handled automatically (those images use a major-version subdirectory and refuse the legacy mount point). Switching major version requires removing the `postgres-data` volume.
- **For Symfony projects**: Automatically configures Mailer to use MailPit into `mailer.yaml` (including `when@test` override for PHPStorm compatibility)
- **For Symfony projects with database**: Rewrites `.env.test.local` when `mtdocker phpstorm` has generated it, so the database port and the project mount it holds follow the stack
- Provides a complete development environment ready to use

#### Migration from legacy templates

If your project was initialized with a previous version (using monolithic templates with `compose.yml`), running any `mtdocker` command will detect the legacy configuration and propose a re-initialization with the new module system.

### Database Initialization

For configurations with database modules (`mysql`, `postgres`, `pgvector`, or `postgis`), the SQL files placed in `.mtdocker/sql/` are run when the database is created:

```sh
cp schema.sql .mtdocker/sql/01-schema.sql
cp my-backup.sql .mtdocker/sql/02-my-data.sql
./vendor/bin/mtdocker up -d
```

The database is created once, on an empty volume. When it already exists, the files are ignored until its volume is removed, **which deletes all its data**:

```sh
./vendor/bin/mtdocker down
docker volume ls --filter name=<project>   # ends with _postgres-data or _mysql-data
docker volume rm <volume>
./vendor/bin/mtdocker up -d
```

**File execution order:**
- `01-init-user.sql` (system - for MySQL creates the user with network permissions and the `db_test` database it reaches, for PostgreSQL creates `db_test`; the `postgis` module uses a dedicated variant that enables the PostGIS extension on the main and test databases)
- Your SQL files in alphabetical order (e.g., `01-schema.sql`, `02-data.sql`), on the main database
- Supports `.sql`, `.sql.gz`, and `.sh` files (`chmod +x` them). A file that fails stops the database container, `docker logs` names it, and the volume it leaves half filled has to be removed as above

`mtdocker init` replaces `.mtdocker/`, `sql/` included: keep the originals elsewhere.

**Test database:** on a Symfony project using `doctrine/doctrine-migrations-bundle`, the first-time setup drops `db_test`, recreates it and runs the migrations on it. It runs after every `mtdocker init`: keep nothing in `db_test` that the tests cannot rebuild.

## IDE Integration

### PHPStorm Configuration

Configure PHPStorm to work with your Docker development environment:

**PHP Interpreter Setup:**
1. Open PHPStorm settings → `PHP`
2. Click `...` next to `CLI Interpreter` field
3. Add new interpreter: `From Docker, Vagrant, VM, WSL, Remote...`
4. Configure Docker interpreter:
   - Server: `Docker` (create new if needed)
   - Image name: `docker-<project name>-<php version with - instead of .>-web:latest` (e.g., `docker-myproject-8-2-web:latest`)
   - PHP Interpreter path: `php`
5. Go to `PHP` → `Docker container` → click on the folder icon
6. Add a volume binding:
   - **Host path**: your project root (e.g., `/Users/you/projects/myproject`)
   - **Container path**: `/app` (for FrankenPHP) or `/var/www/html` (for Apache-PHP)

**PHPUnit Integration:**
1. Go to `PHP` → `Test Frameworks`
2. Add `PHPUnit by Remote Interpreter`
3. Select your Docker interpreter
4. Use Composer autoloader:
   - Path to script: `/app/vendor/autoload.php` (FrankenPHP) or `/var/www/html/vendor/autoload.php` (Apache-PHP)
5. Default configuration file: `/app/phpunit.dist.xml` (FrankenPHP) or `/var/www/html/phpunit.dist.xml` (Apache-PHP)

> **Note for Symfony projects:** PHPStorm runs tests outside of Docker Compose, so environment variables and secrets from compose files are not available. `mtdocker phpstorm` generates a `.env.test.local` file with the database connection settings (`DATABASE_HOST=host.docker.internal`, dynamic port, user, and `DATABASE_PASSWORD_FILE` pointing at the secret file through the project mount), and `mtdocker init` configures `when@test` overrides in `mailer.yaml` and `framework.yaml` to read `MAILER_DSN` and `APP_SECRET` from the environment, which `.env.test` defines. Each `mtdocker init` rewrites the generated file to keep ports in sync.

## Architecture

### Core Classes
- **`Application`**: Main CLI dispatcher handling all commands
- **`Composer`**: Project analysis (PHP version detection, database requirements, Symfony detection, AI/RAG package detection, explicit module opt-in via `extra.mtdocker.modules`)
- **`Docker`**: Module initialization, Docker Compose lifecycle, port generation, container naming, pre-flight checks (e.g. graceful skip of `valhalla` when its tile-pack is missing, or `photon` when its search index is missing)
- **`ModuleResolver`**: Module auto-detection logic based on `composer.json` analysis (merging explicit opt-in modules), file resolution for each module combination
- **`Symfony`**: Symfony-specific configurations (Doctrine, Mailer)

### Command System
- **`CommandInterface`**: Contract for all commands
- **`BaseCommand`**: Abstract base with Docker lifecycle management
- **Specific Commands**: `PhpunitCommand`, `PhpStanCommand`, `CsFixerCommand`, `ComposerCommand`, `SymfonyCommand`, `SandboxCommand`
- **`CommandRegistry`**: Command routing and management

### Module System
- **`templates/modules/`**: 15 independent Docker Compose files, one per module. They stay in the package and are referenced via absolute paths.
- **`templates/shared/`**: Build context files (Dockerfiles, configs, SQL scripts, secrets) copied into `.mtdocker/` during initialization.
- **Docker Compose merge**: Modules are combined via `docker compose -f ... -f ...`. The base module (`apache-php` or `apache-html`) is always loaded first, then overlays are applied in order.

### Key Features
- **Composable Modules**: Mix and match services freely instead of choosing from fixed templates
- **Custom Arguments**: All commands support additional arguments (e.g., `./vendor/bin/mtdocker phpstan --generate-baseline`)
- **Auto-initialization**: Environment setup happens automatically when needed
- **Smart Detection**: Project type detection for optimal module selection
- **Permission Handling**: Proper UID/GID management for file permissions
- **Legacy Migration**: Automatic detection and migration from old template-based configurations
- **AI Agent Commands**: Dedicated `*-ai` variants (`test-ai`, `phpstan-ai`, `cs-fixer-ai`, `all-ai`, `ps-ai`, `test-coverage-ai`) with minimal output, no ANSI colors, and machine-readable formats for seamless integration with AI agents