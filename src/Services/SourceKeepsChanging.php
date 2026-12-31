<?php

namespace Elcreator\aMount\Services;

use RuntimeException;

/** Every try found another version of the file: trying on would never end. */
final class SourceKeepsChanging extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('source_changed: the file changes again and again while it is being transferred. Try when nothing writes to it.');
    }
}
