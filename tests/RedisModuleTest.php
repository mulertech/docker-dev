<?php

namespace MulerTech\DockerDev\Tests;

use MulerTech\DockerDev\Composer;
use MulerTech\DockerDev\ModuleResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A Symfony application caches on the file system by default: Redis is a service it asks for. */
final class RedisModuleTest extends TestCase
{
    private string $projectDir;
    private string $previousCwd;

    protected function setUp(): void
    {
        $this->previousCwd = (string) getcwd();
        $this->projectDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtdocker-test-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir);
        chdir($this->projectDir);
    }

    protected function tearDown(): void
    {
        chdir($this->previousCwd);
        exec('rm -rf '.escapeshellarg($this->projectDir));
    }

    /**
     * The image declares /data as a volume: with nothing mounted there, Docker creates an anonymous one
     * for each new container, and `down` leaves it behind.
     */
    public function testTheDataDirectoryIsMountedSoThatNoAnonymousVolumeIsCreated(): void
    {
        $compose = (string) file_get_contents(__DIR__.'/../templates/modules/compose.redis.yml');

        self::assertMatchesRegularExpression('/^    tmpfs:\n      - \/data$/m', $compose);
    }

    /**
     * @param array<string, string> $require
     * @param list<string>          $expected
     */
    #[DataProvider('symfonyProjects')]
    public function testASymfonyProjectRunsWithoutRedis(array $require, array $expected): void
    {
        self::assertSame($expected, $this->detect(['require' => $require]));
    }

    /** @return iterable<string, array{array<string, string>, list<string>}> */
    public static function symfonyProjects(): iterable
    {
        $symfony = ['symfony/framework-bundle' => '^8.1'];

        yield 'standard' => [$symfony, ['frankenphp', 'symfony', 'postgres', 'mailpit', 'adminer']];
        yield 'AI' => [
            [...$symfony, 'yethee/tiktoken' => '^1.0'],
            ['frankenphp', 'symfony', 'pgvector', 'ollama', 'mailpit', 'adminer'],
        ];
        yield 'spatial' => [
            [...$symfony, 'jsor/doctrine-postgis' => '^2.0'],
            ['frankenphp', 'symfony', 'postgis', 'mailpit', 'adminer'],
        ];
    }

    public function testAProjectAsksForRedisInItsComposerFile(): void
    {
        $modules = $this->detect([
            'require' => ['symfony/framework-bundle' => '^8.1'],
            'extra' => ['mtdocker' => ['modules' => ['redis']]],
        ]);

        self::assertSame(['frankenphp', 'symfony', 'postgres', 'mailpit', 'adminer', 'redis'], $modules);
    }

    /**
     * @param array<string, mixed> $composer
     *
     * @return array<string>
     */
    private function detect(array $composer): array
    {
        file_put_contents($this->projectDir.'/composer.json', json_encode($composer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return (new ModuleResolver(new Composer()))->detectModules();
    }
}
