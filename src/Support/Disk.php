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

    /** Replaces the real figure in tests. @var (callable(string $folder): ?int)|null */
    public static $space = null;

    /** Bytes free on the disk of a folder; null when the server does not say. */
    public static function free(string $folder): ?int
    {
        if (self::$space !== null) {
            return (self::$space)($folder);
        }

        $free = function_exists('disk_free_space') ? @disk_free_space($folder) : false;

        return $free === false ? null : (int) $free;
    }

    public static function readable(string $path): bool
    {
        return self::$probe !== null ? (bool) (self::$probe)($path, 'read') : is_readable($path);
    }

    public static function writable(string $path): bool
    {
        return self::$probe !== null ? (bool) (self::$probe)($path, 'write') : is_writable($path);
    }

    /**
     * Make a folder and the missing ones above it, with the permissions the CMS gives new folders.
     *
     * @return string[]|null the folders made, deepest last; null when one could not be (none is left behind)
     */
    public static function makeFolder(string $absolute): ?array
    {
        $missing = [];

        for ($path = rtrim($absolute, '/'); !is_dir($path) && $path !== dirname($path); $path = dirname($path)) {
            array_unshift($missing, $path);
        }

        $made = [];

        foreach ($missing as $path) {
            if (@mkdir($path, 0775)) {
                self::folderMode($path);
                $made[] = $path;
            } elseif (!is_dir($path)) { // not made by another process meanwhile either
                self::removeFolders($made);

                return null;
            }
        }

        return $made;
    }

    /** @param string[] $folders as {@see makeFolder()} returned them; only empty ones go */
    public static function removeFolders(array $folders): void
    {
        foreach (array_reverse($folders) as $folder) {
            @rmdir($folder);
        }
    }

    /** The permissions the CMS gives new files (System settings, File manager). */
    public static function fileMode(string $path): void
    {
        if (($mode = self::configured('new_file_permissions', 0600)) !== null) {
            @chmod($path, $mode);
        }
    }

    /** What a new file gets: the CMS setting, else what the umask leaves. */
    public static function newFileMode(): int
    {
        return self::configured('new_file_permissions', 0600) ?? (0666 & ~umask());
    }

    /**
     * Set explicitly, because the umask cuts what mkdir() is given. The parent's group
     * permissions and setgid are kept: the page and the queue worker may be two accounts that
     * share only a group, and either must be able to add files here later.
     */
    private static function folderMode(string $path): void
    {
        clearstatcache(true, $path);
        $mode = self::configured('new_folder_permissions', 0700) ?? 0775;

        @chmod($path, $mode | ((int) @fileperms(dirname($path)) & 0070) | ((int) @fileperms($path) & 02000));
    }

    /** An octal setting, or null when it is missing or would lock the owner out. */
    private static function configured(string $setting, int $owner): ?int
    {
        $value = trim((string) evo()->getConfig($setting, ''));
        $mode = preg_match('/^[0-7]{3,4}$/', $value) ? octdec($value) & 0777 : 0;

        return ($mode & $owner) === $owner ? $mode : null;
    }
}
