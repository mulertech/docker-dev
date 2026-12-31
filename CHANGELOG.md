# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/SemVer).

## v3.22.2 - 2026-12-31

### Fixed

- `mtdocker init` keeps the ports of a project that is already initialised. Run while the stack was up, or just after `mtdocker down`, it found them still in use and moved each one to the next number, which broke whatever names a port: bookmarks, the database connection of the IDE, `WEBAUTHN_ALLOWED_ORIGIN`.

### Migration

- Run `mtdocker composer update mulertech/docker-dev`. There is no need to run `mtdocker init` again.
- `mtdocker init` no longer moves a port held by another program. To get other ports, delete `.mtdocker/.env` before running it.

## v3.22.1 - 2026-12-31

### Fixed

- FrankenPHP no longer crashes under load (container exit code 139). The server runs with `pcov` disabled, and the `test*` commands enable it for PHPUnit, so coverage reports are unchanged. The Apache images were not affected.
- In Symfony projects, an edited PHP file is served on the next request. OPcache could keep serving its previous version for up to 60 seconds.

### Migration

- Run `mtdocker composer update mulertech/docker-dev`, then `mtdocker up -d`: the container is recreated with `pcov` disabled, without rebuilding the image.
- In a Symfony project, also run `mtdocker down`, `mtdocker init`, then `mtdocker up -d`, to replace the copy of `php.ini` held in `.mtdocker/`. `init` replaces the whole directory: if you chose modules that are not auto-detected, pass the full list, for example `mtdocker init frankenphp,symfony,postgres,mailpit,adminer,gotenberg`.
- To run PHPUnit yourself inside the container with coverage, use `php -d pcov.enabled=1 vendor/bin/phpunit`.

## v3.22.0 - 2026-12-29

### Added

- `mtdocker all` ends with `composer audit`, run in the container before it stops, as `all-ai` already did. It displays the full report, while `all-ai` keeps its summary. The audit runs even if an earlier check failed, and the command exits with the code of the first failure.

### Migration

- Run `composer update mulertech/docker-dev`.
- A script or a CI that runs `mtdocker all` now fails when `composer audit` reports a problem. Run `mtdocker composer audit` to see the report on its own.

## v3.21.0 - 2026-12-29

### Added

- `mtdocker all` runs `doctrine:schema:validate` on the development database after PHPStan, when the project is a Symfony application using Doctrine ORM. An invalid schema makes the command fail. `all-ai` still validates the test database.

### Changed

- `mtdocker all` and `mtdocker all-ai` start the containers once, before the first check, and stop them after the last one, instead of doing so for each check. A stack that was already running is left running.
- When the containers fail to start, `all` and `all-ai` try only once and exit with the code of Docker Compose, without running any check.

### Fixed

- `all` and `all-ai` exit with 1, without running any check, when the first-time setup is incomplete. The setup was run again before each check, and the command could exit with 0. Single commands such as `mtdocker composer update` still run, since they may be what repairs the setup.

### Migration

- Run `composer update mulertech/docker-dev`.
- The first-time setup migrates the test database only. On a fresh project or worktree, run `mtdocker symfony doctrine:migrations:migrate` before `mtdocker all`, otherwise the schema validation fails.

## v3.20.0 - 2026-12-28

### Changed

- `redis` is an opt-in module: auto-detection no longer adds it to Symfony projects. A project that uses Redis declares it in its `composer.json`, then runs `mtdocker init`:
  `"extra": { "mtdocker": { "modules": ["redis"] } }`
- Projects already initialised keep the modules listed in `.mtdocker/modules.json`.

### Fixed

- The `redis` module keeps its data in memory, so each new container no longer leaves an anonymous volume behind. `docker volume prune` removes the ones already there.

## v3.19.0 - 2026-12-28

- Fixed: `mtdocker up` and `mtdocker down` exit with the code of Docker Compose when the containers fail to start or stop, and `up -d` with 1 when the first-time setup is incomplete. They exited with 0, so a script or a CI took a failed start for a success.
- Fixed: a command that starts the stack itself (`test`, `composer`, `symfony`, `phpstan`...) exits with the code of the failed start, without running. In quiet mode (`*-ai` commands), the last lines of Docker are displayed, so the cause is visible.
- Fixed: `mtdocker sandbox` displays the cause of a failed start and exits with its code, without running the script. A failed stop is reported.
- Fixed: the first-time setup runs once per command. A failing setup ran twice in a row.
- Changed: `mtdocker ps` and `mtdocker ps-ai` neither start nor stop the stack, and exit with the code of a failed query. On a stopped stack, `ps-ai` prints nothing.
- **Migration**: run `composer update mulertech/docker-dev`. A script that relied on `ps` to start the stack, or on `up` and `down` always exiting with 0, has to be adapted.

## v3.18.0 - 2026-12-24

- Added: `mtdocker update-images` compares the images of the stack with their registry, without downloading them, then pulls the service images that have a new version and rebuilds the web image when its PHP or Apache base has one. A running stack has the containers concerned recreated, a stopped one stays stopped, and volumes are kept. The images replaced are removed, except those another project still uses. An image that cannot be checked is named, the others are updated, and the command exits with 1.

