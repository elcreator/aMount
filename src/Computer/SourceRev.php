<?php

namespace Elcreator\aMount\Computer;

/**
 * Which version of a site file this is, as a mark the computer keeps with its part of an
 * interrupted upload and never looks into (docs/features/29-computer-files.md, "Resuming").
 *
 * PHP knows times to the second only, so a file touched less than {@see $quiet} seconds ago gets
 * no mark: a second edit within that time could look like the same version.
 *
 * On Windows PHP's `ctime` is the date the file was made, so an edit that puts size and date back
 * shows nowhere in fstat(): there the contents are part of the mark ({@see blocks()}).
 */
final class SourceRev
{
    /** Seconds; a property for the tests, whose files are always fresh. */
    public static int $quiet = 2;

    /** A property so tests can play Windows on Linux. */
    public static string $hostOs = PHP_OS_FAMILY;

    /**
     * @param resource $stream a file on this disk; null when its next version could not be told from this one
     * @param string|null $blocks what {@see blocks()} gave for it
     */
    public static function of($stream, ?string $blocks = null): ?string
    {
        $stat = self::stat($stream);

        if ($stat === null || $stat['mtime'] <= 0 || time() - max($stat['mtime'], $stat['ctime']) < self::$quiet) {
            return null;
        }

        $identity = self::identity($stream);

        return $blocks === null || $identity === null ? $identity : substr(hash('sha256', $identity . '|' . $blocks), 0, 32);
    }

    /**
     * A digest of every block of the file, one after another, where only its contents tell two
     * versions apart; null elsewhere. Reads the whole file and leaves the stream at its start.
     *
     * @param resource $stream
     * @param callable(): void $beat called after each block
     */
    public static function blocks($stream, callable $beat): ?string
    {
        if (self::$hostOs !== 'Windows' || self::stat($stream) === null) {
            return null;
        }

        $out = '';
        rewind($stream);

        while (($block = (string) stream_get_contents($stream, Seal::CHUNK)) !== '') {
            $out .= self::digest($block);
            $beat();
        }

        rewind($stream);

        return $out;
    }

    /** Whether these are the bytes {@see blocks()} saw at this place of the file. */
    public static function isBlock(string $blocks, int $offset, string $bytes): bool
    {
        return $bytes === '' || substr($blocks, intdiv($offset, Seal::CHUNK) * 16, 16) === self::digest($bytes);
    }

    private static function digest(string $block): string
    {
        return hash('xxh128', $block, true);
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

        return $stat === null ? null : substr(hash('sha256', implode('|', [$stat['size'], $stat['mtime'], $stat['ino'], self::$hostOs === 'Windows' ? '' : $stat['ctime']])), 0, 32);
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
