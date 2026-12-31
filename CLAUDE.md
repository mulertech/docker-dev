# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

**MulerTech Docker-dev** is a Composer package (`mulertech/docker-dev`) that provides pre-configured Docker environments for PHP/Symfony web projects. It is installed as a dev dependency into consumer projects and exposes a `mtdocker` CLI binary.

## Commands

Consumer projects call the binary as `./vendor/bin/mtdocker`. This repository is the package itself, so its binary is `./mtdocker` at the root:

```sh
# PHP CS Fixer (applies fixes, JSON report)
./mtdocker cs-fixer-ai

# PHPStan (JSON output)
./mtdocker phpstan-ai

# Composer, inside the container
./mtdocker composer <command>

# All checks: cs-fixer, test, phpstan, composer audit
./mtdocker all-ai
```

Tests live in `tests/` and run with `./mtdocker test-ai`. A test that touches a consumer project builds one in a temporary directory and `chdir`s into it: `Composer::getProjectDir()` walks up from the current directory to the first `composer.json`.

## Architecture

### Entry Point
`mtdocker` (bin file at root) → `Application::run()` dispatches CLI args via a `switch` statement to handler methods.

### Core Classes (`src/`)

- **`Application`** — CLI dispatcher. Routes commands (`test`, `up`, `down`, `update-images`, `init`, `modules`, `phpstorm`, `symfony`, `composer`, `phpstan`, `cs-fixer`, `all`, `ps`, `name`, `link`) to Docker or CommandRegistry.
- **`Composer`** — Reads the consumer project's `composer.json` to detect PHP version, project type (Symfony, database-needed, AI/RAG packages), project root directory, package presence (`hasPackage()`) and the declared `ext-*` extensions (`requiredExtensions()`).
- **`Docker`** — Manages Docker Compose lifecycle (`up`, `down`, `ps`), module initialization, port generation, container naming, `.gitignore` management, and first-time setup. Uses multi-file compose via `docker compose -f ... -f ...` with modules from `templates/modules/`. Every compose command carries `PHP_EXTENSIONS`, which the PHP Dockerfiles install and record as the `mtdocker.php-extensions` image label; `up` rebuilds the web image when it lacks one of them.
- **`ImageUpdater`** — `update-images`: compares the images of the stack with their registry (`docker buildx imagetools inspect`, metadata only), then pulls, rebuilds and, on a running stack, recreates what changed. A service image is compared by digest. The web image has none in the registry, so its first layers are compared with those of its base: the base present on the machine proves nothing, since another project may have downloaded it after this image was built. The images replaced are removed by id, those the containers of the stack have just left included; one that keeps a tag or a container is not, so another project never loses its own.
- **`ModuleResolver`** — Encapsulates module detection logic. Uses `Composer` analysis to determine which modules are needed, resolves Dockerfiles and shared files to copy.
- **`Symfony`** — Applies Symfony-specific config: patches `config/packages/doctrine.yaml` and `config/packages/mailer.yaml` to use Docker environment variables and file-based secrets. The Doctrine driver is written as a value from the active database module (`pdo_mysql` for `mysql`, `pdo_pgsql` otherwise), not read from the environment: production deploys the same file and sets no variable for it. Every database module gives the web service the same `DATABASE_*` variables and the `db_password` secret, which is what lets one base configuration serve them all.

### Command System (`src/Command/`)

- **`CommandInterface`** — Contract: `getName()`, `getDefaultArgs()`, `execute()`, `requiresDocker()`.
- **`BaseCommand`** — Abstract. Handles Docker lifecycle around command execution: starts container if not running, triggers first-time setup, runs command, stops container if it wasn't running before (`Docker::whileUp()`). `Application::runChecks()` wraps `all` and `all-ai` in the same method, so their steps find the stack started and leave it running. An incomplete setup stops those two, but not a single command: `composer update` may be what repairs it.
- **`CommandRegistry`** — Registers and dispatches to: `PhpunitCommand` (key: `test`), `PhpStanCommand` (key: `phpstan`), `CsFixerCommand` (key: `cs-fixer`), `ComposerCommand` (key: `composer`), `SymfonyCommand` (key: `symfony`).
- **`PhpStormCommand`** — Writes the project's `.idea` files so the IDE runs PHP, PHPUnit and inspections through the Docker image, and, for a Symfony stack with a database, `.env.test.local` through `Symfony::generateTestEnvLocal()`: the container PhpStorm starts has none of the compose network, variables or secrets, so the file points `DATABASE_PASSWORD_FILE` at `.mtdocker/secrets/db_password` through the project mount (`ModuleResolver::CONTAINER_PATHS`). `doctrine.yaml` reads the password from that variable in every environment: inside the stack the compose value wins over `.env.test.local`, and `Symfony::configureDoctrineTest()` removes any `when@test` override reading `DATABASE_PASSWORD`, a variable the stack never sets. `Docker::performModuleInitialization()` rewrites that file only when it carries the package's header, so the port follows a re-init and a developer's own file is never overwritten. Stands outside `BaseCommand` and the registry: it needs the image to exist but never starts a container, and first-time setup has no part in it. `SandboxCommand` stands outside for the same kind of reason, its container being the standalone `sandbox` module.

### Module System (`templates/`)

The system uses composable modules instead of monolithic templates. Each module is a `compose.*.yml` file in `templates/modules/` that defines a single service or overlay. Modules are combined via Docker Compose multi-file merge (`docker compose -f ... -f ...`).

