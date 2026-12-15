<?php

namespace Elcreator\aMount\Services;

use Elcreator\aMount\Support\Disk;
use Elcreator\aMount\Support\Paths;
use Elcreator\aMount\Support\Scope;

/** Folders a download makes in the site: only where the manager could make them in the file manager. */
final class SiteFolder
{
    /** Whether the manager may have files put into this folder, which need not exist yet. */
    public static function open(Scope $scope, string $sitePath): bool
    {
        $absolute = Paths::absolute($sitePath);
        $probe = Transfer::existingParent($absolute);

        // denyFile() takes a path that may not exist yet; the nearest existing folder answers the rest.
        return $scope->denyFile($absolute) === null && $scope->denyDirectory($probe) === null && $scope->canCreateIn($probe);
    }

    /**
     * @return string[] the folders made, deepest last (none when it is already there)
     * @throws AmountException
     */
    public static function create(Scope $scope, string $sitePath): array
    {
        $absolute = Paths::absolute($sitePath);
        $deny = static fn (string $reason) => new AmountException('path_denied',
            AmountException::text('aMount::global.error_path_denied', ['reason' => $reason]), 403);
        $fail = static fn (string $error, int $status) => new AmountException($error,
            AmountException::text('aMount::global.error_folder_create', ['folder' => $sitePath]), $status);

        // Rules that probe nothing come first: outside the root, a protected or restricted place.
        if (($reason = $scope->denyFile($absolute)) !== null) {
            throw $deny($reason);
        }

        if (is_dir($absolute)) {
            return [];
        }

        $parent = Transfer::existingParent($absolute);

        if (($reason = $scope->denyDirectory($parent)) !== null) {
            throw $deny($reason);
        }

        if (!$scope->canCreateIn($parent)) {
            throw $fail('modify_denied', 403);
        }

        if (!Disk::writable($parent)) {
            throw $fail('folder_failed', 409);
        }

        $path = $parent;

        foreach (explode('/', substr($absolute, strlen($parent) + 1)) as $name) {
            $path .= '/' . $name;

            if (Transfer::nameProblem($name) !== null || is_link($path) || file_exists($path)) {
                throw $fail('folder_failed', 409);
            }
        }

        return Disk::makeFolder($absolute) ?? throw $fail('folder_failed', 409);
    }
}
