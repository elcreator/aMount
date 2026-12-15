<?php

namespace Elcreator\aMount\Services;

use Elcreator\aMount\Drivers\Drivers;
use Elcreator\aMount\Models\Mount;
use Generator;
use League\Flysystem\Filesystem;
use League\Flysystem\StorageAttributes;

/**
 * What a remote folder holds, the same way for every store.
 *
 * Adapters disagree on more than they should: a folder may be listed as a file with a trailing
 * slash, the folder asked for may be among its own contents, a prefix search may return the
 * neighbours (`Site2/` for `Site`), and paths may carry the server's own prefix. Everything
 * here comes out relative to the folder asked for, or not at all.
 */
final class RemoteTree
{
    /** Whether the path is one file. Some stores answer "exists" for a folder too. */
    public static function isFile(Mount $mount, Filesystem $fs, string $path): bool
    {
        return $fs->fileExists($path) && !Drivers::get($mount->driver)->isFolderMarker($mount->credentials(), $path);
    }

    /**
     * @return Generator<int, array{rel: string, path: string, dir: bool, size: ?int, mtime: ?int, mime: ?string}>
     *         `path` is what the store is asked for, `rel` the same below $folder
     */
    public static function walk(Mount $mount, Filesystem $fs, string $folder, bool $recursive): Generator
    {
        $folder = trim($folder, '/');
        $driver = Drivers::get($mount->driver);

        if ($driver->listsWholeTree() || !$recursive) {
            foreach ($fs->listContents($folder, $recursive) as $item) {
                $path = $driver->listsWholeTree() ? trim($item->path(), '/') : self::join($folder, self::name($item));
                $rel = self::below($folder, $path);

                if ($rel !== null) {
                    yield self::entry($item, $path, $rel);
                }
            }

            return;
        }

        $queue = [''];

        while ($queue !== []) {
            $at = array_shift($queue);

            foreach ($fs->listContents(self::join($folder, $at), false) as $item) {
                $rel = self::join($at, self::name($item));
                $entry = self::entry($item, self::join($folder, $rel), $rel);

                if ($entry['dir']) {
                    $queue[] = $rel;
                }

                yield $entry;
            }
        }
    }

    /** `$path` relative to `$folder`; null for the folder itself and for anything outside it. */
    public static function below(string $folder, string $path): ?string
    {
        if ($folder === '') {
            return $path === '' ? null : $path;
        }

        $length = mb_strlen($folder) + 1;

        // Dropbox answers in the real case of a folder asked for in another one.
        if (mb_strtolower(mb_substr($path, 0, $length)) !== mb_strtolower($folder . '/')) {
            return null;
        }

        $rel = mb_substr($path, $length);

        return $rel === '' ? null : $rel;
    }

    private static function entry(StorageAttributes $item, string $path, string $rel): array
    {
        $dir = $item->isDir() || str_ends_with($item->path(), '/');

        return [
            'rel' => $rel,
            'path' => $path,
            'dir' => $dir,
            'size' => $dir ? null : $item->fileSize(),
            'mtime' => $item->lastModified(),
            'mime' => $dir ? null : $item->mimeType(),
        ];
    }

    private static function name(StorageAttributes $item): string
    {
        $path = trim($item->path(), '/');
        $slash = strrpos($path, '/');

        return $slash === false ? $path : substr($path, $slash + 1);
    }

    private static function join(string $folder, string $name): string
    {
        return trim($folder . '/' . $name, '/');
    }
}
