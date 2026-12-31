<?php

namespace Elcreator\aMount\Computer;

/**
 * Which version of a site file this is, as a mark the computer keeps with its part of an
 * interrupted upload and never looks into (docs/features/29-computer-files.md, "Resuming").
 *
 * PHP knows times to the second only, so a file touched less than {@see $quiet} seconds ago gets
 * no mark: a second edit within that time could look like the same version.
 */
final class SourceRev
{
    /** Seconds; a property for the tests, whose files are always fresh. */
    public static int $quiet = 2;

    /** @param resource $stream a file on this disk; null when its next version could not be told from this one */
    public static function of($stream): ?string
    {
        $stat = self::stat($stream);

        if ($stat === null || $stat['mtime'] <= 0 || time() - max($stat['mtime'], $stat['ctime']) < self::$quiet) {
            return null;
        }

        return self::identity($stream);
    }

    /**
     * Let a file just written grow old enough for its next change to get another date: until then
     * an edit during the transfer could not be told at its end.
     *
     * @param resource $stream
     */
    public static function settle($stream): void
    {
        $stat = self::stat($stream);
        $left = $stat === null ? 0 : self::$quiet - (time() - max($stat['mtime'], $stat['ctime']));

        if ($left > 0) {
            sleep(min($left, self::$quiet)); // a date in the future is not waited for
        }
    }

    /** @param resource $stream */
    public static function identity($stream): ?string
    {
        $stat = self::stat($stream);

        return $stat === null ? null : substr(hash('sha256', implode('|', [$stat['size'], $stat['mtime'], $stat['ino'], $stat['ctime']])), 0, 32);
    }

    /** @param resource $stream */
    private static function stat($stream): ?array
    {
        $meta = stream_get_meta_data($stream);

        if (($meta['wrapper_type'] ?? '') !== 'plainfile' || empty($meta['seekable']) || str_starts_with((string) ($meta['uri'] ?? ''), 'php://')) {
            return null;
        }

        $stat = fstat($stream);

        return is_array($stat) ? $stat : null;
    }

    /** The date of the file behind a stream, or null when it is no file. @param resource $stream */
    public static function mtime($stream): ?int
    {
        $stat = self::stat($stream);

        return $stat === null ? null : (int) $stat['mtime'];
    }
}
