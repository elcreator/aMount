<?php

namespace Elcreator\aMount\Services;

use Closure;
use Elcreator\aMount\Computer\ComputerException;
use Elcreator\aMount\Computer\ComputerFilesystem;
use Elcreator\aMount\Computer\Part;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Support\Disk;
use Elcreator\aMount\Support\TransferAborted;
use RuntimeException;
use Throwable;

/**
 * Moves one file of a run to or from a computer, going on after an interruption
 * (docs/features/29-computer-files.md, "Resuming"). What a manager may do is asked by the caller's
 * closures at every try, not once: hours may lie between two of them.
 */
final class ComputerTransfer
{
    public function __construct(private readonly Run $run)
    {
    }

    /**
     * @param int $mount whose part it is
     * @param string $folder the site folder whose quota the file counts toward
     * @param Closure(bool $again): array{0: ComputerFilesystem, 1: string} $where the computer and
     *        the file to write, or an exception when it may not be written (any more)
     * @param Closure(int $size, string $target, string $part, bool $last): void $quota
     * @param Closure(int $here): bool $progress bytes of the file here; false = cancelled
     * @return array{target: string, size: int, mtime: int}
     */
    public function fetch(string $remote, int $mount, string $folder, Closure $where, Closure $quota, Closure $progress): array
    {
        $again = false;

        return (new Patience($this->run, 'down|' . $remote))->run(function (Patience $patience) use ($remote, $mount, $folder, $where, $quota, $progress, &$again): array {
            [$fs, $target] = $where($again);
            $again = true;
            $directory = dirname($target);

            if (Disk::makeFolder($directory) === null) {
                throw new RuntimeException('The folder "' . basename($directory) . '" cannot be created.');
            }

            $key = Part::key($mount, $remote, $directory);
            $part = Part::open($key, $mount, $folder, (string) $this->run->uuid);
            $size = $mtime = 0;
            $chunks = null;

            try {
                $chunks = $fs->computer->receive($remote, $part->offset(), $part->rev(),
                    static function (array $head) use ($fs, $remote, $part, $patience, $quota, $key, $target, $directory, &$size, &$mtime): void {
                        $size = (int) ($head['size'] ?? $fs->fileSize($remote)); // an old program's last answer may not repeat it
                        $mtime = (int) ($head['mtime'] ?? 0);
                        $resumable = isset($head['offset']);
                        $rev = $resumable && ($head['rev'] ?? '') !== '' ? (string) $head['rev'] : null;
                        $patience->version($resumable, $rev);
                        // First written down, then asked: of two at once each sees what the other will take.
                        $part->begin($rev, $size, $resumable ? (int) $head['offset'] : 0);
                        $quota($size, $target, $key);
                        $part->needRoom($directory, $size);
                    });

                foreach ($chunks as $piece) {
                    $part->write($piece);

                    if ($progress($part->length()) === false) {
                        throw new TransferAborted('The transfer was cancelled.');
                    }
                }

                if ($part->length() !== $size) {
                    throw new ComputerException('integrity', 'Size mismatch after download: expected ' . $size . ' bytes, got ' . $part->length() . '.');
                }

                [, $target] = $where(true); // the name may have been taken, or a right withdrawn, while it was coming
                $quota($size, $target, $key, true);
                // Copying to another disk takes its time, so the name is asked for once more after it.
                $target = $part->moveTo($target, fn () => $progress($size) !== false ?: throw new TransferAborted('The transfer was cancelled.'),
                    static fn (): string => $where(true)[1]);

                return ['target' => $target, 'size' => $size, 'mtime' => $mtime];
            } catch (Throwable $e) {
                $chunks = null; // closes the session

                if (Patience::transient($e) && $patience->resumable()) {
                    $part->pause();
                    $patience->kept($part->rev() === null ? 0 : $part->offset());
                } else {
                    $part->drop();
                }

                throw $e;
            }
        });
    }

    /**
     * @param Closure(bool $again): array{0: ComputerFilesystem, 1: string, 2: string} $what the computer,
     *        the file to send and the conflict policy, or an exception when it may not be read (any more)
     * @param Closure(int $there): bool $progress bytes of the file sent; false = cancelled
     */
    public function send(string $remote, Closure $what, Closure $progress): void
    {
        $again = false;

        (new Patience($this->run, 'up|' . $remote))->run(function (Patience $patience) use ($remote, $what, $progress, &$again): void {
            [$fs, $absolute, $onConflict] = $what($again);
            $again = true;
            $stream = @fopen($absolute, 'rb');

            if (!is_resource($stream)) {
                throw new RuntimeException('The file cannot be read.');
            }

            $sent = 0;

            try {
                $fs->computer->send($remote, $stream, $onConflict,
                    static fn (string $rev) => $patience->version(true, $rev === '' ? null : $rev),
                    static function (?int $offset) use ($patience, &$sent): void {
                        // What the computer has on its disk is known only when it says so, at the next try.
                        $offset === null ? $patience->version(false, null) : $patience->kept($offset);
                        $sent = (int) $offset;
                    },
                    static function (int $bytes) use ($progress, &$sent): void {
                        $sent += $bytes;

                        if ($progress($sent) === false) {
                            throw new TransferAborted('The transfer was cancelled.');
                        }
                    });
            } finally {
                fclose($stream);
            }
        });
    }
}
