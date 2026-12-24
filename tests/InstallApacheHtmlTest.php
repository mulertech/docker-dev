<?php

namespace MulerTech\DockerDev\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The script runs on the host, so with the tools of macOS as well as those of Linux.
 */
final class InstallApacheHtmlTest extends TestCase
{
    private const string ROOT = __DIR__.'/..';

    /**
     * Serves the templates of the working tree in place of GitHub. As with curl, a refused file is
     * an error with -f only: without it, the body of the refusal is an ordinary answer.
     */
    private const string CURL_STUB = <<<'SH'
        #!/bin/sh
        output=/dev/stdout
        while [ $# -gt 1 ]; do
            case "$1" in
                -o) output=$2; shift ;;
                -*f*) fail=1 ;;
            esac
            shift
        done
        name=$(basename "$1")
        if [ "$name" = "$REFUSED" ]; then
            if [ -n "$fail" ]; then echo 'curl: (22) error: 403' >&2; exit 22; fi
            echo '{"message": "API rate limit exceeded"}' > "$output"
        elif [ "$output" = /dev/stdout ]; then
            echo "\"download_url\": \"$1\""
        else
            cp "$TEMPLATES/$name" "$output"
        fi
        SH;

    /** On macOS, -i takes the next argument as the suffix of the backup file. */
    private const string BSD_SED_STUB = <<<'SH'
        #!/bin/sh
        if [ "$1" = -i ]; then echo 'sed: undefined label' >&2; exit 1; fi
        PATH=$SYSTEM_PATH exec sed "$@"
        SH;

    private string $workspace;

    protected function setUp(): void
    {
        $this->workspace = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtdocker-test-'.bin2hex(random_bytes(6));
        mkdir($this->workspace.'/bin', 0755, true);
        foreach (['curl' => self::CURL_STUB, 'sed' => self::BSD_SED_STUB] as $name => $stub) {
            file_put_contents($this->workspace.'/bin/'.$name, $stub);
            chmod($this->workspace.'/bin/'.$name, 0755);
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->workspace));
    }

    #[DataProvider('projectNames')]
    public function testEnvironmentIsConfigured(string $project): void
    {
        [$exitCode, $output] = $this->install($project);
        $directory = $this->workspace.'/'.$project;

        self::assertSame(0, $exitCode, $output);
        $env = (string) file_get_contents($directory.'/.env');
        self::assertStringContainsString('USER_ID='.posix_getuid()."\n", $env);
        self::assertStringContainsString('GROUP_ID='.posix_getgid()."\n", $env);
        self::assertStringContainsString('CONTAINER_NAME_APACHE=apache-html-'.$project."\n", $env);
        self::assertMatchesRegularExpression('/^APACHE_PORT=8\d{3}$/m', $env);

        self::assertSame(['.env', 'Dockerfile', 'docker-compose.yml', 'index.html'], $this->files($project));
    }

    /** @return iterable<string, array{string}> */
    public static function projectNames(): iterable
    {
        yield 'plain name' => ['my-site'];
        yield 'name whose MD5 digits read as an invalid octal number' => ['site-8'];
    }

    #[DataProvider('templates')]
    public function testARefusedDownloadStopsTheInstallationAndLeavesTheProjectUntouched(string $template): void
    {
        [$exitCode, $output] = $this->install('my-site', $template);

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('/templates/apache-html/'.$template, $output);
        self::assertStringNotContainsString('installed successfully', $output);
        self::assertSame([], $this->files('my-site'));
    }

    /** @return iterable<string, array{string}> */
    public static function templates(): iterable
    {
        yield 'Dockerfile' => ['Dockerfile'];
        yield 'compose.yml' => ['compose.yml'];
        yield '.env.example' => ['.env.example'];
    }

    public function testExistingFilesAreNamedAndLeftUntouched(): void
    {
        $directory = $this->workspace.'/my-site';
        mkdir($directory);
        file_put_contents($directory.'/.env', 'SECRET=kept');
        file_put_contents($directory.'/docker-compose.yml', 'services: {}');

        [$exitCode, $output] = $this->install('my-site');

        self::assertSame(1, $exitCode, $output);
        self::assertStringContainsString('already exist: docker-compose.yml .env', $output);
        self::assertStringNotContainsString('Downloading', $output);
        self::assertSame(['.env', 'docker-compose.yml'], $this->files('my-site'));
        self::assertStringEqualsFile($directory.'/.env', 'SECRET=kept');
        self::assertStringEqualsFile($directory.'/docker-compose.yml', 'services: {}');
    }

    #[DataProvider('installedFiles')]
    public function testEachInstalledFileIsProtected(string $file): void
    {
        mkdir($this->workspace.'/my-site');
        file_put_contents($this->workspace.'/my-site/'.$file, 'kept');

        [$exitCode, $output] = $this->install('my-site');

        self::assertSame(1, $exitCode, $output);
        self::assertSame([$file], $this->files('my-site'));
        self::assertStringEqualsFile($this->workspace.'/my-site/'.$file, 'kept');
    }

    /** @return iterable<string, array{string}> */
    public static function installedFiles(): iterable
    {
        yield 'Dockerfile' => ['Dockerfile'];
        yield 'docker-compose.yml' => ['docker-compose.yml'];
        yield '.env' => ['.env'];
    }

    /** @return array{int, string} */
    private function install(string $project, string $refused = ''): array
    {
        if (!is_dir($this->workspace.'/'.$project)) {
            mkdir($this->workspace.'/'.$project);
        }

        exec(
            'cd '.escapeshellarg($this->workspace.'/'.$project)
            .' && SYSTEM_PATH="$PATH" REFUSED='.escapeshellarg($refused)
            .' TEMPLATES='.escapeshellarg((string) realpath(self::ROOT.'/templates/apache-html'))
            .' PATH='.escapeshellarg($this->workspace.'/bin').':"$PATH"'
            .' bash '.escapeshellarg((string) realpath(self::ROOT.'/install-apache-html.sh')).' 2>&1',
            $output,
            $exitCode,
        );

        return [$exitCode, implode("\n", $output)];
    }

    /** @return list<string> */
    private function files(string $project): array
    {
        return array_values(array_diff(scandir($this->workspace.'/'.$project) ?: [], ['.', '..']));
    }
}
