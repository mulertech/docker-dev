<?php

namespace MulerTech\DockerDev\Tests;

use MulerTech\DockerDev\Composer;
use MulerTech\DockerDev\Docker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The database volume outlives .mtdocker/, so the setup meets a test database it did not build.
 * A `docker` stub placed first in the PATH stands for the containers: the file `tables` is a
 * schema the migration registry ignores, the file `database` is db_test itself.
 */
final class FirstTimeSetupTest extends TestCase
{
    private const string DOCKER_STUB = <<<'SH'
        #!/bin/sh
        state=$(dirname "$0")
        echo "$*" >> "$state/calls"
        case "$*" in
            *doctrine:migrations:migrate*)
                [ -f "$state/database" ] || { echo 'database "db_test" does not exist'; exit 1; }
                [ ! -f "$state/tables" ] || { echo 'relation "user" already exists'; exit 7; }
                ;;
            *pg_isready*|*mysqladmin*) ;;
            *psql*|*mysql*)
                [ ! -f "$state/refuse-sql" ] || { echo 'permission denied'; exit 3; }
                sql=$(cat)
                printf '%s\n' "$sql" >> "$state/sql"
                case "$sql" in *'DROP DATABASE IF EXISTS db_test'*) rm -f "$state/tables" "$state/database" ;; esac
                case "$sql" in *'CREATE DATABASE'*db_test*) touch "$state/database" ;; esac
                ;;
        esac
        SH;

    private string $projectDir;
    private string $binDir;
    private string $previousCwd;
    private string $previousPath;

    protected function setUp(): void
    {
        $this->previousCwd = (string) getcwd();
        $this->previousPath = (string) getenv('PATH');
        $this->projectDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtdocker-test-'.bin2hex(random_bytes(6));
        $this->binDir = $this->projectDir.'/bin';

        mkdir($this->projectDir.'/.mtdocker', 0755, true);
        mkdir($this->projectDir.'/vendor');
        mkdir($this->binDir);
        file_put_contents(
            $this->projectDir.'/composer.json',
            '{"require": {"doctrine/doctrine-migrations-bundle": "^4.0"}}',
        );
        file_put_contents($this->binDir.'/docker', self::DOCKER_STUB);
        chmod($this->binDir.'/docker', 0755);
        touch($this->binDir.'/database');

        chdir($this->projectDir);
        putenv('PATH='.$this->binDir.PATH_SEPARATOR.$this->previousPath);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->previousPath);
        chdir($this->previousCwd);
        exec('rm -rf '.escapeshellarg($this->projectDir));
    }

    #[DataProvider('databaseModules')]
    public function testSetupCompletesOnATestDatabaseWhoseTablesTheRegistryIgnores(string $module): void
    {
        touch($this->binDir.'/tables');

        $this->runSetup($module);

        self::assertFileExists($this->marker());
    }

    #[DataProvider('databaseModules')]
    public function testOnlyTheTestDatabaseIsDropped(string $module): void
    {
        $this->runSetup($module);

        preg_match_all('/DROP\h+DATABASE\h+IF\h+EXISTS\h+(\w+)/', $this->read('sql'), $matches);
        self::assertSame(['db_test'], $matches[1]);
    }

    /** @return iterable<string, array{string}> */
    public static function databaseModules(): iterable
    {
        yield 'postgres' => ['postgres'];
        yield 'pgvector' => ['pgvector'];
        yield 'postgis' => ['postgis'];
        yield 'mysql' => ['mysql'];
    }

    #[DataProvider('extensions')]
    public function testRebuiltDatabaseCarriesTheExtensionOfItsModule(string $module, string $extension): void
    {
        $this->runSetup($module);

        self::assertMatchesRegularExpression(
            '/\\\\c db_test\s+CREATE EXTENSION IF NOT EXISTS '.$extension.';/',
            $this->read('sql'),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function extensions(): iterable
    {
        yield 'pgvector' => ['pgvector', 'vector'];
        yield 'postgis' => ['postgis', 'postgis'];
    }

    /**
     * While an image initialises a fresh volume, its temporary server answers on the socket only.
     */
    #[DataProvider('databaseModules')]
    public function testReadinessIsProbedOverTcp(string $module): void
    {
        $this->runSetup($module);

        self::assertMatchesRegularExpression('/(pg_isready|mysqladmin ping) -h 127\.0\.0\.1/', $this->read('calls'));
    }

    public function testMigrationsAreSkippedWhenTheTestDatabaseCannotBeRebuilt(): void
    {
        touch($this->binDir.'/refuse-sql');
        $this->expectOutputRegex('/permission denied.*Rebuilding the test database \(exit code: 3\)/s');

        $this->runSetup('postgres');

        self::assertFileDoesNotExist($this->marker());
        self::assertStringNotContainsString('doctrine:migrations:migrate', $this->read('calls'));
    }

    public function testCompletedSetupLeavesTheTestDatabaseAlone(): void
    {
        touch($this->marker());

        $this->runSetup('postgres');

        self::assertFileDoesNotExist($this->binDir.'/calls');
    }

    private function runSetup(string $module): void
    {
        file_put_contents(
            $this->projectDir.'/.mtdocker/modules.json',
            (string) json_encode(['frankenphp', 'symfony', $module]),
        );

        $docker = new Docker(new Composer());
        $docker->setQuiet(true);
        $docker->runFirstTimeSetup();
    }

    private function marker(): string
    {
        return $this->projectDir.'/.mtdocker/.setup-done';
    }

    private function read(string $file): string
    {
        return (string) file_get_contents($this->binDir.'/'.$file);
    }
}