## v3.17.0 - 2026-12-24

- Fixed: the first-time setup no longer fails on a test database that already holds tables, with `relation "user" already exists`. `mtdocker init` deletes `.setup-done` with the rest of `.mtdocker/`, while the database volume survives: when the migration registry of `db_test` did not match its tables, the setup failed on every command. The setup now drops `db_test`, recreates it with the extensions of its module (PostGIS, pgvector) and runs the migrations on it. The development database is never touched.
- Fixed: the setup waits for the database over TCP. On a fresh volume, the temporary server of the image answered on its socket while the init scripts were still running.
- Fixed: the files placed in `.mtdocker/sql/` are run when the database is created, for the `postgres`, `pgvector`, `postgis` and `mysql` modules. They were mounted in a subdirectory the entrypoint of the images ignores.
- Fixed: the `apache-html` image builds on macOS. Its default group id, 20, is already taken on Alpine (`addgroup: gid '20' in use`): the existing group is renamed to `www-data` and keeps its id, so file rights match the host.
- Fixed: `install-apache-html.sh` runs on macOS, whose `sed -i` differs from the Linux one, and no longer fails on project names whose computed port read as an invalid octal number.
- Fixed: `install-apache-html.sh` stops and names the file when a download fails, leaving the project untouched. On macOS it reported a successful installation.
- Changed: `install-apache-html.sh` refuses to run when a `Dockerfile`, a `docker-compose.yml` or a `.env` already exists, instead of overwriting it.
- Removed: the `Dockerfile` at the root of the package, which nothing used.
- **Migration**: run `composer update mulertech/docker-dev`. The next `up` recreates the database container; its data is kept. Keep nothing in `db_test` that the tests cannot rebuild: its content is lost each time the setup runs, notably after `mtdocker init`.
- **Migration (`apache-html` module)**: a project whose image does not build on macOS runs `mtdocker init` to get the corrected Dockerfile.
- **Migration (`.mtdocker/sql/`)**: the files run on an empty volume only. The README describes how to recreate the volume of an existing database, which deletes its data. `.sh` files must be executable.

## v3.16.0 - 2026-12-18

- Fixed: the first-time setup of a Symfony project no longer fails in a fresh clone or worktree with `Environment variable not found: "DATABASE_PASSWORD"`. The `when@test` section of `doctrine.yaml` read the password from `DATABASE_PASSWORD`, which the compose stack never sets: the test migrations only worked where a `.env.test.local` happened to define it. The test environment now reads the password from `DATABASE_PASSWORD_FILE` like every other one, and `mtdocker init` removes the `when@test` override reading `DATABASE_PASSWORD`.
- Changed: the `.env.test.local` written by `mtdocker phpstorm` sets `DATABASE_PASSWORD_FILE` to `.mtdocker/secrets/db_password` through the project mount (`/app` or `/var/www/html`) instead of a plain-text `DATABASE_PASSWORD`. Inside the stack, the compose value of `DATABASE_PASSWORD_FILE` takes precedence over the file, so the stack container no longer needs `.env.test.local` at all.
- Fixed: a Symfony stack with the `mysql` module connects to its database. Doctrine was forced to `pdo_pgsql` and read a password file the module never mounted, the Symfony images lacked `pdo_mysql`, and the test database did not exist.
- Changed: the `mysql` module gives the web service the same variables as the PostgreSQL modules — `DATABASE_HOST`, `DATABASE_PORT`, `DATABASE_NAME`, `DATABASE_USER`, `DATABASE_SERVER_VERSION`, `DATABASE_PASSWORD_FILE` — and mounts the `db_password` secret. `DATABASE_PASS`, `DATABASE_PATH`, `DATABASE_SCHEME` and `DATABASE_QUERY` are no longer set.
- Changed: `mtdocker init` writes the Doctrine driver from the active database module, `pdo_mysql` for `mysql` and `pdo_pgsql` otherwise, and rewrites it when a re-init switches modules. The driver stays a value in `doctrine.yaml` rather than an environment variable, since production deploys the same file.
- Changed: the Symfony Dockerfiles (`frankenphp-symfony`, `symfony`) install `pdo_mysql` alongside `pdo_pgsql`. The MySQL init script creates `db_test` and grants `user` access to it.
- Added: a PHPUnit test suite, run in CI on PHP 8.4 and 8.5.
- **Migration**: in each Symfony project, run `mtdocker init`, then commit the change to `config/packages/doctrine.yaml` (the `when@test` password line is removed). A project that runs its tests from PhpStorm gets its `.env.test.local` rewritten by the same `init`; otherwise run `mtdocker phpstorm`. The next `up` rebuilds the web image for `pdo_mysql`.
- **Migration (`mysql` module)**: code reading `DATABASE_PASS`, `DATABASE_PATH`, `DATABASE_SCHEME` or `DATABASE_QUERY` reads the variables listed above instead, the password from the file named by `DATABASE_PASSWORD_FILE`. An existing MySQL stack gets `db_test` only once its `mysql-data` volume is recreated, since MySQL runs its init scripts on an empty volume only.

