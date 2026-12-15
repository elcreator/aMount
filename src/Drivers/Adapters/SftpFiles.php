<?php

namespace Elcreator\aMount\Drivers\Adapters;

use League\Flysystem\PathPrefixer;
use League\Flysystem\PhpseclibV3\ConnectionProvider;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\UnableToListContents;

/** The SFTP adapter, with a folder that cannot be read told from an empty one. */
class SftpFiles extends SftpAdapter
{
    private PathPrefixer $paths;

    public function __construct(private ConnectionProvider $connections, string $root)
    {
        parent::__construct($connections, $root);
        $this->paths = new PathPrefixer($root);
    }

    /** The parent calls this again for every folder below, so each one is checked. */
    public function listContents(string $path, bool $deep): iterable
    {
        $empty = true;

        foreach (parent::listContents($path, $deep) as $item) {
            $empty = false;

            yield $item;
        }

        // A readable empty folder still lists "." and "..".
        if ($empty && $this->connections->provideConnection()->rawlist($this->paths->prefixDirectoryPath($path)) === false && $this->directoryExists($path)) {
            throw UnableToListContents::atLocation($path, $deep, new \RuntimeException('the server refused to open the folder'));
        }
    }
}
