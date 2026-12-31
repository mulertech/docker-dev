<?php

namespace MulerTech\DockerDev\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Bookmarks, IDE connections and a WebAuthn origin all name a port: `init` keeps those the project
 * already has, even when they answer because its own stack is running or has just stopped.
 */
final class PortAllocationTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtdocker-test-'.bin2hex(random_bytes(6));
        $this->createProject('project');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->directory));
    }

    public function testInitKeepsThePortsOfTheProjectWhileTheyAreStillInUse(): void
    {
        $ports = $this->init('project', 'frankenphp,postgres,mailpit');
        self::assertSame(['WEB_PORT', 'POSTGRES_PORT', 'MAILPIT_PORT', 'MAILPIT_SMTP_PORT'], array_keys($ports));

        $listeners = array_map($this->listen(...), $ports);
        $portsAfter = $this->init('project', 'frankenphp,postgres,mailpit');
        array_map(fclose(...), $listeners);

        self::assertSame($ports, $portsAfter);
    }

    public function testInitGivesAPortToAnAddedModuleOnly(): void
    {
        $ports = $this->init('project', 'frankenphp');
        $listener = $this->listen($ports['WEB_PORT']);
        $portsAfter = $this->init('project', 'frankenphp,adminer');
        fclose($listener);

        self::assertSame(['WEB_PORT', 'ADMINER_PORT'], array_keys($portsAfter));
        self::assertSame($ports['WEB_PORT'], $portsAfter['WEB_PORT']);
    }

    /** Both projects would otherwise claim the same ports, and only one of them could start. */
    public function testACopiedProjectDoesNotKeepThePortsOfTheOriginal(): void
    {
        $ports = $this->init('project', 'frankenphp');
        $this->createProject('copy');
        mkdir($this->directory.'/copy/.mtdocker');
        copy($this->directory.'/project/.mtdocker/.env', $this->directory.'/copy/.mtdocker/.env');

        self::assertNotSame($ports, $this->init('copy', 'frankenphp'));
    }

    private function createProject(string $name): void
    {
        mkdir($this->directory.'/'.$name, 0755, true);
        file_put_contents($this->directory.'/'.$name.'/composer.json', '{"require": {"php": "^8.4"}}');
    }

    /** @return array<string, int> */
    private function init(string $project, string $modules): array
    {
        exec(sprintf(
            'cd %s && echo y | %s %s init %s 2>&1',
            escapeshellarg($this->directory.'/'.$project),
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__).'/mtdocker'),
            escapeshellarg($modules),
        ), $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));

        $env = (string) file_get_contents($this->directory.'/'.$project.'/.mtdocker/.env');
        preg_match_all('/^([A-Z_]+_PORT)=(\d+)$/m', $env, $matches);

        return array_combine($matches[1], array_map(intval(...), $matches[2]));
    }

    /** @return resource */
    private function listen(int $port)
    {
        $listener = stream_socket_server('tcp://127.0.0.1:'.$port);
        self::assertIsResource($listener);

        return $listener;
    }
}
