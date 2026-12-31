<?php

namespace Elcreator\aMount\Computer;

use League\Flysystem\Filesystem;

/** A computer's folders, for who can go on with an interrupted transfer: Flysystem's calls know no offset. */
final class ComputerFilesystem extends Filesystem
{
    public function __construct(public readonly Adapter $computer)
    {
        parent::__construct($computer);
    }
}
