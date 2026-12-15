<?php

namespace Elcreator\aMount\Drivers\Adapters;

use Google\Http\Batch;
use Google\Service\Drive;
use Throwable;

/**
 * Google's Drive service, remembering what the API refused.
 *
 * The Flysystem adapter sends every request in batches and skips the parts that failed, so a
 * folder the API refused to list looks empty and the files in it would be lost without a word.
 */
class GoogleDriveService extends Drive
{
    public ?Throwable $refused = null;

    /** Whether items of shared drives count in every request. */
    public bool $allDrives = false;

    public function createBatch(): Batch
    {
        return new GoogleDriveBatch($this);
    }
}
