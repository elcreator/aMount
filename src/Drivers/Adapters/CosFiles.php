<?php

namespace Elcreator\aMount\Drivers\Adapters;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use Overtrue\Flysystem\Cos\CosAdapter;

/**
 * The Tencent COS adapter, listing a whole folder: the parent stops at the first 1000 objects,
 * drops the markers empty folders are kept as, and leaves the mount's prefix in the paths.
 */
class CosFiles extends CosAdapter
{
    public function listContents(string $path, bool $deep): iterable
    {
        $prefix = $this->prefixer->prefixDirectoryPath($path);
        $marker = '';

        do {
            $page = $this->page(['prefix' => $prefix, 'delimiter' => $deep ? '' : '/', 'marker' => $marker, 'max-keys' => 1000]);
            $last = '';

            foreach (self::rows($page['CommonPrefixes'] ?? []) as $row) {
                $last = strcmp($last, (string) $row['Prefix']) < 0 ? (string) $row['Prefix'] : $last;

                yield new DirectoryAttributes($this->prefixer->stripDirectoryPrefix((string) $row['Prefix']));
            }

            foreach (self::rows($page['Contents'] ?? []) as $row) {
                $key = (string) $row['Key'];
                $last = strcmp($last, $key) < 0 ? $key : $last;

                if ($key === $prefix) {
                    continue;
                }

                yield str_ends_with($key, '/')
                    ? new DirectoryAttributes($this->prefixer->stripDirectoryPrefix($key))
                    : new FileAttributes($this->prefixer->stripPrefix($key), (int) $row['Size'], null, strtotime((string) $row['LastModified']) ?: null);
            }

            $more = ($page['IsTruncated'] ?? 'false') === 'true';
            $marker = is_string($page['NextMarker'] ?? null) && $page['NextMarker'] !== '' ? $page['NextMarker'] : $last;
        } while ($more && $marker !== '');
    }

    /** One page of "GET Bucket". @return array<string, mixed> */
    protected function page(array $query): array
    {
        return $this->getBucketClient()->getObjects($query)->toArray();
    }

    /** XML turned into an array gives one element as itself, not as a list of one. */
    private static function rows(mixed $rows): array
    {
        return !is_array($rows) || $rows === [] ? [] : (array_is_list($rows) ? $rows : [$rows]);
    }
}
