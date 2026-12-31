<?php

namespace Elcreator\aMount\Services;

use RuntimeException;

/** The computer is asleep or unreachable: the run waits until `$until` and nothing has failed. */
final class ComputerAway extends RuntimeException
{
    /** The run's `bytes_done` before this file, for when it is tried again. */
    public int $base = 0;

    public function __construct(public readonly int $until, string $reason)
    {
        parent::__construct($reason);
    }
}
