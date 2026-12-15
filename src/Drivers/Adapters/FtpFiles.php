<?php

namespace Elcreator\aMount\Drivers\Adapters;

use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\UnableToListContents;

/**
 * The FTP adapter for servers that answer SIZE for a folder too, which the parent takes for a
 * file, and with a folder that cannot be listed told from an empty one.
 */
class FtpFiles extends FtpAdapter
{
    public function fileExists(string $path): bool
    {
        return parent::fileExists($path) && !$this->directoryExists($path);
    }

    /** Not deep: the parent's own recursion does not come back here for the folders below. */
    public function listContents(string $path, bool $deep): iterable
    {
        $empty = true;

        foreach (parent::listContents($path, $deep) as $item) {
            $empty = false;

            yield $item;
        }

        if ($empty && $path !== '' && !$this->directoryExists($path)) {
            throw UnableToListContents::atLocation($path, $deep, new \RuntimeException('the server refused to open the folder'));
        }
    }
}