## v3.15.1 - 2026-10-19

- Fixed: the first-time setup of a Symfony project with `doctrine/doctrine-migrations-bundle` but no migration yet — a freshly created project — no longer fails. The test database migration step exited with "The version \latest\ couldn't be reached, there are no registered migrations", so `.mtdocker/.setup-done` was never written and every `mtdocker up -d` ran the setup again and reported it incomplete. The step runs with `--allow-no-migration`; a migration that fails still fails it.

## v3.15.0 - 2026-10-07

- Changed: `.env.test.local` is generated by `mtdocker phpstorm` rather than by every `mtdocker init`. The file only serves the container PhpStorm starts, which stands outside Docker Compose — no `postgres` host on its network, no compose variables, no mounted secrets — so Symfony reaches the database through `host.docker.internal` and the port the stack publishes. A project whose tests never run from the IDE no longer gets it. The `phpstorm` report shows it on a `Test database` line.
- Changed: `mtdocker init` rewrites `.env.test.local` only when the file carries the package's header, so the database port it holds still follows a re-init, while a `.env.test.local` written by hand is never overwritten. When the stack no longer has a database module, `init` warns that the file no longer matches it.
- Added: `mtdocker phpstorm` refuses to run when a `.env.test.local` it did not write is in the way, or when a database module is active but `.mtdocker/.env` declares neither `POSTGRES_PORT` nor `MYSQL_PORT`, naming the file and the fix.
- Added: each `all-ai` step is framed by `=== <step> ===` and `=== <step>: exit <code> ===`. A JSON report ends without a newline, so the output of the next step used to land on its line; the closing marker also tells a failing step from a quiet one. The command exits with the code of the first failing step.
- Fixed: in quiet mode, stopping the containers no longer prints Compose's per-container lines between two reports. They are shown, with the exit code, only when stopping fails.
- **Migration**: nothing to do for a project that runs its tests from PhpStorm: its `.env.test.local` carries the package's header and keeps being maintained. A project that never runs its tests from the IDE can delete the file. A project setting up PhpStorm runs `mtdocker phpstorm`, then `File | Reload All from Disk`.

## v3.14.2 - 2026-09-17

- Fixed: `mtdocker phpstorm` sets the path of PHPStan and PHP CS Fixer as the container sees it, `/app/vendor/bin/…` or `/var/www/html/vendor/bin/…`. PhpStorm had filled in its own mount point, `/opt/project`, which the image never has: every inspection run ended in a notification reading `stat /opt/project/vendor/bin/phpstan: no such file or directory`.
- Note: only the tools present in `vendor/bin` are written, and the entry is edited in place, so the timeout and local configuration kept beside it survive. The report lists the tools configured, or the paths looked for when none is installed.
- **Migration**: run `mtdocker phpstorm` again in each project, then `File | Reload All from Disk`.

## v3.14.1 - 2026-09-13

- Fixed: the Caddyfile generated in `.mtdocker/php/` is loaded. It was mounted on `/etc/caddy/Caddyfile`, while the FrankenPHP image starts with `--config /etc/frankenphp/Caddyfile`, so every project was served by the image's default configuration. Symfony applications worked because that default also serves `public/`; the `Cache-Control: immutable` rule the `postgis` variant sets on `/tiles/*` was never applied.
- Fixed: the `frankenphp` module no longer sets `SERVER_NAME=:80`. It only made the image's default Caddyfile listen on port 80, and under the CLI it reached `$_SERVER`: any test building a request from globals received `:80` as server name, which `guzzlehttp/psr7` 2.13 rejects with `Invalid host: ":80"`.
- Changed: a FrankenPHP project without the `symfony` module is served from `/app`, as its Caddyfile states, rather than from `/app/public`. The response compression of the image's default configuration no longer applies.
- Fixed: `all-ai` no longer fails on a Symfony bundle using Doctrine. The schema validation ran whenever `composer.json` mentioned Symfony and Doctrine, and a bundle matches both without having a `bin/console`, so the step exited with "Could not open input file: bin/console". It runs only when `bin/console` exists.

## v3.14.0 - 2026-09-13

- Added: every `ext-*` the project requires in `composer.json`, in `require` or `require-dev`, is installed into the web image on top of the extensions its Dockerfile carries. A requirement absent from the base PHP images — `ext-pcntl`, for instance — used to make Composer refuse every resolution inside the container, a targeted `update` included, with an error naming the extension but never the image.
- Added: the list is read from `composer.json` at every command and passed to the build as `PHP_EXTENSIONS`, so adding a requirement needs no `init`. The five PHP Dockerfile templates install it and record it as the `mtdocker.php-extensions` image label.
- Added: `up` checks the web image against `composer.json`. A matching label costs one `docker image inspect`; otherwise `mtdocker` asks the image which extensions it loads (`php -m`) and rebuilds it with `--build` when one is missing, naming it.
- Added: when `.mtdocker/php/Dockerfile` does not install the declared extensions and the image lacks one, `up` names the missing extensions and asks for `mtdocker init`, instead of starting an image Composer will reject.
- Note: an extension `install-php-extensions` does not know fails the build and names itself, so a requirement the image cannot satisfy is refused while building rather than at the first `composer install`. Extensions already present in the image are skipped.
- **Migration**: projects whose image already loads every declared extension have nothing to do. The others run `mtdocker init` (the copied Dockerfile has to install `PHP_EXTENSIONS`), then `mtdocker up -d`, which rebuilds the image. A project whose Composer is already blocked by a missing extension cannot install this version from inside its own container: run that one `composer update mulertech/docker-dev` on a host PHP carrying the extension, or with `--ignore-platform-req=ext-<name>`.

