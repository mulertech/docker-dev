<?php

namespace MulerTech\DockerDev\Tests;

use MulerTech\DockerDev\Composer;
use MulerTech\DockerDev\Symfony;
use PHPUnit\Framework\TestCase;

final class SymfonyTest extends TestCase
{
    private const string BASE_CONFIG = <<<'YAML'
        doctrine:
            dbal:
                connections:
                    default:
                        # Modified by mulertech/docker-dev package for Docker environment
                        host: '%env(default::DATABASE_HOST)%'
                        password: '%env(trim:file:DATABASE_PASSWORD_FILE)%'
                        driver: 'pdo_pgsql'

        YAML;

    private string $projectDir;
    private string $previousCwd;

    protected function setUp(): void
    {
        $this->previousCwd = (string) getcwd();
        $this->projectDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtdocker-test-'.bin2hex(random_bytes(6));
        mkdir($this->projectDir.'/config/packages', 0755, true);
        mkdir($this->projectDir.'/.mtdocker', 0755, true);
        file_put_contents($this->projectDir.'/composer.json', '{}');
        chdir($this->projectDir);
    }

    protected function tearDown(): void
    {
        chdir($this->previousCwd);
        exec('rm -rf '.escapeshellarg($this->projectDir));
    }

    public function testDoctrineTestLeavesTheMountedSecretAsTheOnlyPasswordSource(): void
    {
        $this->writeDoctrine(self::BASE_CONFIG);

        $this->symfony()->configureDoctrineTest();

        self::assertSame(self::BASE_CONFIG, $this->readDoctrine());
    }

    public function testDoctrineTestRemovesAPasswordOverrideNestedInTheTestConnection(): void
    {
        $this->writeDoctrine(self::BASE_CONFIG.<<<'YAML'
            when@test:
                doctrine:
                    dbal:
                        connections:
                            default: &test_connection
                                password: '%env(DATABASE_PASSWORD)%'
                                # "TEST_TOKEN" is typically set by ParaTest
                                dbname_suffix: '_test%env(default::TEST_TOKEN)%'
                            alerting: *test_connection

            YAML);

        $this->symfony()->configureDoctrineTest();

        self::assertSame(self::BASE_CONFIG.<<<'YAML'
            when@test:
                doctrine:
                    dbal:
                        connections:
                            default: &test_connection
                                # "TEST_TOKEN" is typically set by ParaTest
                                dbname_suffix: '_test%env(default::TEST_TOKEN)%'
                            alerting: *test_connection

            YAML, $this->readDoctrine());
    }

    public function testDoctrineTestRemovesAWhenTestBlockHoldingOnlyThePasswordOverride(): void
    {
        $this->writeDoctrine(self::BASE_CONFIG."\nwhen@test:\n    doctrine:\n        dbal:\n            password: '%env(DATABASE_PASSWORD)%'\n");

        $this->symfony()->configureDoctrineTest();

        self::assertSame(self::BASE_CONFIG, $this->readDoctrine());
    }

    public function testTestEnvLocalPointsAtTheSecretFileThroughTheContainerMount(): void
    {
        file_put_contents($this->projectDir.'/.mtdocker/.env', "POSTGRES_PORT=4174\nDATABASE_SERVER_VERSION=16\n");

        self::assertTrue($this->symfony()->generateTestEnvLocal($this->projectDir.'/.mtdocker/.env', '/app'));

        $content = (string) file_get_contents($this->projectDir.'/.env.test.local');
        self::assertStringContainsString("DATABASE_PASSWORD_FILE=/app/.mtdocker/secrets/db_password\n", $content);
        self::assertStringNotContainsString('DATABASE_PASSWORD=', $content);
        self::assertStringContainsString("DATABASE_PORT=4174\n", $content);
    }

    public function testDoctrineConnectsAMysqlStackThroughTheMysqlDriver(): void
    {
        $this->writeDoctrine("doctrine:\n    dbal:\n        url: '%env(resolve:DATABASE_URL)%'\n");

        $this->symfony()->configureDoctrine(['frankenphp', 'symfony', 'mysql']);

        $content = $this->readDoctrine();
        self::assertStringContainsString("driver: 'pdo_mysql'", $content);
        self::assertStringNotContainsString('pdo_pgsql', $content);
    }

    public function testDoctrineDriverFollowsTheDatabaseModuleOnReinit(): void
    {
        $this->writeDoctrine(self::BASE_CONFIG);

        $this->symfony()->configureDoctrine(['frankenphp', 'symfony', 'mysql']);

        self::assertSame(str_replace("driver: 'pdo_pgsql'", "driver: 'pdo_mysql'", self::BASE_CONFIG), $this->readDoctrine());
    }

    public function testDoctrineKeepsThePostgresqlDriverForAPostgresqlStack(): void
    {
        $this->writeDoctrine(self::BASE_CONFIG);

        $this->symfony()->configureDoctrine(['frankenphp', 'symfony', 'postgis']);

        self::assertSame(self::BASE_CONFIG, $this->readDoctrine());
    }

    private function symfony(): Symfony
    {
        return new Symfony(new Composer());
    }

    private function writeDoctrine(string $content): void
    {
        file_put_contents($this->projectDir.'/config/packages/doctrine.yaml', $content);
    }

    private function readDoctrine(): string
    {
        return (string) file_get_contents($this->projectDir.'/config/packages/doctrine.yaml');
    }
}
