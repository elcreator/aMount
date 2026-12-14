<?php

namespace Elcreator\aMount\Support;

/**
 * What the web server's own account may do on the disk, apart from what the manager may do.
 *
 * Scope answers "may this manager"; this answers "can PHP", so a transfer the server could not
 * complete is refused when it is asked for instead of failing file by file in the worker.
 */
final class Disk
{
    /**
     * Replaces the real probe in tests, which run as root, where every permission check passes.
     *
     * @var (callable(string $path, string $mode): bool)|null $mode is 'read' or 'write'
     */
    public static $probe = null;

    public static function readable(string $path): bool
    {
        return self::$probe !== null ? (bool) (self::$probe)($path, 'read') : is_readable($path);
    }

    public static function writable(string $path): bool
    {
        return self::$probe !== null ? (bool) (self::$probe)($path, 'write') : is_writable($path);
    }
}
