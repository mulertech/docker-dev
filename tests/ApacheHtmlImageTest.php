<?php

namespace MulerTech\DockerDev\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Rights on a mounted project follow numeric ids: www-data has to carry those of the host user, even
 * when the image already gives that group id to another group, as Alpine does with 20, the default
 * group of macOS.
 */
final class ApacheHtmlImageTest extends TestCase
{
    /** The Alpine commands, reduced to their effect on a group file. */
    private const string ALPINE_COMMANDS = <<<'SH'
        set -e
        getent() { grep -E "^$2:|^[^:]*:[^:]*:$2:" "$GROUPS_FILE"; }
        deluser() { :; }
        delgroup() { grep -v "^$1:" "$GROUPS_FILE" > "$GROUPS_FILE.new"; mv "$GROUPS_FILE.new" "$GROUPS_FILE"; }
        addgroup() {
            if grep -q "^[^:]*:[^:]*:$2:" "$GROUPS_FILE"; then echo "addgroup: gid '$2' in use"; return 1; fi
            echo "$4:x:$2:" >> "$GROUPS_FILE"
        }
        adduser() { echo "adduser $*"; }

        SH;

    #[DataProvider('imagesAndGroups')]
    public function testWwwDataCarriesTheGroupIdOfTheHost(string $dockerfile, string $groupId): void
    {
        $groups = (string) tempnam(sys_get_temp_dir(), 'mtdocker-groups-');
        file_put_contents($groups, "root:x:0:root\ndialout:x:20:root,uucp\nwww-data:x:82:\nusers:x:100:games\n");

        $script = 'GROUPS_FILE='.$groups."\nGROUP_ID=".$groupId."\nUSER_ID=501\n".self::ALPINE_COMMANDS
            .str_replace('/etc/group', $groups, $this->userCreation($dockerfile));
        exec('sh -c '.escapeshellarg($script).' 2>&1', $output, $exitCode);
        $content = (string) file_get_contents($groups);
        unlink($groups);

        self::assertSame(0, $exitCode, implode("\n", $output));
        self::assertSame(1, preg_match_all('/^[^:]*:[^:]*:'.$groupId.':/m', $content), $content);
        self::assertSame(1, preg_match_all('/^www-data:/m', $content), $content);
        self::assertStringContainsString('www-data:x:'.$groupId.":\n", $content);
        self::assertContains('adduser -u 501 -D -S -G www-data www-data', $output);
    }

    /** @return iterable<string, array{string, string}> */
    public static function imagesAndGroups(): iterable
    {
        foreach (['shared/html/Dockerfile', 'apache-html/Dockerfile'] as $dockerfile) {
            yield $dockerfile.', group free' => [$dockerfile, '1000'];
            yield $dockerfile.', macOS group' => [$dockerfile, '20'];
            yield $dockerfile.', users group' => [$dockerfile, '100'];
        }
    }

    private function userCreation(string $dockerfile): string
    {
        $content = (string) file_get_contents(__DIR__.'/../templates/'.$dockerfile);
        if (1 !== preg_match('/^RUN (deluser (?:.*\\\\\n)*.*)$/m', $content, $matches)) {
            self::fail($dockerfile.' does not recreate www-data');
        }

        return $matches[1];
    }
}
