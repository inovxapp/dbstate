<?php

namespace Tests\Support\Fakes;

class FakeRestoreProcess
{
    public static int $nextExitCode = 0;
    public static array $commands = [];
    public static $callback = null;

    public static function run(string $cmd): int
    {
        self::$commands[] = $cmd;
        if (self::$callback) {
            (self::$callback)($cmd);
        }
        return self::$nextExitCode;
    }

    public static function reset(): void
    {
        self::$commands = [];
        self::$callback = null;
        self::$nextExitCode = 0;
    }
}
