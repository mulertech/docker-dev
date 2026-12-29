<?php

namespace MulerTech\DockerDev\Command;

use MulerTech\DockerDev\Docker;

abstract class BaseCommand implements CommandInterface
{
    protected Docker $docker;

    public function __construct(Docker $docker)
    {
        $this->docker = $docker;
    }

    /** @param array<string> $customArgs */
    public function execute(array $customArgs = []): int
    {
        $run = function () use ($customArgs): int {
            $this->docker->runFirstTimeSetup();

            return $this->runCommand($customArgs);
        };

        return $this->requiresDocker() ? $this->docker->whileUp($run) : $run();
    }

    /** @param array<string> $customArgs */
    abstract protected function runCommand(array $customArgs = []): int;

    /**
     * @param array<string> $defaultArgs
     * @param array<string> $customArgs
     */
    protected function buildCommand(array $defaultArgs, array $customArgs = []): string
    {
        $allArgs = [] !== $customArgs ? $customArgs : $defaultArgs;

        return implode(' ', array_map('escapeshellarg', $allArgs));
    }
}