## v3.13.0 - 2026-09-13

- Added: `mtdocker phpstorm` configures the IDE for the current project — Docker interpreter and its volume binding, PHP language level read from `composer.json`, and PHPUnit with the configuration file and autoloader as seen from inside the container. It writes the project's `.idea/php.xml`, `.idea/php-docker-settings.xml` and `.idea/workspace.xml`, which is every setting that otherwise takes a pass through three settings dialogs per project.
- Note: the interpreter is named after the image, `<project-name>-web:latest`, and the container path comes from the base module — `/app` for `frankenphp`, `/var/www/html` for `apache-php`. PhpStorm starts its own container from the image, so that path has to match the one the compose stack mounts, otherwise a path read in the IDE points at a file that is not there.
- Note: the IDE rereads `php.xml` by itself, but the interpreter *selection* lives in `workspace.xml`, which it rereads only on demand. The command therefore ends by asking for `File | Reload All from Disk`, and says why: quitting the IDE instead writes its in-memory copy of `workspace.xml` back over the selection, leaving the interpreter declared but unselected.
- Note: `workspace.xml` is edited in place rather than rebuilt, since the running IDE owns the rest of its content.
- Added: the command refuses rather than write a half-working configuration, and names what is missing — no base module carrying PHP (listing the two that do), an image not built yet (pointing at `up -d`), no PHPUnit configuration file (listing the names looked for), or no `php` constraint in `composer.json`. An interpreter left without a PHP version has one cause, an IDE with no Docker server named `Docker`, so the report says where to add it.
- Added: `ext-dom` to the package requirements, used to edit the IDE files without disturbing the components they already hold.

## v3.12.0 - 2026-09-10

- Added: bringing the containers up rotates `var/log/*.log`. A log last written on an earlier day is rotated, and so is one that exceeds a size ceiling — `dev.log` becomes `dev.log.1`, overwriting the previous generation. One day of history is kept, nothing is deleted.
- Note: the trigger is `up` rather than a timer because a running stack is left untouched by every other command, so bringing it up is the gesture that opens a working session: what a previous day wrote is no longer what anyone reads. Running `up` again the same day leaves the running log alone. The ceiling covers the other case, a single day verbose enough to reach hundreds of megabytes on its own.
- Note: this also rules out `logrotate` inside the image. Containers are torn down at the end of any command that started them, so a periodic in-container job would almost never fire. Rotating while they are down has a second benefit: no process holds the file open, so a plain rename is enough where a live rotation would have required `copytruncate` and a writer willing to reopen its handle.
- Added: `LOG_ROTATE_MAX_MB` in `.mtdocker/.env` sets that ceiling, in megabytes. It defaults to 50, and `0` disables it while leaving the daily rotation in place. A value that is not a whole number is reported instead of being silently replaced by the default.
- Fixed: an unknown command no longer exits zero without printing anything. It used to fall straight through the dispatcher, which mattered more than it looked: a shell wrapper relaying whatever it does not recognise turned a typo into what looked like a success.
- Added: an unknown command now names itself and lists the commands that would have worked; `mtdocker` with no argument prints the same list as usage. Both write to stderr and return 1, so a script reading stdout is unaffected and `&&` chains stop where they should.
- Added: the list of commands lives in one place and guards the dispatcher, so neither direction of drift can pass unnoticed. A command added to the dispatcher but missing from the list is refused the first time it is typed; a name listed with no branch to serve it raises a `LogicException` naming it, instead of returning success and doing nothing.

## v3.11.2 - 2026-08-29

- Fixed: `mtdocker` now exits with the exit code of what it ran. Every level dropped it —
  `passthru()` without capture in the six command classes, then `runCommand()`, `execute()`,
  `executeCommand()` and the handlers all returning `void`, and finally a binary that never
  called `exit()`. `all-ai` therefore reported success while PHPUnit was red, which makes it
  unusable in a pipeline and misleading by hand.
- Note: `all-ai` still runs **every** step after a failure — the point is to get the complete
  list of problems in one pass — and returns the exit code of the first step that failed.
- Note: `composer audit` exits non-zero as soon as it finds an advisory, so `all-ai` now fails
  on a project carrying a known unfixed vulnerability. That is the intent, but it changes what
  a green run means.
- Changed: `CommandInterface::execute()` and `BaseCommand::runCommand()` return `int` instead
  of `void`, and `SymfonyCommand::execute()` follows — PHPStan flagged the covariance. Any
  external implementation of these interfaces must be updated.

