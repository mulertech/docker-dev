<?php

namespace MulerTech\DockerDev;

/**
 * Class Docker.
 */
class Docker
{
    private Composer $composer;
    private ModuleResolver $moduleResolver;
    private bool $quiet = false;

    /**
     * Megabytes above which a development log is rotated on the spot, overridable per project
     * through LOG_ROTATE_MAX_MB in .mtdocker/.env.
     */
    private const int DEFAULT_LOG_CEILING_MB = 50;

    public function __construct(Composer $composer)
    {
        $this->composer = $composer;
        $this->moduleResolver = new ModuleResolver($composer);
    }

    public function setQuiet(bool $quiet): void
    {
        $this->quiet = $quiet;
    }

    public function getModuleResolver(): ModuleResolver
    {
        return $this->moduleResolver;
    }

    public function getContainerName(): string
    {
        $phpVersion = $this->composer->getPhpVersion();

        return 'docker-'.basename($this->composer->getProjectDir()).'-'.('' === $phpVersion ? 'latest' : $phpVersion);
    }

    public function getProjectName(): string
    {
        return str_replace('.', '-', $this->getContainerName());
    }

    public function getWebImage(): string
    {
        return $this->getProjectName().'-web:latest';
    }

    public function getProjectBaseName(): string
    {
        return basename($this->composer->getProjectDir());
    }

    /** @param array<string> $modules */
    public function addToGitignore(array $modules = []): void
    {
        $projectDir = $this->composer->getProjectDir();
        $gitignorePath = $projectDir.'/.gitignore';

        $entries = ['.mtdocker/'];
        if (in_array('sandbox', $modules, true)) {
            $entries[] = 'sandbox.php';
            $entries[] = 'run';
        }

        if (file_exists($gitignorePath)) {
            $gitignoreContent = (string) file_get_contents($gitignorePath);
            $toAdd = [];

            foreach ($entries as $entry) {
                $check = rtrim($entry, '/');
                if (!str_contains($gitignoreContent, $check)) {
                    $toAdd[] = $entry;
                }
            }

            if ([] !== $toAdd) {
                $addition = "\n# Docker development environment\n".implode("\n", $toAdd)."\n";
                file_put_contents($gitignorePath, $addition, FILE_APPEND);
                echo 'Added '.implode(', ', $toAdd)." to .gitignore\n";
            }
        } else {
            $content = "# Docker development environment\n".implode("\n", $entries)."\n";
            file_put_contents($gitignorePath, $content);
            echo "Created .gitignore with entries\n";
        }
    }

    public function getModulesPath(): string
    {
        return __DIR__.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'templates'.DIRECTORY_SEPARATOR.'modules';
    }

    public function getSharedPath(): string
    {
        return __DIR__.DIRECTORY_SEPARATOR.'..'.DIRECTORY_SEPARATOR.'templates'.DIRECTORY_SEPARATOR.'shared';
    }

    /** @param array<string> $modules */
    public function performModuleInitialization(
        array $modules,
        bool $requireConfirmation = false,
        bool $showSuccessMessage = true,
    ): bool {
        $invalid = $this->moduleResolver->validateModules($modules);
        if ([] !== $invalid) {
            echo 'Error: Unknown module(s): '.implode(', ', $invalid)."\n";
            echo 'Available modules: '.implode(', ', ModuleResolver::availableModules())."\n";

            return false;
        }

        $projectDir = $this->composer->getProjectDir();
        $mtdockerPath = $projectDir.DIRECTORY_SEPARATOR.'.mtdocker';
        $ports = $this->declaredPorts($mtdockerPath);

        if (is_dir($mtdockerPath) && $requireConfirmation) {
            echo '.mtdocker directory already exists. Do you want to replace it? (y/N): ';
            $handle = fopen('php://stdin', 'r');
            if (false === $handle) {
                return false;
            }
            $response = trim((string) fgets($handle));
            fclose($handle);

            if ('y' !== strtolower($response)) {
                echo "Initialization cancelled.\n";

                return false;
            }

            exec('rm -rf '.escapeshellarg($mtdockerPath));
        }

        if (!is_dir($mtdockerPath)) {
            mkdir($mtdockerPath, 0755, true);
        }

        $dirs = $this->moduleResolver->resolveDirectoriesToCreate($modules);
        foreach ($dirs as $dir) {
            $dirPath = $mtdockerPath.DIRECTORY_SEPARATOR.$dir;
            if (!is_dir($dirPath)) {
                mkdir($dirPath, 0755, true);
            }
        }

        $sharedPath = $this->getSharedPath();
        $filesToCopy = $this->moduleResolver->resolveFilesToCopy($modules);

        foreach ($filesToCopy as $source => $target) {
            $sourcePath = $sharedPath.DIRECTORY_SEPARATOR.$source;
            $targetPath = $mtdockerPath.DIRECTORY_SEPARATOR.$target;

            $targetDir = dirname($targetPath);
            if (!is_dir($targetDir)) {
                mkdir($targetDir, 0755, true);
            }

            if (file_exists($sourcePath)) {
                copy($sourcePath, $targetPath);
            }
        }

        $this->generateEnvFile($modules, $mtdockerPath, $ports);

        $this->saveModuleConfig($modules, $mtdockerPath);

        $this->addToGitignore($modules);

        if (in_array('symfony', $modules, true)) {
            $symfony = new Symfony($this->composer);
            $symfony->configureDoctrine($modules);
            $symfony->configureDoctrineTest();
            $symfony->configureMailer();
            $symfony->configureFramework();
            $symfony->verifyConfiguration();

            // A re-init can move the database port or the project mount, which the PhpStorm connection file has to follow.
            if ($symfony->isTestEnvLocalGenerated()) {
                $containerPath = ModuleResolver::containerPath($modules);

                if (null === $containerPath) {
                    echo "\n⚠️  .env.test.local no longer matches the stack: none of the modules carries PHP.\n";
                    echo '   Tests run from PhpStorm will not reach the database. Add one of: '.implode(', ', array_keys(ModuleResolver::CONTAINER_PATHS)).".\n";
                } elseif (!$symfony->generateTestEnvLocal($mtdockerPath.DIRECTORY_SEPARATOR.'.env', $containerPath)) {
                    echo "\n⚠️  .env.test.local no longer matches the stack: .mtdocker/.env declares no database port.\n";
                    echo "   Tests run from PhpStorm will not reach the database. Delete .env.test.local or add a database module.\n";
                }
            }
        }

        if ($showSuccessMessage) {
            $moduleList = implode(', ', $modules);
            if ($requireConfirmation) {
                echo "Modules [$moduleList] initialized successfully in .mtdocker/\n";
                echo "You can now use: ./vendor/bin/mtdocker up -d\n";
            } else {
                echo "Auto-initialized modules: $moduleList\n";
            }
        }

        return true;
    }

