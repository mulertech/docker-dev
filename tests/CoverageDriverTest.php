<?php

namespace MulerTech\DockerDev\Tests;

use MulerTech\DockerDev\Application;
use MulerTech\DockerDev\Composer;
use MulerTech\DockerDev\Docker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An active pcov crashes the threads of FrankenPHP under load (exit code 139): the server runs with
 * it disabled, and PHPUnit, alone in its process, enables it.
 */
final class CoverageDriverTest extends TestCase
{
    private const string MODULES = __DIR__.'/../templates/modules';

    private string $projectDir;
    private string $previousCwd;
    private string $previousPath;

    protected function setUp(): void
    {
        $this->previousCwd = (string) getcwd();
        $this->previousPath = (string) getenv('PATH');
        $this->projectDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtdocker-test-'.bin2hex(random_bytes(6));

        mkdir($this->projectDir.'/.mtdocker', 0755, true);
        mkdir($this->projectDir.'/bin');
        file_put_contents($this->projectDir.'/composer.json', '{"require": {"php": "^8.4"}}');
        file_put_contents($this->projectDir.'/.mtdocker/modules.json', '["frankenphp"]');
        touch($this->projectDir.'/.mtdocker/.setup-done');
        chdir($this->projectDir);

        $project = new Docker(new Composer())->getProjectName();
        file_put_contents(
            $this->projectDir.'/bin/docker',
            "#!/bin/sh\ncase \"\$*\" in \"compose ls\"*) echo ".$project." ;; *) echo \"\$*\" ;; esac\n",
        );
        chmod($this->projectDir.'/bin/docker', 0755);
        putenv('PATH='.$this->projectDir.'/bin'.PATH_SEPARATOR.$this->previousPath);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->previousPath);
        chdir($this->previousCwd);
        exec('rm -rf '.escapeshellarg($this->projectDir));
    }

    public function testFrankenPhpServesWithPcovDisabled(): void
    {
        $compose = (string) file_get_contents(self::MODULES.'/compose.frankenphp.yml');
        preg_match_all('~^\h+- (\.\./[^:\s]+):/usr/local/etc/php/conf\.d/[^:\s]+\.ini(?::ro)?$~m', $compose, $matches);

        $settings = [];
        foreach ($matches[1] as $source) {
            $settings = [...$settings, ...(array) parse_ini_file(self::MODULES.'/'.$source)];
        }

        self::assertSame('0', $settings['pcov.enabled'] ?? null);
    }

    /** `test` counts as well: a project may declare its coverage report in phpunit.xml. */
    #[DataProvider('phpUnitCommands')]
    public function testPhpUnitRunsWithPcovEnabled(string $command): void
    {
        $this->expectOutputRegex('~^exec .* php -d pcov\.enabled=1 \./vendor/bin/phpunit( |$)~m');

        self::assertSame(0, new Application()->run(['mtdocker', $command]));
    }

    /** @return iterable<string, array{string}> */
    public static function phpUnitCommands(): iterable
    {
        yield 'test' => ['test'];
        yield 'test-ai' => ['test-ai'];
        yield 'test-coverage' => ['test-coverage'];
        yield 'test-coverage-ai' => ['test-coverage-ai'];
    }
}
