<?php

namespace MulerTech\DockerDev\Tests;

use MulerTech\DockerDev\Composer;
use MulerTech\DockerDev\ModuleResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A MySQL stack has to meet the contract the base Doctrine configuration holds for every
 * database module: the same variables, the password in a mounted secret, a test database.
 */
final class MysqlModuleTest extends TestCase
{
    private const string TEMPLATES = __DIR__.'/../templates';

    public function testWebServiceReceivesTheVariablesTheDoctrineConfigurationReads(): void
    {
        $compose = $this->read('modules/compose.mysql.yml');

        foreach ([
            'DATABASE_HOST=mysql',
            'DATABASE_PORT=3306',
            'DATABASE_NAME=${DB_NAME}',
            'DATABASE_USER=${DB_USER}',
            'DATABASE_SERVER_VERSION=${DATABASE_SERVER_VERSION}',
            'DATABASE_PASSWORD_FILE=/run/secrets/db_password',
        ] as $variable) {
            self::assertStringContainsString('- '.$variable."\n", $compose);
        }
        self::assertStringContainsString('file: ${MTDOCKER_PATH}/secrets/db_password', $compose);
    }

    public function testSecretFileIsCopiedForTheStack(): void
    {
        $files = (new ModuleResolver(new Composer()))->resolveFilesToCopy(['frankenphp', 'symfony', 'mysql']);

        self::assertSame('secrets/db_password', $files['secrets/db_password'] ?? null);
    }

    public function testUserReachesTheTestDatabase(): void
    {
        $sql = $this->read('shared/db/init-user-mysql.sql');

        self::assertStringContainsString('CREATE DATABASE IF NOT EXISTS db_test', $sql);
        self::assertStringContainsString("GRANT ALL PRIVILEGES ON db_test.* TO 'user'@'%'", $sql);
    }

    /** @param list<string> $modules */
    #[DataProvider('mysqlStacks')]
    public function testImageCarriesThePdoMysqlDriver(array $modules): void
    {
        $dockerfile = (new ModuleResolver(new Composer()))->resolveDockerfile($modules);

        self::assertMatchesRegularExpression('/^\h+pdo_mysql\b/m', $this->read('shared/'.$dockerfile), $dockerfile);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function mysqlStacks(): iterable
    {
        yield 'frankenphp + symfony' => [['frankenphp', 'symfony', 'mysql']];
        yield 'apache-php + symfony' => [['apache-php', 'symfony', 'mysql']];
        yield 'frankenphp' => [['frankenphp', 'mysql']];
        yield 'apache-php' => [['apache-php', 'mysql']];
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(self::TEMPLATES.'/'.$path);
    }
}
