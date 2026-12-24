<?php

namespace MulerTech\DockerDev\Tests;

use MulerTech\DockerDev\Composer;
use MulerTech\DockerDev\Docker;
use MulerTech\DockerDev\ImageUpdater;
use PHPUnit\Framework\TestCase;

/**
 * A `docker` stub placed first in the PATH answers from files: `local` and `remote` hold what the
 * host and the registry know of each image, `running` stands for a started stack.
 */
final class ImageUpdaterTest extends TestCase
{
    private const string DOCKER_STUB = <<<'SH'
        #!/bin/sh
        state=$(dirname "$0")
        slug() { echo "$1" | tr '/:' '__'; }
        answer() { if [ -f "$1" ]; then cat "$1"; else echo "$2" >&2; exit 1; fi; }
        case "$*" in
            'compose ls'*) [ ! -f "$state/running" ] || cat "$state/running" ;;
            *' config --format json') answer "$state/config.json" 'invalid compose file' ;;
            'buildx imagetools inspect '*.Manifest.Digest*) answer "$state/remote/$(slug "$4").digest" '429 Too Many Requests' ;;
            'buildx imagetools inspect '*.Image*) answer "$state/remote/$(slug "$4").image" '429 Too Many Requests' ;;
            *' ps -q') echo container-1 ;;
            'container inspect '*) cat "$state/container-image" ;;
            'image inspect '*) answer "$state/local/$(slug "$5")" 'No such image' ;;
            'image rm '*)
                echo "$*" >> "$state/actions"
                [ ! -f "$state/in-use" ] || { echo 'conflict: image is being used by running container 0123' >&2; exit 1; }
                ;;
            *)
                echo "$*" | sed -E 's/^.*--project-name [^ ]+ //' >> "$state/actions"
                [ ! -f "$state/refuse-actions" ] || exit 17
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

        mkdir($this->projectDir.'/.mtdocker/php', 0755, true);
        mkdir($this->binDir.'/local', 0755, true);
        mkdir($this->binDir.'/remote');
        file_put_contents($this->projectDir.'/composer.json', '{}');
        file_put_contents($this->projectDir.'/.mtdocker/modules.json', '["frankenphp", "postgres"]');
        file_put_contents(
            $this->projectDir.'/.mtdocker/php/Dockerfile',
            "ARG BASE_IMAGE=vendor/base:latest\nFROM \${BASE_IMAGE}\nCOPY --from=composer:latest /usr/bin/composer /usr/bin/composer\n",
        );
        file_put_contents($this->binDir.'/docker', self::DOCKER_STUB);
        chmod($this->binDir.'/docker', 0755);
        file_put_contents($this->binDir.'/config.json', (string) json_encode(['services' => [
            'postgres' => ['image' => 'postgres:16'],
            'web' => ['build' => [
                'context' => $this->projectDir.'/.mtdocker',
                'dockerfile' => 'php/Dockerfile',
                'args' => ['BASE_IMAGE' => 'vendor/base:php8.4'],
            ]],
        ]]));

        chdir($this->projectDir);
        putenv('PATH='.$this->binDir.PATH_SEPARATOR.$this->previousPath);

        file_put_contents($this->binDir.'/container-image', '{"id":"sha256:old-postgres","name":"postgres:16"}'."\n");
        $this->localService('postgres:16', 'sha256:current');
        $this->remote('postgres:16', 'sha256:current');
        $this->localWeb(['base-1', 'base-2', 'project']);
        $this->remoteBase('vendor/base:php8.4', ['base-1', 'base-2']);
    }

    protected function tearDown(): void
    {
        putenv('PATH='.$this->previousPath);
        chdir($this->previousCwd);
        exec('rm -rf '.escapeshellarg($this->projectDir));
    }

    public function testNothingIsDownloadedWhenEveryImageIsCurrent(): void
    {
        $this->expectOutputRegex('/postgres:16: up to date.*vendor\/base:php8\.4\): up to date.*Every image is up to date/s');

        self::assertSame(0, $this->update());
        self::assertSame([], $this->actions());
    }

    public function testOnlyTheServiceWithANewImageIsPulled(): void
    {
        $this->remote('postgres:16', 'sha256:newer');
        $this->expectOutputRegex('/postgres:16: new version available/');

        self::assertSame(0, $this->update());
        self::assertSame(['pull postgres', 'image rm sha256:old-postgres'], $this->actions());
    }

    public function testTheWebImageIsRebuiltWhenItsBaseHasChanged(): void
    {
        $this->remoteBase('vendor/base:php8.4', ['base-1', 'base-2-patched']);
        $this->expectOutputRegex('/vendor\/base:php8\.4\): new version available/');

        self::assertSame(0, $this->update());
        self::assertSame(['build --pull web', 'image rm sha256:old-web'], $this->actions());
    }

    public function testABaseImagePublishedForOnePlatformIsCompared(): void
    {
        $this->write('remote', 'vendor/base:php8.4', '.image', ['rootfs' => ['diff_ids' => ['base-1', 'base-2']]]);
        $this->expectOutputRegex('/Every image is up to date/');

        self::assertSame(0, $this->update());
    }

    public function testMissingImagesAreDownloadedAndBuilt(): void
    {
        exec('rm '.escapeshellarg($this->binDir).'/local/*');
        $this->expectOutputRegex('/postgres:16: not on this machine/');

        self::assertSame(0, $this->update());
        self::assertSame(['pull postgres', 'build --pull web'], $this->actions());
    }

    /**
     * Another project may have downloaded the image already: the containers still run the previous one.
     */
    public function testARunningStackIsMovedToTheCurrentImages(): void
    {
        file_put_contents($this->binDir.'/running', (new Docker(new Composer()))->getProjectName()."   running(2)\n");
        file_put_contents($this->binDir.'/container-image', '{"id":"sha256:left","name":"postgres:16"}'."\n");
        $this->write('local', 'sha256:left', '', []);
        $this->expectOutputRegex('/Previous images removed: 1.*Every image is up to date/s');

        self::assertSame(0, $this->update());
        self::assertSame(['up -d', 'image rm sha256:left'], $this->actions());
    }

    public function testTheCurrentImageOfARunningContainerIsLeftAlone(): void
    {
        file_put_contents($this->binDir.'/running', (new Docker(new Composer()))->getProjectName()."   running(2)\n");
        $this->write('local', 'sha256:old-postgres', '', ['postgres:16']);
        $this->expectOutputRegex('/^(?!.*previous image kept).*Every image is up to date/s');

        self::assertSame(0, $this->update());
        self::assertSame(['up -d'], $this->actions());
    }

    public function testReplacedImagesAreRemovedOnceTheContainersHaveLeftThem(): void
    {
        $this->remote('postgres:16', 'sha256:newer');
        file_put_contents($this->binDir.'/running', (new Docker(new Composer()))->getProjectName()."   running(2)\n");
        $this->expectOutputRegex('/Previous images removed: 1/');

        self::assertSame(0, $this->update());
        self::assertSame(['pull postgres', 'up -d', 'image rm sha256:old-postgres'], $this->actions());
    }

    public function testAReplacedImageAnotherProjectRunsIsKept(): void
    {
        $this->remote('postgres:16', 'sha256:newer');
        touch($this->binDir.'/in-use');
        $this->expectOutputRegex('/postgres:16: previous image kept \(conflict: image is being used by running container 0123\)/');

        self::assertSame(0, $this->update());
    }

    /** Removing by id an image that has one tag left would remove that tag. */
    public function testAReplacedImageThatStillHasATagIsKept(): void
    {
        $this->remote('postgres:16', 'sha256:newer');
        $this->write('local', 'sha256:old-postgres', '', ['postgres:16.4']);
        $this->expectOutputRegex('/postgres:16: previous image kept \(tagged postgres:16\.4\)/');

        self::assertSame(0, $this->update());
        self::assertSame(['pull postgres'], $this->actions());
    }

    public function testAnImageThatCannotBeCheckedIsNamedAndTheOthersAreUpdated(): void
    {
        unlink($this->binDir.'/remote/postgres_16.digest');
        $this->remoteBase('vendor/base:php8.4', ['patched']);
        $this->expectOutputRegex('/postgres:16: could not be checked \(429 Too Many Requests\).*Not checked: postgres:16/s');

        self::assertSame(1, $this->update());
        self::assertSame(['build --pull web', 'image rm sha256:old-web'], $this->actions());
    }

    public function testAFailedDownloadStopsBeforeTheContainersAreTouched(): void
    {
        $this->remote('postgres:16', 'sha256:newer');
        file_put_contents($this->binDir.'/running', (new Docker(new Composer()))->getProjectName()."   running(2)\n");
        touch($this->binDir.'/refuse-actions');
        $this->expectOutputRegex('/could not be downloaded \(exit code: 17\)/');

        self::assertSame(1, $this->update());
        self::assertSame(['pull postgres'], $this->actions());
    }

    public function testAnUnreadableConfigurationIsReported(): void
    {
        unlink($this->binDir.'/config.json');
        $this->expectOutputRegex('/invalid compose file/');

        self::assertSame(1, $this->update());
        self::assertSame([], $this->actions());
    }

    private function update(): int
    {
        return new ImageUpdater(new Docker(new Composer()))->update();
    }

    private function localService(string $image, string $digest): void
    {
        $this->write('local', 'sha256:old-postgres', '', []);
        $this->write('local', $image, '', [
            'id' => 'sha256:old-postgres',
            'digests' => [explode(':', $image)[0].'@'.$digest], 'layers' => [], 'platform' => 'linux/arm64',
        ]);
    }

    /** @param list<string> $layers */
    private function localWeb(array $layers): void
    {
        $this->write('local', 'sha256:old-web', '', []);
        $this->write('local', new Docker(new Composer())->getWebImage(), '', [
            'id' => 'sha256:old-web',
            'digests' => [], 'layers' => $layers, 'platform' => 'linux/arm64',
        ]);
    }

    private function remote(string $image, string $digest): void
    {
        $this->write('remote', $image, '.digest', $digest);
    }

    /** @param list<string> $layers */
    private function remoteBase(string $image, array $layers): void
    {
        $this->write('remote', $image, '.image', [
            'linux/amd64' => ['rootfs' => ['diff_ids' => ['other-platform']]],
            'linux/arm64/v8' => ['rootfs' => ['diff_ids' => $layers]],
        ]);
    }

    private function write(string $directory, string $image, string $suffix, mixed $content): void
    {
        file_put_contents(
            $this->binDir.'/'.$directory.'/'.strtr($image, '/:', '__').$suffix,
            json_encode($content, JSON_UNESCAPED_SLASHES)."\n",
        );
    }

    /** @return list<string> */
    private function actions(): array
    {
        $path = $this->binDir.'/actions';

        return file_exists($path) ? array_values(array_filter(explode("\n", (string) file_get_contents($path)))) : [];
    }
}
