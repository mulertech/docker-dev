<?php

namespace MulerTech\DockerDev\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The entrypoint of the database images runs the files of /docker-entrypoint-initdb.d and ignores
 * its subdirectories, so the files of .mtdocker/sql/ reach it through a script of the package.
 */
final class UserSqlTest extends TestCase
{
    private const string MODULES = __DIR__.'/../templates/modules';
    private const string INIT_DIR = '/docker-entrypoint-initdb.d/';

    #[DataProvider('databaseModules')]
    public function testTheImageRunsTheFilesOfTheProject(string $module): void
    {
        $volumes = $this->volumes($module);
        $directory = $volumes['${MTDOCKER_PATH}/sql'];
        self::assertStringStartsNotWith(self::INIT_DIR, $directory);

        $entrypoint = (string) tempnam(sys_get_temp_dir(), 'mtdocker-entrypoint-');
        file_put_contents($entrypoint, "docker_setup_env() { :; }\ndocker_process_init_files() { echo \"\$@\"; }\n");
        $output = [];
        foreach ($volumes as $source => $target) {
            if (str_starts_with($source, '../') && str_starts_with($target, self::INIT_DIR)) {
                $script = str_replace(
                    '/usr/local/bin/docker-entrypoint.sh',
                    $entrypoint,
                    (string) file_get_contents(self::MODULES.'/'.$source),
                );
                exec('bash -c '.escapeshellarg($script), $output);
            }
        }
        unlink($entrypoint);

        self::assertSame([$directory.'/*'], $output);
    }

    #[DataProvider('databaseModules')]
    public function testTheProjectFilesRunAfterTheScriptsOfTheImage(string $module): void
    {
        $scripts = [self::INIT_DIR.'10_postgis.sh'];
        foreach ($this->volumes($module) as $target) {
            if (str_starts_with($target, self::INIT_DIR)) {
                $scripts[] = $target;
            }
        }
        sort($scripts);

        self::assertSame(self::INIT_DIR.'20-user-sql.sh', end($scripts));
    }

    public function testTheScriptRunsOnItsOwn(): void
    {
        self::assertTrue(is_executable(self::MODULES.'/../shared/db/run-user-sql.sh'));
    }

    /** @return iterable<string, array{string}> */
    public static function databaseModules(): iterable
    {
        yield 'postgres' => ['postgres'];
        yield 'pgvector' => ['pgvector'];
        yield 'postgis' => ['postgis'];
        yield 'mysql' => ['mysql'];
    }

    /** @return array<string, string> */
    private function volumes(string $module): array
    {
        $compose = (string) file_get_contents(self::MODULES.'/compose.'.$module.'.yml');
        preg_match_all('~^\h+- ((?:\$\{MTDOCKER_PATH}|\.\.)/[^:\s]+):(/[^:\s]+)~m', $compose, $matches);

        return array_combine($matches[1], $matches[2]);
    }
}