## v3.11.1 - 2026-08-29

- Fixed: the doctrine, mailer and framework rewrites replaced **every** occurrence of the line they looked for instead of the one in the base configuration. These files carry the same key twice — once at the top level, once under a `when@` clause. On a project whose base configuration had already been converted by an older version and therefore carries no marker comment, the only remaining match was the environment override, which the rewrite then destroyed in silence — removing exactly the protection that lets tests run outside Docker Compose. Replacements are now confined to what precedes the first `when@` clause.
- **Migration**: a project initialised with v3.11.0 may have lost its `when@test` override in `doctrine.yaml` or `mailer.yaml`. The symptom is a `%env(trim:file:…)%` line under a `when@` clause; restore it to the plain `%env(…)%` form.

## v3.11.0 - 2026-08-29

- Added: the `symfony` module now ships an `app_secret` secret. `.mtdocker/secrets/app_secret` is created from the shared template, `APP_SECRET_FILE=/run/secrets/app_secret` is set on the `web` service, and `configureFramework()` rewrites `config/packages/framework.yaml` to `secret: '%env(trim:file:APP_SECRET_FILE)%'` — the same shape already used for the database password and the mailer DSN.
- Added: a matching `when@test` override setting `secret: '%env(APP_SECRET)%'`, for the same reason as the doctrine and mailer ones — file-based environment variables are unavailable when PHPStorm runs tests outside Docker Compose. It is only inserted once the base configuration has been converted, so a project that still reads `%env(APP_SECRET)%` at the top level is left alone.
- Note: the reason this matters beyond consistency is production. A deployment `.env` holding `APP_SECRET=` in clear is copied into the image as Symfony's own `.env`, and an image layer outlives any later edit to that file. Reading the value from a mounted secret keeps it out of the image entirely.
- Fixed: the first-time setup no longer fails in silence. Every step — `composer install`, `npm install`, `tailwind:build`, the test migrations — now has its exit code checked, and `.mtdocker/.setup-done` is written **only** when all of them succeed. A failed step prints its name, its exit code and its captured output, and the absence of the marker makes the next `mtdocker up -d` try again. Until now a half-installed project marked itself done and never retried.
- Fixed: `waitForDatabase()` returns whether the database ever answered instead of printing a warning and carrying on. Running migrations against a database that never came up could only produce a second, less readable error.
- Added: `verifyConfiguration()` checks, after the rewrites, that `doctrine.yaml`, `mailer.yaml` and `framework.yaml` really carry their `%env(trim:file:…)%` line, and names the file and the expected line when one does not. The rewrites match an exact string produced by the Symfony recipes: should a recipe change that line, the replacement would find nothing and say nothing, and the key would only fail at deployment — far from its cause.
- **Migration**: existing Symfony projects have their `framework.yaml` rewritten on the next `mtdocker init`. A project that already carries a hand-written `when@prod` override for `secret` must have it removed in the same commit — it would otherwise duplicate the base configuration.

## v3.10.0 - 2026-08-07

- Added: `all-ai` now runs `composer audit --format=summary` after the existing checks. The `summary` format reports only the advisory counts per severity instead of the full table — `mtdocker composer audit` still gives the detailed report.
- Added: `all-ai` also runs `doctrine:schema:validate --env=test` when the project is a Symfony project depending on `doctrine/orm` or `doctrine/doctrine-bundle`. The `test` environment is used because it is the one `runFirstTimeSetup()` migrates, so it is the environment whose database is guaranteed to be in sync with the migrations.

## v3.9.0 - 2026-07-23

- Changed: the `valhalla` module now runs the **official** `ghcr.io/valhalla/valhalla` image instead of `ghcr.io/gis-ops/docker-valhalla/valhalla`. The gis-ops repository has been frozen since October 2024 and never published anything past **3.5.1**, while upstream Valhalla is at 3.8.2 — pinning the runtime to the toolchain that builds the tiles was therefore impossible.
- Added: `VALHALLA_IMAGE_TAG` (default `3.8.2`). It must match the toolchain that produced the tile-pack: Valhalla only compares the **MAJOR** digit when loading a tile (`src/baldr/graphtile.cc`) and merely logs a warning, so a pack built by another minor is read **silently** with a possibly different layout.
- Changed: the serve command is now explicit (`valhalla_service /custom_files/valhalla.json 1`) because the official image declares no `ENTRYPOINT` (its `CMD` is `/bin/bash`). The gis-ops-specific `serve_tiles=True` environment variable is gone.
- Note: the official image **only serves** — it never builds, extracts nor hashes anything at startup. `valhalla.json` must therefore be deployed alongside the tar and carry **container** paths (`/custom_files/valhalla_tiles.tar`). The `VALHALLA_TILES_SENTINEL` pre-flight (default `valhalla.json`) is unchanged and still relevant.
- Note: the read-write mount is kept as-is, but its justification (the gis-ops entrypoint writing hashes into `/custom_files`) no longer applies — `:ro` should now work.
- **Migration**: tile-packs built with gis-ops 3.5.1 must be rebuilt with the 3.8.x toolchain. The official image publishes no tag below 3.6.3, so there is no way to keep serving a 3.5.1 pack.

