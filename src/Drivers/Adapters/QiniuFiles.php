<?php

namespace Elcreator\aMount\Drivers\Adapters;

use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\UnableToListContents;
use Overtrue\Flysystem\Qiniu\QiniuAdapter;

/**
 * The Qiniu adapter, listing one folder and all of it: the parent searches by bare prefix
 * (`Site` finds `Site2/...` too), stops at the first 1000 objects, takes folder markers for
 * files and a refusal for an empty folder.
 */
class QiniuFiles extends QiniuAdapter
{
    public function listContents(string $path, bool $deep): iterable
    {
        $prefix = trim($path, '/');
        $prefix = $prefix === '' ? '' : $prefix . '/';
        $marker = null;

        do {
            [$page, $error] = $this->page($prefix, $marker, $deep ? null : '/');

            if ($error !== null) {
                throw UnableToListContents::atLocation($path, $deep, new \RuntimeException(is_object($error) && method_exists($error, 'message') ? (string) $error->message() : 'Qiniu refused'));
            }

            foreach ($page['commonPrefixes'] ?? [] as $folder) {
                yield new DirectoryAttributes(rtrim((string) $folder, '/'));
            }

            foreach ($page['items'] ?? [] as $item) {
                $key = (string) $item['key'];

                if ($key === $prefix) {
                    continue;
                }

                yield str_ends_with($key, '/')
                    ? new DirectoryAttributes(rtrim($key, '/'))
                    : new FileAttributes($key, (int) ($item['fsize'] ?? 0), null, isset($item['putTime']) ? intdiv((int) $item['putTime'], 10000000) : null, $item['mimeType'] ?? null);
            }

            $marker = (string) ($page['marker'] ?? '');
        } while ($marker !== '');
    }

    /** @return array{0: ?array, 1: mixed} the page and the error, as Qiniu's SDK returns them */
    protected function page(string $prefix, ?string $marker, ?string $delimiter): array
    {
        return $this->getBucketManager()->listFiles($this->bucket, $prefix, $marker, 1000, $delimiter);
    }
}
