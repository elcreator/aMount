<?php

namespace Elcreator\aMount\Services;

use RuntimeException;

/**
 * A download refused before it started: files of these names are already here, and the caller
 * did not say what to do with them (`on_conflict`, {@see Transfer::STRATEGIES}).
 */
final class NamesTaken extends RuntimeException
{
    /** @param array<int, string> $names */
    public function __construct(public readonly array $names)
    {
        $shown = array_slice($names, 0, 5);
        $more = count($names) - count($shown);

        parent::__construct('"' . implode('", "', $shown) . '"' . ($more > 0 ? ' and ' . $more . ' more' : '')
            . (count($names) === 1 ? ' already exists here.' : ' already exist here.'));
    }
}