## v3.8.0 - 2026-07-20

- Changed: the PostgreSQL major version is now driven by the existing `DATABASE_SERVER_VERSION` key alone. It was previously hardcoded to `16` in the compose template, with no way to override it from a project since module compose files are read straight from `vendor/`. Projects targeting another major (18 in production, for instance) now only change that one value.
  
- Added: `POSTGRES_IMAGE_TAG` and `POSTGRES_DATA_PATH`, both **computed by mtdocker** from `DATABASE_SERVER_VERSION` and injected into the `docker compose` call. They are not written to `.mtdocker/.env` and are not meant to be set by hand.
  
  - Only the major is kept for the image tag, so `16`, `16.0` and `16.4` all resolve to `postgres:16` and stay on the latest patch of that branch. Existing projects generated with `DATABASE_SERVER_VERSION=16.0` are therefore unaffected.
  - PostgreSQL 18+ images store data in a major-version subdirectory and **refuse to start** on the legacy mount point, so the mount is switched to `/var/lib/postgresql` from 18 onwards.
  
- Changed: generated `.env` now writes the major only (`DATABASE_SERVER_VERSION=16` instead of `16.0`). Doctrine accepts a bare major, and DBAL 4 resolves every version from 12 upwards to the same platform.
  
- Note: changing the major version requires removing the existing `postgres-data` volume, as the data directory is not compatible across majors.
  
- Known limitation, unchanged: `mtdocker down -v` does not forward `-v` to `docker compose`, so the volume must be removed with `docker volume rm <project>_postgres-data`.
  
- Unchanged: the `pgvector` and `postgis` modules keep their pinned images, which are not plain `postgres` tags.
  

## v3.7.0 - 2026-06-24

New `photon` geocoding module

