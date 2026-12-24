<?php

namespace MulerTech\DockerDev;

/**
 * Brings the images of the stack to the version their registry serves.
 *
 * Tags such as `php8.4` or `postgres:16` move with every patch release, while Compose keeps the
 * image it has already downloaded. The registry is asked for metadata only, so checking downloads
 * no layer.
 */
class ImageUpdater
{
    public function __construct(private Docker $docker)
    {
    }

    public function update(): int
    {
        $this->docker->ensureEnvironment();
        $compose = $this->docker->dockerComposeCommand($this->docker->upModules());

        /** @var array{array{services: array<string, array{image?: string, build?: array{context: string, dockerfile: string, args?: array<string, string|null>|null}}>}|null, string} $answer */
        $answer = $this->query($compose.' config --format json');
        [$config, $error] = $answer;
        if (null === $config) {
            echo "\n❌ The services of the stack could not be read: $error\n";

            return 1;
        }

        echo "🔎 Checking the images of the stack...\n";

        $toPull = [];
        $toBuild = [];
        $unchecked = [];
        $replaced = [];

        foreach ($config['services'] as $service => $definition) {
            $build = $definition['build'] ?? null;
            $image = null === $build ? $definition['image'] ?? '' : $this->baseImage($build);
            $label = null === $build ? $image : "$service (built from $image)";

            $localImage = null === $build ? $image : $this->docker->getProjectName().'-'.$service.':latest';
            $local = $this->inspectLocal($localImage);

            [$current, $error] = match (true) {
                null === $local => [false, 'not on this machine'],
                null === $build => $this->isCurrent($local, $image),
                default => $this->isBuiltFromCurrentBase($local, $image),
            };

            if (null !== $error) {
                echo "   $label: $error\n";
            } else {
                echo "   $label: ".($current ? 'up to date' : 'new version available')."\n";
            }

            if (false === $current && null !== $local) {
                $replaced[$local['id']] = $localImage;
            }

            if (null === $current) {
                $unchecked[] = $image;
            } elseif (!$current && null !== $build) {
                $toBuild[] = $service;
            } elseif (!$current) {
                $toPull[] = $service;
            }
        }

        if ([] !== $toPull && !$this->run($compose.' pull', $toPull, 'could not be downloaded')) {
            return 1;
        }

        if ([] !== $toBuild && !$this->run($compose.' build --pull', $toBuild, 'could not be rebuilt')) {
            return 1;
        }

        // Compose recreates only the containers whose image has changed, including an image another
        // project has downloaded since they were started.
        if ($this->docker->isDockerUp()) {
            $replaced += $this->imagesInUse($compose);

            if (!$this->run($compose.' up -d', [], 'The containers could not be restarted')) {
                return 1;
            }
        }

        $this->removeReplacedImages($replaced);

        if ([] !== $unchecked) {
            echo "\n❌ Not checked: ".implode(', ', $unchecked)."\n";

            return 1;
        }

        echo [] === $toPull && [] === $toBuild
            ? "\n✅ Every image is up to date.\n"
            : "\n✅ Images updated: ".implode(', ', [...$toPull, ...$toBuild])."\n";

        return 0;
    }

    /** @return array<string, string> the name of the image of each container, by image id */
    private function imagesInUse(string $compose): array
    {
        exec($compose.' ps -q', $containers);
        $images = [];

        foreach ($containers as $container) {
            /** @var array{array{id: string, name: string}|null, string} $answer */
            $answer = $this->query(
                'docker container inspect --format '.escapeshellarg('{"id":{{json .Image}},"name":{{json .Config.Image}}}').' '.escapeshellarg($container),
            );
            [$image] = $answer;

            if (null !== $image) {
                $name = $image['name'];
                $images[$image['id']] = str_contains(basename($name), ':') ? $name : $name.':latest';
            }
        }

        return $images;
    }

    /**
     * Removes these images alone, where `docker image prune` would reach those of every project.
     *
     * Without --force, Docker refuses to remove an image a container still uses, which is how one shared
     * with another project survives.
     *
     * @param array<string, string> $images the name each image had, by id
     */
    private function removeReplacedImages(array $images): void
    {
        $removed = 0;

        foreach ($images as $id => $name) {
            /** @var array{list<string>|null, string} $answer */
            $answer = $this->query('docker image inspect --format '.escapeshellarg('{{json .RepoTags}}').' '.escapeshellarg($id));
            [$tags, $error] = $answer;

            // Docker may drop the previous image by itself when its name moves to another one.
            if ('' !== $error) {
                continue;
            }

            if (in_array($name, $tags ?? [], true)) {
                continue;
            }

            // Given an id, Docker would remove the last tag of the image along with it.
            if (null !== $tags && [] !== $tags) {
                echo "   $name: previous image kept (tagged ".implode(', ', $tags).")\n";
                continue;
            }

            [, $error] = $this->query('docker image rm '.escapeshellarg($id));
            if ('' !== $error) {
                echo "   $name: previous image kept ($error)\n";
                continue;
            }

            ++$removed;
        }

        if ($removed > 0) {
            echo "\n🧹 Previous images removed: $removed\n";
        }
    }