**Available modules:**
| Module | Description |
|--------|-------------|
| `frankenphp` | **Default.** FrankenPHP (Caddy) base (defines network). Mounts to `/app`. |
| `apache-php` | Alternative Apache + PHP base (defines network). Mounts to `/var/www/html`. |
| `apache-html` | Static Apache (no PHP, defines network) |
| `symfony` | Symfony overlay (php.ini, Caddyfile/apache.conf, mailer secret) |
| `postgres` | PostgreSQL 16 |
| `mysql` | MySQL 8 |
| `pgvector` | PostgreSQL 17 + pgvector extension |
| `postgis` | PostgreSQL 16 + PostGIS spatial extension |
| `redis` | Redis 7 |
| `mailpit` | MailPit (SMTP + web UI) |
| `adminer` | Adminer (DB web UI) |
| `ollama` | Ollama AI |
| `gotenberg` | Gotenberg 8 (PDF/document conversion API, separate container via `GOTENBERG_URL`) |
| `sandbox` | PHP CLI (Alpine). **Standalone**, cannot be combined with other modules. |

**Project SQL files:** the entrypoint of the database images ignores the subdirectories of `/docker-entrypoint-initdb.d`, so `.mtdocker/sql/` is mounted on `/mtdocker-sql` and `templates/shared/db/run-user-sql.sh` hands its files to the entrypoint. That script is mounted straight from the package, through a path relative to `templates/modules/`: a copy in `.mtdocker/` would be missing from projects initialised without it, and Docker would create a directory in its place. It loads the entrypoint itself rather than relying on being sourced by it, because Docker Desktop reports every mounted file as executable.

**pcov:** an active `pcov` crashes the threads of FrankenPHP under load (exit code 139), so `compose.frankenphp.yml` mounts `templates/shared/php/pcov.ini`, which disables it, straight from the package: a directive in the Dockerfile would not reach the projects whose `.mtdocker/` holds its own copy. `PhpunitCommand` enables it with `-d` on every run, coverage or not, since a project may declare its report in `phpunit.xml`. The Apache images are not thread-safe builds and serve with it active.

**Shared files** in `templates/shared/` are copied into `.mtdocker/` during init (Dockerfiles, Caddyfile, configs, SQL scripts, secrets).

**Module detection** via `ModuleResolver::detectModules()`:
- Symfony project → `frankenphp, symfony, postgres, mailpit, adminer`
- Symfony + AI packages → `frankenphp, symfony, pgvector, ollama, mailpit, adminer`
- Symfony + spatial packages (`longitude-one/doctrine-spatial`, `jsor/doctrine-postgis`, `postgis`) → `frankenphp, symfony, postgis, mailpit, adminer`
- DB needed (ext-pdo) → `frankenphp, postgres, adminer`
- PHP project → `frankenphp`
- No PHP → `apache-html`

`redis` is opt-in, through `extra.mtdocker.modules`: Symfony caches on the file system by default.

For Symfony stacks, `gotenberg` is appended (regardless of the database choice) when `sensiolabs/gotenberg-bundle` is detected.

**Init with explicit modules:** `mtdocker init frankenphp,postgres,adminer`

**Generated files in `.mtdocker/`:**
- `.env` — Generated variables (ports, paths, container names)
- `modules.json` — Active module list
- `php/Dockerfile` — Copied from shared/ based on modules
- `.setup-done` — Marker file indicating first-time setup has been completed
- Additional files (configs, secrets, SQL, adminer) as needed

**Key design:** Compose files stay in the package (referenced via `${MTDOCKER_PATH}` and `${PROJECT_PATH}` absolute paths in `.env`). Only build context files are copied to `.mtdocker/`.

### First-Time Setup (`Docker::runFirstTimeSetup()`)

On the first `mtdocker up -d` or `mtdocker all` in a fresh project or worktree, the system automatically runs initialization steps inside the container. This is triggered once and tracked by the `.mtdocker/.setup-done` marker file.

**Steps performed (based on detected modules and packages):**
1. `composer install` — if `vendor/` directory does not exist
2. `npm install` — if `package.json` exists but `node_modules/` does not (Symfony module only)
3. `php bin/console tailwind:build` — if `symfonycasts/tailwind-bundle` is detected (Symfony module only)
4. Drop `db_test` and replay the module's `templates/shared/db/init-user-*.sql`, which recreates it with its extensions — same condition as the migrations below. The database volume outlives `.mtdocker/`, which `init` deletes along with the marker: the setup then meets tables the migration registry may ignore, and the first `CREATE TABLE` fails on every command. `db_test` is a hard-coded name, never resolved through Doctrine, so a project without the `_test` suffix cannot lose its development database. When this step fails, the migrations are skipped
5. `php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test` — if `doctrine/doctrine-migrations-bundle` is detected and a database module is active (Symfony module only). `--allow-no-migration` lets a project that has no migration yet complete its setup: without it Doctrine exits 1 on "no registered migrations", the marker is never written and the setup reruns on every command. A migration that fails still fails the step

**Database readiness:** Before rebuilding the test database, `waitForDatabase()` polls the database container over TCP (up to 30s; the temporary server of a volume being initialised answers on the socket only) using `pg_isready` (PostgreSQL/pgvector/postgis) or `mysqladmin ping` (MySQL).

**Re-running setup:** Delete `.mtdocker/.setup-done` to force the setup to run again on next command. The content of `db_test` is lost.

## Code Conventions

- PHP 8.0+, self-documenting code
- Public open-source package: everything is in English — code, comments, docblocks, messages, documentation
- A comment exists only when the code it sits on cannot be understood without it (a non-obvious trap, a guard whose condition reads backwards); anything the names, the control flow or the displayed messages already say is deleted, not translated
- `DIRECTORY_SEPARATOR` for cross-platform paths
- `escapeshellarg()` for user input in shell commands, `passthru()` for interactive commands
- No try-catch unless necessary; prefer early returns
- Native PHP string functions (`str_contains`, `str_replace`) over regex where possible