- Added the `photon` module (`rtuszik/photon-docker`, [Photon](https://github.com/komoot/photon) by komoot), a self-hosted geocoder wired on `mtdocker-network`. It serves a pre-built search index from `var/dev/photon/data/` (`PHOTON_DATA_PATH`) and exposes `PHOTON_URL=http://photon:2322` to the web container, with `CONTAINER_NAME_PHOTON` and a generated `PHOTON_PORT`. Like `valhalla`, it is **opt-in only** via `composer.json` `extra.mtdocker.modules` (e.g. `["valhalla", "photon"]`) — there is no detectable composer dependency for a self-hosted geocoder reached through a hand-written client.
- The mount is read-write because the embedded search engine writes lock/state files on startup; runtime index updates are disabled (`UPDATE_STRATEGY=DISABLED`) so the container only serves the index dropped in. `var/dev/` remains excluded from the image build context, so the multi-gigabyte index never bloats the build.
- Graceful pre-flight: `mtdocker up` checks the index sentinel (`PHOTON_DATA_SENTINEL`, default `photon_data` — the subdirectory the prebuilt `.tar.bz2` extracts to); if missing, it warns with the steps and starts every other container without Photon (geocoding falls back) instead of looping an index-less container.

## v3.6.1 - 2026-06-19

Patch fix for the valhalla module introduced in v3.6.0.

- Fixed: the tile-pack volume (VALHALLA_TILES_PATH → /custom_files) is now mounted read-write instead of :ro. The gis-ops entrypoint writes hashes and extracts tiles into /custom_files on startup, so a read-only mount caused the container to exit immediately.
- Removed: the use_tiles_ignore_pbf=True environment variable from the Valhalla service.
- Docs: README.md and CHANGELOG.md updated to reflect the read-write mount (the tile-pack is still built outside Docker and var/dev/ remains excluded from the build context).

## v3.6.0 - 2026-06-19

New `valhalla` routing module + explicit module opt-in

- Added the `valhalla` module (`ghcr.io/gis-ops/docker-valhalla`), a self-hosted routing engine wired on `mtdocker-network`. It serves a pre-built tile-pack read-only from `var/dev/valhalla/custom_files/` (`VALHALLA_TILES_PATH`) and exposes `VALHALLA_URL=http://valhalla:8002` to the web container, with `CONTAINER_NAME_VALHALLA` and a generated `VALHALLA_PORT`.
- Explicit module opt-in: projects can request a bespoke module that has no detectable composer dependency via `composer.json` `extra.mtdocker.modules` (e.g. `["valhalla"]`). Merged into auto-detection without affecting other projects.
- Graceful pre-flight: `mtdocker up` checks the tile-pack sentinel (`VALHALLA_TILES_SENTINEL`, default `valhalla.json`); if missing, it warns with the build steps and starts every other container without Valhalla (the app degrades to 503 on routing) instead of looping a tiles-less container.
- The shared `.dockerignore` now excludes `var/dev/` so dev-only data (tile-packs, import files, often gigabytes) never enters the image build context.

## v3.5.0 - 2026-06-10

Caddyfile variant for geospatial (postgis) Symfony projects

- New `templates/shared/php/Caddyfile.symfony-postgis`, selected by `ModuleResolver` when the `frankenphp`, `symfony` and `postgis` modules are combined: same as the Symfony Caddyfile plus `Cache-Control: public, max-age=31536000, immutable` on `/tiles/*` (versioned map assets — PMTiles, glyphs; Caddy's file server natively supports the range requests required by the pmtiles protocol).

## v3.4.1 - 2026-06-08

Fix: add Apple Silicon (ARM64) support for the PostGIS module by switching to the multi-arch `imresamu/postgis` image

## v3.4.0 - 2026-06-08

New `postgis` module for geospatial projects

- Added the `postgis` module (`postgis/postgis:16-3.5`), a PostgreSQL 16 base with the PostGIS spatial extension enabled on both the main and test databases via `templates/shared/db/init-user-postgis.sql`.
- Auto-detection: Symfony projects requiring `longitude-one/doctrine-spatial`, `jsor/doctrine-postgis`, or any `postgis` dependency now activate `frankenphp, symfony, postgis, redis, mailpit, adminer`.
- The module reuses the PostgreSQL plumbing (port generation, container naming, `DATABASE_SERVER_VERSION`, `waitForDatabase` via `pg_isready`, first-time setup and test `.env.local` generation).

## v3.3.0 - 2026-05-29

Per-environment Doctrine server_version via DATABASE_SERVER_VERSION

- The generated `.mtdocker/.env` now defines `DATABASE_SERVER_VERSION` with the local database version (postgres 16.0, pgvector 17.0, mysql 8.0), passed to the web container by the postgres/pgvector/mysql compose modules.
- `Symfony::configureDoctrine()` now sets `server_version: '%env(default::DATABASE_SERVER_VERSION)%'` in `config/packages/doctrine.yaml` (uncommenting the default Symfony key), aligning local config with the production `DATABASE_SERVER_VERSION` env var.
- `Symfony::generateTestEnvLocal()` propagates `DATABASE_SERVER_VERSION` into `.env.test.local` for PHPStorm test runs.

## v3.2.4 - 2026-04-23

- PHP_CS_FIXER_IGNORE_ENV environment variable removed from frankenphp and apache-php compose modules.
  This variable was deprecated in PHP CS Fixer 3.x and will be removed in 4.0.
  Projects needing to run PHP CS Fixer on an unsupported PHP version should use ->setUnsupportedPhpVersionAllowed(true) in their .php-cs-fixer.dist.php config instead.

## v3.2.3 - 2026-04-09

Add quiet mode for Docker commands to reduce output noise

## v3.2.2 - 2026-04-06

Remove unnecessary dependencies and environment variables from Adminer configuration

## v3.2.1 - 2026-03-25

PHPStorm IDE Integration for Modular System

New Features

- Auto-generated .env.test.local for Symfony projects: During mtdocker init, a .env.test.local file is now generated with database connection settings (host.docker.internal, dynamic port, credentials) enabling PHPStorm to run tests directly against the Docker database container. This file is regenerated on each init to keep ports in sync.
- when@test overrides for Doctrine and Mailer: The initialization process now automatically adds when@test blocks in doctrine.yaml and mailer.yaml to use direct environment variables instead of file-based secrets (DATABASE_PASSWORD_FILE, MAILER_DSN_FILE), which are unavailable when PHPStorm runs tests outside of Docker Compose.

New Methods

- Symfony::configureDoctrineTest() — Adds password: '%env(DATABASE_PASSWORD)%' override in the when@test block of doctrine.yaml
- Symfony::generateTestEnvLocal() — Generates .env.test.local with dynamic database connection values read from .mtdocker/.env
- Symfony::configureMailerTest() — Adds dsn: '%env(MAILER_DSN)%' override in the when@test block of mailer.yaml

## v3.2.0 - 2026-03-22

Added a sandbox mode for experimenting, learning, or taking PHP exams with zero configuration. An ultra-lightweight php:cli-alpine container (~30 MB) starts in ~1 second.

Getting started:
git clone https://github.com/mulertech/docker-dev.git && cd docker-dev && ./mtdocker sandbox && code .

What's new:

- New ./mtdocker sandbox command: creates a sandbox.php file at the project root, initializes the Docker environment, and executes the script inside the container
- Generated ./run script for quick re-execution after editing
- Built-in dump() and dd() helper functions for debugging with ANSI/HTML color formatting
- New sandbox module (standalone, cannot be combined with other modules)
- No Docker build required — uses the php:cli-alpine image directly

## v3.1.4 - 2026-03-19

Remove old test command options

## v3.1.3 - 2026-03-19

Add first-time setup process for Docker environment initialization

## v3.1.2 - 2026-03-19

Add AI-optimized command handlers and update README with AI agent commands

## v3.1.1 - 2026-03-17

Replace xdebug with pcov

## v3.1.0 - 2026-03-03

Add Gotenberg module for pdf creation and rename Apache service to Web in Docker configurations and update related links and environment variables

## v3.0.0 - 2026-03-03

v3.0.0 — Modular Docker Compose Architecture

Breaking Changes

- Modular system replaces monolithic templates. The 5 fixed templates (apache-simple, apache-mysql, apache-html, symfony, symfony-pgvector-ollama) are replaced by 11 composable modules that can be freely combined.
- Existing .mtdocker/ directories must be re-initialized. Running any mtdocker command will detect the legacy compose.yml and propose automatic re-initialization.
- mtdocker init syntax changed. Instead of a template name (mtdocker init symfony), pass a comma-separated list of modules (mtdocker init frankenphp,symfony,postgres,redis,mailpit,adminer) or omit arguments for auto-detection.

New Features

- FrankenPHP as default PHP server. All auto-detected configurations now use FrankenPHP (Caddy-based) instead of Apache + mod_php. Apache remains available via the apache-php module for manual selection.
- 11 composable modules: frankenphp, apache-php, apache-html, symfony, postgres, mysql, pgvector, redis, mailpit, adminer, ollama.
- mtdocker modules command. Displays the active modules for the current project.
- New ModuleResolver class. Handles auto-detection of modules based on composer.json analysis.
- Docker Compose multi-file merge. Modules are combined via docker compose -f ... -f ..., allowing any combination of services.
- PostgreSQL 16 replaces PostgreSQL 15 for the standard postgres module.
- PostgreSQL as default database. Projects with ext-pdo now get frankenphp + postgres + adminer instead of the former apache-mysql.

Smart Auto-Detection

| Project type | Modules activated |
|--------------------|-------------------|
| Symfony + AI packages | `frankenphp`, `symfony`, `pgvector`, `ollama`, `redis`, `mailpit`, `adminer` |
| Symfony | `frankenphp`, `symfony`, `postgres`, `redis`, `mailpit`, `adminer` |
| PHP + database (ext-pdo) | `frankenphp`, `postgres`, `adminer` |
| PHP | `frankenphp` |
| Static HTML | `apache-html` |

Migration

Existing projects using the old template system will be prompted to re-initialize when running any mtdocker command. The new modules.json file in .mtdocker/ tracks the active module configuration.

## v2.0.10 - 2026-03-02

Replace shell_exec with passthru in command execution for better output handling

## v2.0.9 - 2026-02-18

Add support for file-based secrets for database password and mailer DSN in Docker configuration

## v2.0.8 - 2026-02-15

Add support for Xdebug coverage in PHPUnit Docker command

## v2.0.7 - 2026-02-15

Add support for text coverage report in testing commands (for AI)

## v2.0.6 - 2025-12-23

New command "composer" to run Composer commands inside Docker container

## v2.0.5 - 2025-12-16

Add new template based on Symfony with Pgvector and Ollama services

## v2.0.4 - 2025-11-25

Increase the memory_limit from 256M to 512M in the php.ini file

## v2.0.3 - 2025-11-16

Install wkhtmltopdf and wkhtmltoimage, replace MailHog with MailPit.

## v2.0.2 - 2025-11-12

Add support for dynamic tty flag in Docker command executions

## v2.0.1 - 2025-10-31

Fix autoload detection in mtdocker

## v2.0.0 - 2025-10-31

Added

- Object-Oriented Architecture : Complete refactoring from procedural to clean OO design
- Custom Arguments Support : All commands now accept additional arguments (e.g., `phpstan --generate-baseline`, `cs-fixer --dry-run`)
- Modular Command System : Extensible architecture for adding new commands
- CommandInterface and BaseCommand : Standardized command structure
- CommandRegistry : Centralized command management and routing
- Architecture Documentation : Added detailed architecture section in README

Changed

- Application Class : Refactored main application logic with switch-case instead of elseif chains
- Command Names : Renamed `TestCommand` to `PhpunitCommand` for future extensibility
- Error Handling : Improved GID conflict resolution in Dockerfiles
- Permission Management : Enhanced UID/GID handling for better file permissions
- Code Organization : Moved from single procedural file to organized class structure

Fixed

- GID Conflicts : Resolved Docker build failures when host GID conflicts with container system groups
- Project Directory Detection : Fixed `.mtdocker` creation in wrong location (vendor/ instead of project root)
- Dockerfile Logic : Improved user creation logic with fallback mechanisms

Technical Improvements

- Separation of Concerns : Clear separation between Composer analysis, Docker operations, and Symfony configurations
- Testability : Classes can now be unit tested independently
- Maintainability : Easier to add new commands and modify existing functionality
- Type Safety : Better use of interfaces and abstract classes

## v1.0.10 - 2025-10-09

Add link command to show the Apache server url

## v1.0.9 - 2025-09-26

Replace pgAdmin with Adminer for PostgreSQL management and update configuration

## v1.0.8 - 2025-09-26

Migrate database configuration from MySQL to PostgreSQL in Symfony Docker setup

## v1.0.7 - 2025-09-26

Add Mac OS compatibility

## v1.0.6 - 2025-09-18

Maintenance release

## v1.0.5 - 2025-09-18

Maintenance release

## v1.0.4 - 2025-09-04

Maintenance release

## v1.0.3 - 2025-08-28

Add Symfony console command support

## v1.0.2 - 2025-08-26

Maintenance release

## v1.0.1 - 2025-08-26

Maintenance release

## v1.0.0 - 2025-08-26

Initial release
