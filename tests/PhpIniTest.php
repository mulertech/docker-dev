<?php

namespace MulerTech\DockerDev\Tests;

use PHPUnit\Framework\TestCase;

final class PhpIniTest extends TestCase
{
    /** With any other frequency, OPcache keeps serving the previous version of an edited file for that many seconds. */
    public function testAnEditedFileIsServedOnTheNextRequest(): void
    {
        $settings = (array) parse_ini_file(__DIR__.'/../templates/shared/php/php.ini');

        self::assertSame('0', $settings['opcache.revalidate_freq'] ?? null);
        self::assertSame('1', $settings['opcache.validate_timestamps'] ?? '1');
    }
}