    /**
     * @param array{id: string, digests: list<string>, layers: list<string>, platform: string} $local
     *
     * @return array{bool|null, string|null} whether the image is current, null when unknown, and what to say about it
     */
    private function isCurrent(array $local, string $image): array
    {
        [$digest, $error] = $this->query($this->inspectRemoteCommand($image, '{{json .Manifest.Digest}}'));
        if (!is_string($digest)) {
            return [null, "could not be checked ($error)"];
        }

        foreach ($local['digests'] as $localDigest) {
            if (str_ends_with($localDigest, '@'.$digest)) {
                return [true, null];
            }
        }

        return [false, null];
    }

    /**
     * An image built here has no digest in the registry, but starts with the layers of its base.
     *
     * The base present on the machine says nothing: another project may have downloaded a newer one
     * since this image was built.
     *
     * @param array{id: string, digests: list<string>, layers: list<string>, platform: string} $local
     *
     * @return array{bool|null, string|null}
     */
    private function isBuiltFromCurrentBase(array $local, string $base): array
    {
        [$remote, $error] = $this->query($this->inspectRemoteCommand($base, '{{json .Image}}'));
        $layers = is_array($remote) ? $this->layersFor($remote, $local['platform']) : [];
        if ([] === $layers) {
            return [null, 'could not be checked ('.('' !== $error ? $error : 'nothing published for '.$local['platform']).')'];
        }

        return [$layers === array_slice($local['layers'], 0, count($layers)), null];
    }

    /**
     * @param array<mixed> $remote the configuration of the image, or one per platform when it has several
     *
     * @return array<mixed>
     */
    private function layersFor(array $remote, string $platform): array
    {
        if (!isset($remote['rootfs'])) {
            foreach ($remote as $name => $configuration) {
                if ($name === $platform || str_starts_with((string) $name, $platform.'/')) {
                    $remote = is_array($configuration) ? $configuration : [];
                    break;
                }
            }
        }

        $layers = is_array($remote['rootfs'] ?? null) ? $remote['rootfs']['diff_ids'] ?? [] : [];

        return is_array($layers) ? $layers : [];
    }

    /**
     * The image of the first FROM, with the build arguments Compose passes, or their default.
     *
     * @param array{context: string, dockerfile: string, args?: array<string, string|null>|null} $build
     */
    private function baseImage(array $build): string
    {
        $dockerfile = (string) file_get_contents($build['context'].DIRECTORY_SEPARATOR.$build['dockerfile']);
        preg_match('/^FROM\s+(\S+)/m', $dockerfile, $from);
        preg_match_all('/^ARG\s+(\w+)=(\S+)/m', $dockerfile, $defaults);
        $arguments = array_filter($build['args'] ?? []) + array_combine($defaults[1], $defaults[2]);

        return (string) preg_replace_callback(
            '/\$\{(\w+)}/',
            static fn (array $match): string => $arguments[$match[1]] ?? '',
            $from[1] ?? '',
        );
    }

    /** @return array{id: string, digests: list<string>, layers: list<string>, platform: string}|null */
    private function inspectLocal(string $image): ?array
    {
        $format = '{"id":{{json .Id}},"digests":{{json .RepoDigests}},"layers":{{json .RootFS.Layers}},"platform":"{{.Os}}/{{.Architecture}}"}';
        /** @var array{array{id: string, digests: list<string>|null, layers: list<string>|null, platform: string}|null, string} $answer */
        $answer = $this->query('docker image inspect --format '.escapeshellarg($format).' '.escapeshellarg($image));
        [$local] = $answer;

        return null === $local ? null : [
            'id' => $local['id'],
            'digests' => $local['digests'] ?? [],
            'layers' => $local['layers'] ?? [],
            'platform' => $local['platform'],
        ];
    }

    private function inspectRemoteCommand(string $image, string $format): string
    {
        return 'docker buildx imagetools inspect '.escapeshellarg($image).' --format '.escapeshellarg($format);
    }

    /**
     * @return array{mixed, string} the decoded answer, null on failure, and the last line of the error
     */
    private function query(string $command): array
    {
        $errorFile = (string) tempnam(sys_get_temp_dir(), 'mtdocker-');
        exec($command.' 2>'.escapeshellarg($errorFile), $output, $exitCode);
        $errors = explode("\n", trim((string) file_get_contents($errorFile)));
        unlink($errorFile);

        return 0 === $exitCode ? [json_decode(implode("\n", $output), true), ''] : [null, (string) end($errors)];
    }

    /** @param list<string> $services */
    private function run(string $command, array $services, string $failure): bool
    {
        echo "\n";
        passthru(implode(' ', [$command, ...array_map(escapeshellarg(...), $services)]), $exitCode);

        if (0 !== $exitCode) {
            echo "\n❌ ".ltrim(implode(', ', $services).' '.$failure)." (exit code: $exitCode)\n";
        }

        return 0 === $exitCode;
    }
}