    public function autoInitModules(bool $requireConfirmation = false): void
    {
        $modules = $this->moduleResolver->detectModules();
        echo 'Auto-detected modules: '.implode(', ', $modules)."\n";

        $this->performModuleInitialization($modules, $requireConfirmation);
    }

    public function ensureEnvironment(): void
    {
        $projectDir = $this->composer->getProjectDir();
        $mtdockerPath = $projectDir.DIRECTORY_SEPARATOR.'.mtdocker';
        $modulesJsonPath = $mtdockerPath.DIRECTORY_SEPARATOR.'modules.json';
        $oldComposePath = $mtdockerPath.DIRECTORY_SEPARATOR.'compose.yml';

        if (file_exists($modulesJsonPath)) {
            return;
        }

        if (file_exists($oldComposePath)) {
            echo "Legacy template detected in .mtdocker/. Re-initialization required for module system.\n";
            echo 'Do you want to re-initialize? (y/N): ';
            $handle = fopen('php://stdin', 'r');
            if (false === $handle) {
                return;
            }
            $response = trim((string) fgets($handle));
            fclose($handle);

            if ('y' === strtolower($response)) {
                exec('rm -rf '.escapeshellarg($mtdockerPath));
            } else {
                echo "Cannot continue without module configuration. Please run: mtdocker init\n";
                exit(1);
            }
        }

        echo "No .mtdocker environment found. Initializing...\n";
        $this->autoInitModules();
    }

