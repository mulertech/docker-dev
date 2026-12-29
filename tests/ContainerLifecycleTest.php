<?php

namespace MulerTech\DockerDev\Tests;

use MulerTech\DockerDev\Application;
use MulerTech\DockerDev\Composer;
use MulerTech\DockerDev\Docker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A `docker` stub placed first in the PATH stands for the engine. The file `running` holds the name
 * of the started stack, which `up` copies from `project`; `refuse-up`, `refuse-down`, `refuse-ps`, `refuse-setup`, `refuse-test`,
 * `refuse-schema` and `refuse-audit` make the matching call fail.
 */
final class ContainerLifecycleTest extends TestCase
{
    private const string DOCKER_STUB = <<<'SH'
        #!/bin/sh
        state=$(dirname "$0")
        echo "$*" >> "$state/calls"
        case "$*" in
            "compose ls"*) [ ! -f "$state/running" ] || cat "$state/running" ;;
            compose*" up"*)
                [ ! -f "$state/refuse-up" ] || { echo 'self-signed certificate' >&2; exit 17; }
                cp "$state/project" "$state/running"
                ;;
            compose*" down"*)
                [ ! -f "$state/refuse-down" ] || { echo 'network in use' >&2; exit 13; }
                rm -f "$state/running"
                ;;
            compose*" ps"*)
                [ ! -f "$state/refuse-ps" ] || exit 9
                [ ! -f "$state/running" ] || echo 'web-container'
                ;;
            *"composer install"*) [ ! -f "$state/refuse-setup" ] || { echo 'install refused'; exit 4; } ;;
            *"composer audit"*) [ ! -f "$state/refuse-audit" ] || exit 8 ;;
            *doctrine:schema:validate*) [ ! -f "$state/refuse-schema" ] || exit 6 ;;
            *phpunit*) [ ! -f "$state/refuse-test" ] || exit 5 ;;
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
        mkdir($this->binDir);
        file_put_contents($this->projectDir.'/composer.json', '{"require": {"php": "^8.4"}}');
        file_put_contents($this->projectDir.'/.mtdocker/modules.json', '["frankenphp"]');
        file_put_contents($this->binDir.'/docker', self::DOCKER_STUB);
        chmod($this->binDir.'/docker', 0755);

        chdir($this->projectDir);
        putenv('PATH='.$this->binDir.PATH_SEPARATOR.$this->previousPath);
        file_put_contents($this->binDir.'/project', new Docker(new Composer())->getProjectName());
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->previousPath);
        chdir($this->previousCwd);
        exec('rm -rf '.escapeshellarg($this->projectDir));
    }

    /** @param list<string> $arguments */
    #[DataProvider('upArguments')]
    public function testUpExitsWithTheCodeOfAFailedStart(array $arguments): void
    {
        touch($this->binDir.'/refuse-up');

        self::assertSame(17, $this->mtdocker('up', ...$arguments));
        self::assertStringNotContainsString('composer install', $this->calls());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function upArguments(): iterable
    {
        yield 'detached' => [['-d']];
        yield 'foreground' => [[]];
    }

    public function testUpFailsWhenTheFirstTimeSetupIsIncomplete(): void
    {
        touch($this->binDir.'/refuse-setup');

        self::assertSame(1, $this->mtdocker('up', '-d'));
        self::assertFileDoesNotExist($this->projectDir.'/.mtdocker/.setup-done');
    }

    public function testUpSucceedsOnceTheStackIsStartedAndSetUp(): void
    {
        self::assertSame(0, $this->mtdocker('up', '-d'));
        self::assertFileExists($this->projectDir.'/.mtdocker/.setup-done');
    }

    public function testACommandIsNotRunInAStackThatFailedToStart(): void
    {
        touch($this->binDir.'/refuse-up');

        self::assertSame(17, $this->mtdocker('test-ai'));
        self::assertStringNotContainsString('exec', $this->calls());
        self::assertStringContainsString('self-signed certificate', $this->getActualOutputForAssertion());
    }

    public function testACommandStillRunsWhenTheSetupIsIncompleteSoThatItCanRepairIt(): void
    {
        touch($this->binDir.'/refuse-setup');

        self::assertSame(0, $this->mtdocker('composer', 'update'));
        self::assertSame(1, substr_count($this->calls(), 'composer install'));
        self::assertMatchesRegularExpression("/composer '?update/", $this->calls());
    }

    #[DataProvider('checkSeries')]
    public function testASeriesOfChecksStartsAndStopsTheStackOnce(string $command): void
    {
        self::assertSame(0, $this->mtdocker($command));
        self::assertSame(1, preg_match_all('/ up\b/', $this->calls()));
        self::assertSame(1, preg_match_all('/ down\b/', $this->calls()));
        self::assertMatchesRegularExpression('/ up -d\n.*php-cs-fixer.*phpunit.*phpstan.* down\n/s', $this->calls());
    }

    #[DataProvider('checkSeries')]
    public function testASeriesOfChecksLeavesARunningStackRunning(string $command): void
    {
        copy($this->binDir.'/project', $this->binDir.'/running');

        self::assertSame(0, $this->mtdocker($command));
        self::assertDoesNotMatchRegularExpression('/ (up|down)\b/', $this->calls());
    }

    #[DataProvider('checkSeries')]
    public function testAFailedCheckNeitherStopsTheSeriesNorLeavesTheStackRunning(string $command): void
    {
        touch($this->binDir.'/refuse-test');

        self::assertSame(5, $this->mtdocker($command));
        self::assertMatchesRegularExpression('/phpunit.*phpstan.* down\n/s', $this->calls());
        self::assertFileDoesNotExist($this->binDir.'/running');
    }

    #[DataProvider('checkSeries')]
    public function testASeriesOfChecksTriesAFailedStartOnce(string $command): void
    {
        touch($this->binDir.'/refuse-up');

        self::assertSame(17, $this->mtdocker($command));
        self::assertSame(1, preg_match_all('/ up\b/', $this->calls()));
        self::assertStringNotContainsString('exec', $this->calls());
    }

    #[DataProvider('checkSeries')]
    public function testASeriesOfChecksDoesNotRunOnAnIncompleteSetup(string $command): void
    {
        touch($this->binDir.'/refuse-setup');

        self::assertSame(1, $this->mtdocker($command));
        self::assertSame(1, substr_count($this->calls(), 'composer install'));
        self::assertDoesNotMatchRegularExpression('/php-cs-fixer|phpunit|phpstan/', $this->calls());
        self::assertFileDoesNotExist($this->binDir.'/running');
    }

    public function testAllValidatesTheSchemaOfTheDevelopmentDatabaseBeforeStoppingTheStack(): void
    {
        $this->useDoctrineApplication();

        self::assertSame(0, $this->mtdocker('all'));
        self::assertMatchesRegularExpression("/phpstan.*bin\/console '?doctrine:schema:validate'?\n.* down\n/s", $this->calls());
        self::assertSame(1, preg_match_all('/ up\b/', $this->calls()));
    }

    #[DataProvider('checkSeries')]
    public function testASeriesOfChecksExitsWithTheCodeOfAnInvalidSchema(string $command): void
    {
        $this->useDoctrineApplication();
        touch($this->binDir.'/refuse-schema');

        self::assertSame(6, $this->mtdocker($command));
    }

    #[DataProvider('checkSeries')]
    public function testAnInvalidSchemaDoesNotHideAnEarlierFailure(string $command): void
    {
        $this->useDoctrineApplication();
        touch($this->binDir.'/refuse-test');
        touch($this->binDir.'/refuse-schema');

        self::assertSame(5, $this->mtdocker($command));
        self::assertStringContainsString('doctrine:schema:validate', $this->calls());
    }

    #[DataProvider('checkSeries')]
    public function testASeriesOfChecksAuditsTheDependenciesBeforeStoppingTheStack(string $command): void
    {
        touch($this->binDir.'/refuse-audit');

        self::assertSame(8, $this->mtdocker($command));
        self::assertMatchesRegularExpression("/phpstan.*composer audit.* down\n/s", $this->calls());
    }

    #[DataProvider('checkSeries')]
    public function testAFailedAuditDoesNotHideAnInvalidSchema(string $command): void
    {
        $this->useDoctrineApplication();
        touch($this->binDir.'/refuse-schema');
        touch($this->binDir.'/refuse-audit');

        self::assertSame(6, $this->mtdocker($command));
        self::assertStringContainsString("composer audit", $this->calls());
    }

    #[DataProvider('checkSeries')]
    public function testTheSchemaOfABundleIsNotValidated(string $command): void
    {
        $this->useDoctrineApplication();
        unlink($this->projectDir.'/bin/console');

        self::assertSame(0, $this->mtdocker($command));
        self::assertStringNotContainsString('doctrine:schema:validate', $this->calls());
    }

    /** @return iterable<string, array{string}> */
    public static function checkSeries(): iterable
    {
        yield 'all' => ['all'];
        yield 'all-ai' => ['all-ai'];
    }

    #[DataProvider('statusCommands')]
    public function testStatusOfAStoppedStackLeavesItStopped(string $command): void
    {
        self::assertSame(0, $this->mtdocker($command));
        self::assertDoesNotMatchRegularExpression('/ (up|down|exec)\b/', $this->calls());
    }

    #[DataProvider('statusCommands')]
    public function testStatusOfARunningStackListsItsContainers(string $command): void
    {
        copy($this->binDir.'/project', $this->binDir.'/running');

        self::assertSame(0, $this->mtdocker($command));
        self::assertStringContainsString('web-container', $this->getActualOutputForAssertion());
        self::assertDoesNotMatchRegularExpression('/ (up|down|exec)\b/', $this->calls());
    }

    #[DataProvider('statusCommands')]
    public function testStatusExitsWithTheCodeOfAFailedQuery(string $command): void
    {
        touch($this->binDir.'/refuse-ps');

        self::assertSame(9, $this->mtdocker($command));
    }

    public function testDownExitsWithTheCodeOfAFailedStop(): void
    {
        touch($this->binDir.'/refuse-down');

        self::assertSame(13, $this->mtdocker('down'));
        self::assertStringContainsString('Error stopping containers (exit code: 13)', $this->getActualOutputForAssertion());
    }

    public function testDownSucceedsOnceTheStackIsStopped(): void
    {
        self::assertSame(0, $this->mtdocker('down'));
        self::assertStringNotContainsString('Error', $this->getActualOutputForAssertion());
    }

    public function testAFailedStopIsReportedWithoutHidingTheResultOfTheCommand(): void
    {
        touch($this->binDir.'/refuse-down');

        self::assertSame(0, $this->mtdocker('test-ai'));
        self::assertStringContainsString('network in use', $this->getActualOutputForAssertion());
    }

    public function testSandboxIsNotRunInAContainerThatFailedToStart(): void
    {
        $this->useSandbox();
        touch($this->binDir.'/refuse-up');

        self::assertSame(17, $this->mtdocker('sandbox'));
        self::assertStringNotContainsString('exec', $this->calls());
        self::assertStringContainsString('self-signed certificate', $this->getActualOutputForAssertion());
    }

    public function testSandboxReportsAFailedStop(): void
    {
        $this->useSandbox();
        touch($this->binDir.'/refuse-down');

        self::assertSame(0, $this->mtdocker('sandbox'));
        self::assertStringContainsString('network in use', $this->getActualOutputForAssertion());
    }

    public function testSandboxRunsThenStopsItsContainer(): void
    {
        $this->useSandbox();

        self::assertSame(0, $this->mtdocker('sandbox'));
        self::assertMatchesRegularExpression('/ up -d\n.*exec .*sandbox\.php\n.* down\n/s', $this->calls());
    }

    /** @return iterable<string, array{string}> */
    public static function statusCommands(): iterable
    {
        yield 'ps' => ['ps'];
        yield 'ps-ai' => ['ps-ai'];
    }

    private function useDoctrineApplication(): void
    {
        file_put_contents(
            $this->projectDir.'/composer.json',
            '{"require": {"php": "^8.4", "symfony/framework-bundle": "^8.0", "doctrine/orm": "^3.0"}}',
        );
        touch($this->projectDir.'/bin/console');
    }

    private function useSandbox(): void
    {
        file_put_contents($this->projectDir.'/.mtdocker/modules.json', '["sandbox"]');
    }

    private function mtdocker(string ...$arguments): int
    {
        return new Application()->run(['mtdocker', ...array_values($arguments)]);
    }

    private function calls(): string
    {
        return (string) file_get_contents($this->binDir.'/calls');
    }
}