    /**
     * @param array<string>      $modules
     * @param array<string, int> $ports   ports to keep, by variable name; the others are generated
     */
    public function generateEnvFile(array $modules, string $mtdockerPath, array $ports = []): void
    {
        if (in_array('sandbox', $modules, true)) {
            $this->generateSandboxEnvFile($mtdockerPath);

            return;
        }

        $uid = getmyuid();
        $gid = getmygid();
        $phpVersion = $this->composer->getPhpVersion();
        $phpImage = 'php:'.('' === $phpVersion ? '' : $phpVersion.'-').'apache';
        $projectBaseName = $this->getProjectBaseName();
        $webContainerName = $this->getContainerName();

        $lines = [];
        $lines[] = '# =================================';
        $lines[] = '# USER CONFIGURATION';
        $lines[] = '# =================================';
        $lines[] = "USER_ID=$uid";
        $lines[] = "GROUP_ID=$gid";
        $lines[] = '';
        $lines[] = '# =================================';
        $lines[] = '# DOCKER OPTIMIZATION';
        $lines[] = '# =================================';
        $lines[] = 'DOCKER_BUILDKIT=1';
        $lines[] = 'COMPOSE_DOCKER_CLI_BUILD=1';

        if (in_array('frankenphp', $modules, true)) {
            $frankenphpImage = 'dunglas/frankenphp:'.('' === $phpVersion ? 'latest' : 'php'.$phpVersion);
            $lines[] = "FRANKENPHP_IMAGE=$frankenphpImage";
        } elseif (!in_array('apache-html', $modules, true)) {
            $lines[] = "PHP_IMAGE=$phpImage";
        }

        $lines[] = '';
        $lines[] = '# =================================';
        $lines[] = '# PATHS (absolute, for compose modules)';
        $lines[] = '# =================================';
        $lines[] = "MTDOCKER_PATH=$mtdockerPath";
        $lines[] = 'PROJECT_PATH='.$this->composer->getProjectDir();

        $lines[] = '';
        $lines[] = '# =================================';
        $lines[] = '# CONTAINERS CONFIGURATION';
        $lines[] = '# =================================';
        $lines[] = "CONTAINER_NAME_WEB=$webContainerName";

        if (in_array('postgres', $modules, true) || in_array('pgvector', $modules, true) || in_array('postgis', $modules, true)) {
            $lines[] = "CONTAINER_NAME_POSTGRES=$projectBaseName-postgres";
        }
        if (in_array('mysql', $modules, true)) {
            $lines[] = "CONTAINER_NAME_MYSQL=$projectBaseName-mysql";
        }
        if (in_array('adminer', $modules, true)) {
            $lines[] = "CONTAINER_NAME_ADMINER=$projectBaseName-adminer";
        }
        if (in_array('redis', $modules, true)) {
            $lines[] = "CONTAINER_NAME_REDIS=$projectBaseName-redis";
        }
        if (in_array('mailpit', $modules, true)) {
            $lines[] = "CONTAINER_NAME_MAILPIT=$projectBaseName-mailpit";
        }
        if (in_array('ollama', $modules, true)) {
            $lines[] = "CONTAINER_NAME_OLLAMA=$projectBaseName-ollama";
        }
        if (in_array('gotenberg', $modules, true)) {
            $lines[] = "CONTAINER_NAME_GOTENBERG=$projectBaseName-gotenberg";
        }
        if (in_array('valhalla', $modules, true)) {
            $lines[] = "CONTAINER_NAME_VALHALLA=$projectBaseName-valhalla";
        }
        if (in_array('photon', $modules, true)) {
            $lines[] = "CONTAINER_NAME_PHOTON=$projectBaseName-photon";
        }

        $lines[] = '';
        $lines[] = '# =================================';
        $lines[] = '# PORTS CONFIGURATION';
        $lines[] = '# =================================';

        $projectName = $projectBaseName;
        $webPort = $ports['WEB_PORT'] ?? $this->generatePortFromName($projectName);
        $lines[] = "# Web server (http://localhost:$webPort)";
        $lines[] = "WEB_PORT=$webPort";

        if (in_array('postgres', $modules, true) || in_array('pgvector', $modules, true) || in_array('postgis', $modules, true)) {
            $port = $ports['POSTGRES_PORT'] ?? $this->generatePortFromName($projectName.'-postgres');
            $lines[] = "# PostgreSQL (localhost:$port)";
            $lines[] = "POSTGRES_PORT=$port";
        }
        if (in_array('mysql', $modules, true)) {
            $port = $ports['MYSQL_PORT'] ?? $this->generatePortFromName($projectName.'-mysql');
            $lines[] = "# MySQL (localhost:$port)";
            $lines[] = "MYSQL_PORT=$port";
        }
        if (in_array('adminer', $modules, true)) {
            $port = $ports['ADMINER_PORT'] ?? $this->generatePortFromName($projectName.'-adminer');
            $lines[] = "# Adminer (http://localhost:$port)";
            $lines[] = "ADMINER_PORT=$port";
        }
        if (in_array('redis', $modules, true)) {
            $port = $ports['REDIS_PORT'] ?? $this->generatePortFromName($projectName.'-redis');
            $lines[] = "REDIS_PORT=$port";
        }
        if (in_array('mailpit', $modules, true)) {
            $port = $ports['MAILPIT_PORT'] ?? $this->generatePortFromName($projectName.'-mailpit');
            $smtpPort = $ports['MAILPIT_SMTP_PORT'] ?? $this->generatePortFromName($projectName.'-mailpit-smtp');
            $lines[] = "# MailPit web (http://localhost:$port)";
            $lines[] = "MAILPIT_PORT=$port";
            $lines[] = "MAILPIT_SMTP_PORT=$smtpPort";
        }
        if (in_array('ollama', $modules, true)) {
            $port = $ports['OLLAMA_PORT'] ?? $this->generatePortFromName($projectName.'-ollama');
            $lines[] = "OLLAMA_PORT=$port";
        }
        if (in_array('valhalla', $modules, true)) {
            $port = $ports['VALHALLA_PORT'] ?? $this->generatePortFromName($projectName.'-valhalla');
            $lines[] = "# Valhalla routing (localhost:$port)";
            $lines[] = "VALHALLA_PORT=$port";
        }
        if (in_array('photon', $modules, true)) {
            $port = $ports['PHOTON_PORT'] ?? $this->generatePortFromName($projectName.'-photon');
            $lines[] = "# Photon geocoding (localhost:$port)";
            $lines[] = "PHOTON_PORT=$port";
        }

        if (in_array('postgres', $modules, true) || in_array('pgvector', $modules, true) || in_array('postgis', $modules, true)) {
            $serverVersion = in_array('pgvector', $modules, true) ? '17' : '16';
            $lines[] = '';
            $lines[] = '# =================================';
            $lines[] = '# DATABASE CONFIGURATION';
            $lines[] = '# =================================';
            $lines[] = 'DB_NAME=db';
            $lines[] = 'DB_USER=user';
            $lines[] = 'DB_PASSWORD=password';
            $lines[] = '# Major version: drives the postgres image tag, the data mount point';
            $lines[] = '# and Doctrine server_version (consumed in config/packages/doctrine.yaml).';
            $lines[] = '# Changing it requires removing the postgres-data volume.';
            $lines[] = "DATABASE_SERVER_VERSION=$serverVersion";
        }

        if (in_array('mysql', $modules, true)) {
            $lines[] = '';
            $lines[] = '# =================================';
            $lines[] = '# DATABASE CONFIGURATION';
            $lines[] = '# =================================';
            $lines[] = 'DB_NAME=db';
            $lines[] = 'DB_USER=user';
            $lines[] = 'DB_PASSWORD=password';
            $lines[] = 'DB_ROOT_PASSWORD=root';
            $lines[] = '# Doctrine server_version (consumed in config/packages/doctrine.yaml)';
            $lines[] = 'DATABASE_SERVER_VERSION=8.0';
        }

        if ($this->composer->needsWkhtmltopdf()) {
            $lines[] = '';
            $lines[] = '# =================================';
            $lines[] = '# PDF GENERATION (wkhtmltopdf)';
            $lines[] = '# =================================';
            $lines[] = 'INSTALL_WKHTMLTOPDF=1';
        }

        if (in_array('gotenberg', $modules, true)) {
            $lines[] = '';
            $lines[] = '# =================================';
            $lines[] = '# PDF GENERATION (Gotenberg)';
            $lines[] = '# =================================';
            $lines[] = 'GOTENBERG_URL=http://gotenberg:3000';
        }

        if (in_array('valhalla', $modules, true)) {
            $lines[] = '';
            $lines[] = '# =================================';
            $lines[] = '# ROUTING (Valhalla)';
            $lines[] = '# =================================';
            $lines[] = 'VALHALLA_URL=http://valhalla:8002';
            // Pre-built tile-pack, served read-only. Built outside Docker and
            // dropped here (gitignored, excluded from the image build context).
            $lines[] = 'VALHALLA_TILES_PATH='.$this->composer->getProjectDir().'/var/dev/valhalla/custom_files';
            // File whose presence proves the tile-pack is ready (pre-flight check).
            $lines[] = 'VALHALLA_TILES_SENTINEL=valhalla.json';
        }

        if (in_array('photon', $modules, true)) {
            $lines[] = '';
            $lines[] = '# =================================';
            $lines[] = '# GEOCODING (Photon)';
            $lines[] = '# =================================';
            $lines[] = 'PHOTON_URL=http://photon:2322';
            // Pre-built search index, served read-only. Built/downloaded outside
            // Docker and dropped here (gitignored, excluded from the build context).
            $lines[] = 'PHOTON_DATA_PATH='.$this->composer->getProjectDir().'/var/dev/photon/data';
            // Directory whose presence proves the index is ready (pre-flight check):
            // the prebuilt dump (.tar.bz2) extracts to a photon_data/ subdirectory.
            $lines[] = 'PHOTON_DATA_SENTINEL=photon_data';
        }

        $envContent = implode("\n", $lines)."\n";
        file_put_contents($mtdockerPath.DIRECTORY_SEPARATOR.'.env', $envContent);
    }

    /** @param array<string> $modules */
    public function saveModuleConfig(array $modules, string $mtdockerPath): void
    {
        $configPath = $mtdockerPath.DIRECTORY_SEPARATOR.'modules.json';
        file_put_contents($configPath, json_encode($modules, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    /** @return array<string> */
    public function loadModuleConfig(): array
    {
        $projectDir = $this->composer->getProjectDir();
        $configPath = $projectDir.DIRECTORY_SEPARATOR.'.mtdocker'.DIRECTORY_SEPARATOR.'modules.json';

        if (!file_exists($configPath)) {
            return [];
        }

        $content = (string) file_get_contents($configPath);
        $modules = json_decode($content, true);

        if (!is_array($modules)) {
            return [];
        }

        $strings = [];
        foreach ($modules as $module) {
            if (is_string($module)) {
                $strings[] = $module;
            }
        }

        return $strings;
    }

    /** @param array<string>|null $modules Override the configured module list (e.g. drop valhalla when its tiles are missing). */
    public function dockerComposeCommand(?array $modules = null): string
    {
        $projectDir = $this->composer->getProjectDir();
        $mtdockerPath = $projectDir.DIRECTORY_SEPARATOR.'.mtdocker';
        $modulesPath = $this->getModulesPath();
        $modules ??= $this->loadModuleConfig();

        $envVars = 'DOCKER_BUILDKIT=1 COMPOSE_DOCKER_CLI_BUILD=1 ';
        $envVars .= 'PHP_EXTENSIONS='.escapeshellarg(implode(' ', $this->composer->requiredExtensions())).' ';

        if (in_array('postgres', $modules, true)) {
            $major = $this->postgresMajorVersion($mtdockerPath);
            // PostgreSQL 18+ stores data in a major-version subdirectory and refuses
            // to start on the legacy mount point used by earlier images.
            $dataPath = $major >= 18 ? '/var/lib/postgresql' : '/var/lib/postgresql/data';
            $envVars .= 'POSTGRES_IMAGE_TAG='.$major.' POSTGRES_DATA_PATH='.$dataPath.' ';
        }

        $composeFiles = '';
        $baseFirst = ['frankenphp', 'apache-php', 'apache-html', 'sandbox'];
        $orderedModules = [];

        foreach ($baseFirst as $base) {
            if (in_array($base, $modules, true)) {
                $orderedModules[] = $base;
            }
        }
        foreach ($modules as $module) {
            if (!in_array($module, $baseFirst, true)) {
                $orderedModules[] = $module;
            }
        }

        foreach ($orderedModules as $module) {
            $composeFile = $modulesPath.DIRECTORY_SEPARATOR.'compose.'.$module.'.yml';
            $composeFiles .= ' -f '.$composeFile;
        }

        return $envVars.'docker compose --env-file '.$mtdockerPath.DIRECTORY_SEPARATOR.'.env'.$composeFiles.' --project-name '.$this->getProjectName();
    }

    /**
     * Major version of the PostgreSQL image, read from the single DATABASE_SERVER_VERSION key.
     * Accepts "16", "16.0" or "16.4" and keeps only the major, so the image stays on the
     * latest patch of that branch.
     */
    private function postgresMajorVersion(string $mtdockerPath): int
    {
        $envPath = $mtdockerPath.DIRECTORY_SEPARATOR.'.env';

        if (!is_file($envPath)) {
            return 16;
        }

        $env = (string) file_get_contents($envPath);

        if (1 !== preg_match('/^DATABASE_SERVER_VERSION=(\d+)/m', $env, $matches)) {
            return 16;
        }

        return (int) $matches[1];
    }

    public function getWebPort(): int
    {
        $projectDir = $this->composer->getProjectDir();
        $envPath = $projectDir.DIRECTORY_SEPARATOR.'.mtdocker'.DIRECTORY_SEPARATOR.'.env';

        if (file_exists($envPath)) {
            $envContent = (string) file_get_contents($envPath);
            if (preg_match('/WEB_PORT=(\d+)/', $envContent, $matches)) {
                return (int) $matches[1];
            }
        }

        return 8080;
    }

    public function displayWebLink(): void
    {
        $port = $this->getWebPort();
        echo "\n🚀 Web server is running at: \033]8;;http://localhost:$port\033\\http://localhost:$port\033]8;;\033\\\n\n";
    }

    /**
     * Module list to start: the configured set, minus any module whose external
     * data is not yet in place (graceful skip): valhalla without its tile-pack
     * or photon without its search index — start everything else so the app
     * degrades cleanly (routing/geocoding fall back) instead of a crash-looping
     * container.
     *
     * @return array<string>
     */
    public function upModules(): array
    {
        $modules = $this->loadModuleConfig();

        if (in_array('valhalla', $modules, true) && !$this->valhallaTilesReady()) {
            $this->warnValhallaTilesMissing();
            $modules = array_values(array_filter($modules, static fn (string $m): bool => 'valhalla' !== $m));
        }

        if (in_array('photon', $modules, true) && !$this->photonDataReady()) {
            $this->warnPhotonDataMissing();
            $modules = array_values(array_filter($modules, static fn (string $m): bool => 'photon' !== $m));
        }

        return $modules;
    }

    public function valhallaTilesReady(): bool
    {
        $envPath = $this->composer->getProjectDir().DIRECTORY_SEPARATOR.'.mtdocker'.DIRECTORY_SEPARATOR.'.env';

        if (!file_exists($envPath)) {
            return false;
        }

        $env = (string) file_get_contents($envPath);

        if (1 !== preg_match('/^VALHALLA_TILES_PATH=(.*)$/m', $env, $pathMatch)) {
            return false;
        }

        $path = trim($pathMatch[1]);
        $sentinel = 'valhalla.json';
        if (1 === preg_match('/^VALHALLA_TILES_SENTINEL=(.*)$/m', $env, $sentinelMatch)) {
            $sentinel = trim($sentinelMatch[1]);
        }

        return '' !== $path && file_exists(rtrim($path, '/').'/'.$sentinel);
    }

    private function warnValhallaTilesMissing(): void
    {
        echo "\n⚠️  Valhalla tiles not found — starting without the routing engine.\n";
        echo "    Build the tile-pack (see your project's tile build docs) and place it at\n";
        echo "    var/dev/valhalla/custom_files/ (or set VALHALLA_TILES_PATH), then re-run.\n";
        echo "    Routing features will return 503 until the tiles are present.\n\n";
    }

    public function photonDataReady(): bool
    {
        $envPath = $this->composer->getProjectDir().DIRECTORY_SEPARATOR.'.mtdocker'.DIRECTORY_SEPARATOR.'.env';

        if (!file_exists($envPath)) {
            return false;
        }

        $env = (string) file_get_contents($envPath);

        if (1 !== preg_match('/^PHOTON_DATA_PATH=(.*)$/m', $env, $pathMatch)) {
            return false;
        }

        $path = trim($pathMatch[1]);
        $sentinel = 'photon_data';
        if (1 === preg_match('/^PHOTON_DATA_SENTINEL=(.*)$/m', $env, $sentinelMatch)) {
            $sentinel = trim($sentinelMatch[1]);
        }

        return '' !== $path && file_exists(rtrim($path, '/').'/'.$sentinel);
    }

    private function warnPhotonDataMissing(): void
    {
        echo "\n⚠️  Photon index not found — starting without the geocoder.\n";
        echo "    Build/download the search index (see your project's geocoding docs) and place\n";
        echo "    it at var/dev/photon/data/ (or set PHOTON_DATA_PATH), then re-run.\n";
        echo "    Geocoding features will fall back until the index is present.\n\n";
    }

    public function dockerComposeUp(string $arg2): int
    {
        $this->ensureEnvironment();
        $this->rotateStaleLogs();

        $command = $this->dockerComposeCommand($this->upModules()).' up';
        $command .= $this->webImageLacksDeclaredExtensions() ? ' --build' : '';

        if ('-d' !== $arg2) {
            passthru($command, $exitCode);

            return $exitCode;
        }

        $command .= ' -d 2>&1';

        if ($this->quiet) {
            exec($command, $output, $exitCode);

            if (0 !== $exitCode) {
                $this->reportFailure('starting containers', $exitCode, $output);
            }

            return $exitCode;
        }

        echo "🚀 Starting Docker containers...\n";
        passthru($command, $exitCode);

        echo 0 === $exitCode
            ? "\n✅ All containers started successfully!\n"
            : "\n❌ Error starting containers (exit code: $exitCode)\n";

        return $exitCode;
    }

    /**
     * Whether the web image must be rebuilt before starting, because it lacks an extension that
     * composer.json declares.
     *
     * Compose rebuilds an image only when asked, so an ext-* requirement the image predates would
     * leave Composer refusing every resolution inside the container, naming the extension but
     * never the image. The label written at build time settles the usual case with one inspect;
     * only a label that disagrees costs a run of `php -m`, which says what the image loads.
     */
    private function webImageLacksDeclaredExtensions(): bool
    {
        if ([] === array_intersect(['frankenphp', 'apache-php'], $this->loadModuleConfig())) {
            return false;
        }

        $required = $this->composer->requiredExtensions();
        if ([] === $required) {
            return false;
        }

        $image = $this->getWebImage();
        $label = [];
        $exitCode = 0;
        exec('docker image inspect --format '.escapeshellarg('{{ index .Config.Labels "mtdocker.php-extensions" }}').' '.escapeshellarg($image).' 2>/dev/null', $label, $exitCode);

        if (0 !== $exitCode || implode(' ', $required) === trim(implode('', $label))) {
            return false;
        }

        $loaded = [];
        exec('docker run --rm --entrypoint php '.escapeshellarg($image).' -m 2>&1', $loaded, $exitCode);

        if (0 !== $exitCode) {
            echo sprintf(
                "\n❌ Could not list the extensions loaded by %s (exit code: %d), so its match with composer.json is unknown:\n%s\n\n",
                $image,
                $exitCode,
                implode("\n", array_slice($loaded, -5)),
            );

            return false;
        }

        $missing = array_values(array_diff($required, array_map(Composer::normalizeExtensionName(...), $loaded)));
        if ([] === $missing) {
            return false;
        }

        $dockerfile = $this->composer->getProjectDir().DIRECTORY_SEPARATOR.'.mtdocker'.DIRECTORY_SEPARATOR.'php'.DIRECTORY_SEPARATOR.'Dockerfile';
        if (!is_file($dockerfile) || !str_contains((string) file_get_contents($dockerfile), 'PHP_EXTENSIONS')) {
            echo sprintf(
                "\n❌ Image %s lacks %s, declared in composer.json, and .mtdocker/php/Dockerfile does not install the ext-* requirements.\n   Run 'mtdocker init' to regenerate it, then 'mtdocker up -d'.\n\n",
                $image,
                implode(', ', $missing),
            );

            return false;
        }

        echo sprintf("🔧 Image %s lacks %s, declared in composer.json: rebuilding it.\n", $image, implode(', ', $missing));

        return true;
    }

    /**
     * Rotates the development logs when the containers are brought up.
     *
     * A running stack is left alone by every other command, so bringing it up is the gesture
     * that opens a working session: what a previous day wrote is no longer what anyone reads.
     * The size ceiling covers the other case, a single day verbose enough to reach hundreds of
     * megabytes on its own.
     *
     * One generation is kept, and nothing is deleted. This runs while the containers are down,
     * so no process holds the file open and renaming is safe, where a live rotation would have
     * needed the writer to reopen its handle.
     */
    private function rotateStaleLogs(): void
    {
        $logDir = $this->composer->getProjectDir().DIRECTORY_SEPARATOR.'var'.DIRECTORY_SEPARATOR.'log';

        if (!is_dir($logDir)) {
            return;
        }

        $ceiling = $this->logSizeCeiling();
        $today = date('Y-m-d');
        $logs = glob($logDir.DIRECTORY_SEPARATOR.'*.log');

        foreach (false !== $logs ? $logs : [] as $log) {
            $size = filesize($log);
            $modified = filemtime($log);

            if (false === $size || false === $modified || 0 === $size) {
                continue;
            }

            $fromAnotherDay = date('Y-m-d', $modified) !== $today;
            $overCeiling = $ceiling > 0 && $size > $ceiling;

            if (!$fromAnotherDay && !$overCeiling) {
                continue;
            }

            if (!rename($log, $log.'.1')) {
                echo sprintf("Could not rotate %s: check its permissions.\n", $log);
                continue;
            }

            echo sprintf(
                "🗄  %s (%s) rotated to %s.1\n",
                basename($log),
                $this->humanSize($size),
                basename($log),
            );
        }
    }

    /**
     * Size above which a log is rotated without waiting for the next day, in bytes.
     *
     * Read from LOG_ROTATE_MAX_MB in .mtdocker/.env, where 0 disables the ceiling and leaves the
     * daily rotation alone. A value that is not a number is a configuration mistake, and saying
     * so beats rotating on a silently assumed default.
     */
    private function logSizeCeiling(): int
    {
        $envPath = $this->composer->getProjectDir().DIRECTORY_SEPARATOR.'.mtdocker'.DIRECTORY_SEPARATOR.'.env';

        if (!is_file($envPath)) {
            return self::DEFAULT_LOG_CEILING_MB * 1024 * 1024;
        }

        $env = (string) file_get_contents($envPath);

        if (1 !== preg_match('/^LOG_ROTATE_MAX_MB=(.*)$/m', $env, $matches)) {
            return self::DEFAULT_LOG_CEILING_MB * 1024 * 1024;
        }

        $value = trim($matches[1]);

        if (1 !== preg_match('/^\d+$/', $value)) {
            echo sprintf("LOG_ROTATE_MAX_MB must be a whole number of megabytes, got \"%s\".\n", $value);

            return self::DEFAULT_LOG_CEILING_MB * 1024 * 1024;
        }

        return (int) $value * 1024 * 1024;
    }

    private function humanSize(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? sprintf('%.0f MB', $bytes / 1024 / 1024)
            : sprintf('%.0f kB', $bytes / 1024);
    }

    public function dockerComposeDown(): int
    {
        $this->ensureEnvironment();

        // Compose reports each container it stops on stderr: in quiet mode those lines would
        // interleave with the report of the command that just ran, so they are kept back
        // unless stopping fails.
        exec($this->dockerComposeCommand().' down'.($this->quiet ? ' 2>&1' : ''), $output, $exitCode);

        if (0 !== $exitCode) {
            $this->reportFailure('stopping containers', $exitCode, $output);
        }

        return $exitCode;
    }

    public function dockerComposePs(string $options = ''): int
    {
        $this->ensureEnvironment();
        passthru(rtrim($this->dockerComposeCommand().' ps '.$options), $exitCode);

        return $exitCode;
    }

    public function isDockerUp(): bool
    {
        return str_contains((string) exec('docker compose ls | grep '.$this->getProjectName()), $this->getProjectName());
    }

    /**
     * Runs the callback in a started stack, and stops the stack only if this call started it.
     *
     * @param callable(): int $callback
     */
    public function whileUp(callable $callback): int
    {
        if ($this->isDockerUp()) {
            return $callback();
        }

        $exitCode = $this->dockerComposeUp('-d');

        if (0 === $exitCode) {
            $exitCode = $callback();
        }

        $this->dockerComposeDown();

        return $exitCode;
    }

    public function runFirstTimeSetup(): bool
    {
        $projectDir = $this->composer->getProjectDir();
        $markerPath = $projectDir.DIRECTORY_SEPARATOR.'.mtdocker'.DIRECTORY_SEPARATOR.'.setup-done';

        if (file_exists($markerPath)) {
            return true;
        }

        $modules = $this->loadModuleConfig();
        if ([] === $modules) {
            return true;
        }

        $containerName = $this->getContainerName();
        $isSymfony = in_array('symfony', $modules, true);
        $hasDb = in_array('postgres', $modules, true)
            || in_array('pgvector', $modules, true)
            || in_array('postgis', $modules, true)
            || in_array('mysql', $modules, true);

        /** @var array<string> $failures */
        $failures = [];

        if (!is_dir($projectDir.DIRECTORY_SEPARATOR.'vendor')) {
            $this->runSetupStep(
                'Installing Composer dependencies...',
                'docker exec '.escapeshellarg($containerName).' composer install --no-interaction',
                $failures,
            );
        }

        if ($isSymfony) {
            if ($this->composer->hasFile('package.json') && !is_dir($projectDir.DIRECTORY_SEPARATOR.'node_modules')) {
                $this->runSetupStep(
                    'Installing npm dependencies...',
                    'docker exec '.escapeshellarg($containerName).' npm install',
                    $failures,
                );
            }

            if ($this->composer->hasPackage('symfonycasts/tailwind-bundle')) {
                $this->runSetupStep(
                    'Building Tailwind CSS...',
                    'docker exec '.escapeshellarg($containerName).' php bin/console tailwind:build',
                    $failures,
                );
            }

            if ($hasDb && $this->composer->hasPackage('doctrine/doctrine-migrations-bundle')) {
                if (!$this->waitForDatabase($modules)) {
                    $failures[] = 'database never became ready (test migrations skipped)';
                } elseif ($this->runSetupStep('Rebuilding the test database...', $this->rebuildTestDatabaseCommand($modules), $failures)) {
                    $this->runSetupStep(
                        'Running test database migrations...',
                        'docker exec '.escapeshellarg($containerName).' php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration --env=test',
                        $failures,
                    );
                }
            }
        }

        if ([] !== $failures) {
            echo "\n❌ First-time setup incomplete:\n";
            foreach ($failures as $failure) {
                echo '   - '.$failure."\n";
            }
            echo "   .mtdocker/.setup-done was NOT written: the next `mtdocker up -d` runs the setup again.\n";

            return false;
        }

        file_put_contents($markerPath, date('Y-m-d H:i:s')."\n");
        if (!$this->quiet) {
            echo "First-time setup completed.\n";
        }

        return true;
    }

    /**
     * The database volume outlives .mtdocker/, and with it a test database whose tables the migration
     * registry may ignore: only an empty one is sure to accept every migration.
     *
     * db_test is named here rather than resolved by Doctrine: a project without the _test suffix would
     * have its development database dropped. The script is read from the package because a running
     * container keeps the mount of the .mtdocker/ that `init` has replaced.
     *
     * @param array<string> $modules
     */
    private function rebuildTestDatabaseCommand(array $modules): string
    {
        if (in_array('mysql', $modules, true)) {
            $module = 'mysql';
            $drop = 'DROP DATABASE IF EXISTS db_test;';
            $client = escapeshellarg($this->getProjectBaseName().'-mysql')
                .' sh -c '.escapeshellarg('MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec mysql -u root');
        } else {
            $module = current(array_intersect(['pgvector', 'postgis'], $modules)) ?: 'postgres';
            $drop = 'DROP DATABASE IF EXISTS db_test WITH (FORCE);';
            $client = escapeshellarg($this->getProjectBaseName().'-postgres')
                .' psql -q -v ON_ERROR_STOP=1 -U user -d db';
        }

        $script = $this->getSharedPath().DIRECTORY_SEPARATOR.'db'.DIRECTORY_SEPARATOR.'init-user-'.$module.'.sql';

        return '{ echo '.escapeshellarg($drop).'; cat '.escapeshellarg($script).'; } | docker exec -i '.$client;
    }

    /**
     * @param array<string> $failures
     */
    private function runSetupStep(string $label, string $command, array &$failures): bool
    {
        if (!$this->quiet) {
            echo $label."\n";
        }

        $exitCode = 0;
        $output = [];

        if ($this->quiet) {
            exec($command.' 2>&1', $output, $exitCode);
        } else {
            passthru($command.' 2>&1', $exitCode);
        }

        if (0 === $exitCode) {
            return true;
        }

        $failures[] = rtrim($label, '.').' (exit code: '.$exitCode.')';

        if ($this->quiet && [] !== $output) {
            echo "\n".$label."\n";
            echo implode("\n", array_slice($output, -15))."\n";
        }

        return false;
    }

    /**
     * Probed over TCP: while an image initialises a fresh volume, its temporary server answers on the
     * socket only, and the init scripts are still creating db_test.
     *
     * @param array<string> $modules
     */
    private function waitForDatabase(array $modules): bool
    {
        if (in_array('postgres', $modules, true) || in_array('pgvector', $modules, true) || in_array('postgis', $modules, true)) {
            $dbContainer = $this->getProjectBaseName().'-postgres';
            $probe = 'docker exec '.escapeshellarg($dbContainer).' pg_isready -h 127.0.0.1 -U user 2>/dev/null';
        } elseif (in_array('mysql', $modules, true)) {
            $dbContainer = $this->getProjectBaseName().'-mysql';
            $probe = 'docker exec '.escapeshellarg($dbContainer).' mysqladmin ping -h 127.0.0.1 -u user -ppassword 2>/dev/null';
        } else {
            return true;
        }

        for ($i = 0; $i < 30; ++$i) {
            $output = [];
            $exitCode = 0;
            exec($probe, $output, $exitCode);
            if (0 === $exitCode) {
                return true;
            }
            sleep(1);
        }

        echo "\n❌ Database container \"$dbContainer\" did not accept connections within 30 seconds.\n";

        return false;
    }

    /**
     * Ports of the .env of this project, by variable name. They are kept without checking that they are
     * free: one that answers is most often held by the stack of the project itself, and Docker releases
     * it a few seconds after `down`. A .env copied from another project keeps nothing, since both would
     * claim the same ports.
     *
     * @return array<string, int>
     */
    private function declaredPorts(string $mtdockerPath): array
    {
        $envPath = $mtdockerPath.DIRECTORY_SEPARATOR.'.env';
        if (!is_file($envPath)) {
            return [];
        }

        $env = (string) file_get_contents($envPath);
        if (!str_contains($env, 'PROJECT_PATH='.$this->composer->getProjectDir()."\n")) {
            return [];
        }

        preg_match_all('/^([A-Z_]+_PORT)=(\d+)$/m', $env, $matches);

        return array_combine($matches[1], array_map(intval(...), $matches[2]));
    }

    private function generatePortFromName(string $name): int
    {
        $hash = md5($name);
        $port = 1024 + (hexdec(substr($hash, 0, 4)) % 48128);

        return $this->findAvailablePortFromBase($port);
    }

    private function findAvailablePortFromBase(int $basePort): int
    {
        for ($port = $basePort; $port < $basePort + 100; ++$port) {
            $connection = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1);
            if (!$connection) {
                return $port;
            }
            fclose($connection);
        }

        return $basePort;
    }

    public function getSandboxContainerName(): string
    {
        return $this->getProjectBaseName().'-sandbox';
    }

    private function generateSandboxEnvFile(string $mtdockerPath): void
    {
        $phpVersion = $this->composer->getPhpVersion();

        $lines = [];
        $lines[] = '# =================================';
        $lines[] = '# PHP VERSION';
        $lines[] = '# =================================';
        $lines[] = 'PHP_VERSION_TAG='.('' === $phpVersion ? '8.4' : $phpVersion);
        $lines[] = '';
        $lines[] = '# =================================';
        $lines[] = '# PATHS';
        $lines[] = '# =================================';
        $lines[] = 'PROJECT_PATH='.$this->composer->getProjectDir();
        $lines[] = '';
        $lines[] = '# =================================';
        $lines[] = '# CONTAINER CONFIGURATION';
        $lines[] = '# =================================';
        $lines[] = 'CONTAINER_NAME_SANDBOX='.$this->getSandboxContainerName();

        $envContent = implode("\n", $lines)."\n";
        file_put_contents($mtdockerPath.DIRECTORY_SEPARATOR.'.env', $envContent);
    }

    public function initSandboxFiles(): void
    {
        $projectDir = $this->composer->getProjectDir();
        $sharedPath = $this->getSharedPath().DIRECTORY_SEPARATOR.'sandbox';

        $sandboxPath = $projectDir.DIRECTORY_SEPARATOR.'sandbox.php';
        if (!file_exists($sandboxPath)) {
            copy($sharedPath.DIRECTORY_SEPARATOR.'sandbox.php', $sandboxPath);
        }

        $runPath = $projectDir.DIRECTORY_SEPARATOR.'run';
        if (!file_exists($runPath)) {
            file_put_contents($runPath, "#!/bin/bash\n./mtdocker sandbox\n");
            chmod($runPath, 0755);
        }
    }

    public function ensureSandboxEnvironment(): void
    {
        $modules = $this->loadModuleConfig();

        if (in_array('sandbox', $modules, true)) {
            return;
        }

        $this->performModuleInitialization(['sandbox'], false, false);
        $this->initSandboxFiles();
    }

    public function isSandboxUp(): bool
    {
        $containerName = $this->getSandboxContainerName();
        exec('docker ps --filter name='.escapeshellarg($containerName).' --filter status=running --format "{{.Names}}"', $output);

        return in_array($containerName, $output, true);
    }

    public function sandboxUp(): int
    {
        exec($this->dockerComposeCommand().' up -d 2>&1', $output, $exitCode);

        if (0 !== $exitCode) {
            $this->reportFailure('starting the sandbox', $exitCode, $output);
        }

        return $exitCode;
    }

    public function sandboxDown(): void
    {
        exec($this->dockerComposeCommand().' down 2>&1', $output, $exitCode);

        if (0 !== $exitCode) {
            $this->reportFailure('stopping the sandbox', $exitCode, $output);
        }
    }

    /** @param array<string> $output */
    private function reportFailure(string $action, int $exitCode, array $output): void
    {
        echo "Error $action (exit code: $exitCode)\n".implode("\n", array_slice($output, -15))."\n";
    }
}
