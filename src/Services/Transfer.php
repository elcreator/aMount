<?php

namespace Elcreator\aMount\Services;

use Closure;
use Elcreator\aMount\Computer\Client;
use Elcreator\aMount\Computer\ComputerFilesystem;
use Elcreator\aMount\Computer\Part;
use Elcreator\aMount\Drivers\Drivers;
use Elcreator\aMount\Models\FileEntry;
use Elcreator\aMount\Models\Mount;
use Elcreator\aMount\Models\Rule;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Support\Disk;
use Elcreator\aMount\Support\DiskException;
use Elcreator\aMount\Support\EventLog;
use Elcreator\aMount\Support\Paths;
use Elcreator\aMount\Support\Principal;
use Elcreator\aMount\Support\ProgressStream;
use Elcreator\aMount\Support\Reason;
use Elcreator\aMount\Support\Scope;
use Elcreator\aMount\Support\TransferAborted;
use League\Flysystem\Filesystem;
use RuntimeException;
use Throwable;

/**
 * Brings offloaded files back ("restore that backup").
 *
 * Writing into the site is the dangerous direction, so the rules are strict and
 * all of them live in {@see destination()} and {@see download()}, which are
 * plain functions of their arguments and can be tested without a queue:
 *
 *  - the destination must be somewhere the asking user can see AND add files to,
 *    and that the web server itself can write to;
 *  - an executable or server-configuration file name is refused unless that user
 *    may edit code — a stored `shell.php` must not become a way around the
 *    code permissions;
 *  - an existing file is never replaced unless asked, and then only if the user
 *    could modify it anyway and the web server can write it;
 *  - the bytes go to `<name>.amount-part`, their size is verified, and only then
 *    is the name taken, so a crash never leaves a half-file under the real name;
 *  - the file's mtime is set to the recorded one, so the next scan sees the
 *    restored file as unchanged and does not upload it again.
 *
 * There is deliberately no database restore here: the CMS forbids queued
 * restores, so a downloaded dump is restored by its own Backup manager.
 */
final class Transfer
{
    /** Extensions a web server may execute or treat as configuration. */
    private const EXECUTABLE = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'inc',
        'shtml', 'cgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'sh', 'bash', 'exe', 'bat', 'cmd', 'com', 'dll', 'htaccess',
    ];

    private const RESERVED_NAMES = ['.htaccess', '.htpasswd', '.user.ini', 'web.config', 'php.ini', '.env', 'ng.inx', 'ht.access', 'caddyfile'];

    /** destination(): check everything but an existing file - that is decided per file while the run works. */
    public const LATER = 'later';

    /**
     * What a download may do with a name already taken here, decided per file: keep the file,
     * replace an older one, replace any, or store the new file under a free name (`a(1).txt`).
     */
    public const STRATEGIES = ['skip', 'newer', 'overwrite', 'rename'];

    /** Windows device names: `CON`, `con.txt`, `LPT1.tar.gz` cannot be created there. */
    private const WINDOWS_DEVICES = ['con', 'prn', 'aux', 'nul', 'com0', 'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8',
        'com9', 'lpt0', 'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9'];

    /** Whose naming rules apply (a property so tests can play Windows on Linux). */
    public static string $hostOs = PHP_OS_FAMILY;

    /**
     * Why this server's filesystem cannot hold `$name`, or null. Said out loud: a file that
     * cannot be written is a failure with a reason, never a silent skip.
     */
    public static function nameProblem(string $name): ?string
    {
        if (strlen($name) > 255) {
            return '"' . mb_substr($name, 0, 40) . '..." is longer than 255 bytes.';
        }
        if (self::$hostOs === 'Windows') {
            if (preg_match('/[<>:"|?*\\x00-\\x1F]/', $name)) {
                return '"' . $name . '" holds a character Windows does not allow (< > : " | ? * or a control character).';
            }
            if (preg_match('/[. ]$/', $name)) {
                return '"' . $name . '" ends with a dot or a space, which Windows drops.';
            }
            $stem = strtolower(explode('.', rtrim($name, '. '))[0]);
            if (in_array(trim($stem), self::WINDOWS_DEVICES, true)) {
                return '"' . $name . '" is a name Windows reserves (CON, PRN, AUX, NUL, COM1-9, LPT1-9).';
            }
        }

        return null;
    }

    /**
     * On a case-insensitive disk (Windows, macOS) `Photo.jpg` and `photo.jpg` are one file:
     * the existing entry's real name when it differs from `$name` only in case, else null.
     */
    public static function caseTwin(string $directory, string $name): ?string
    {
        if (!in_array(self::$hostOs, ['Windows', 'Darwin'], true) || !is_dir($directory)) {
            return null;
        }
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry !== $name && strcasecmp($entry, $name) === 0) {
                return $entry;
            }
        }

        return null;
    }

    private ?Closure $report;

    public function __construct(
        private Run $run,
        private Rule $rule,
        private Mount $mount,
        private Principal $principal,
        private Scope $scope,
        private Filesystem $fs,
        ?callable $report = null,
        private float $heartbeatEvery = 2.0,
        private ?Closure $recheck = null,
        private ?float $handOver = null
    ) {
        $this->report = $report === null ? null : Closure::fromCallable($report);
    }

    // ------------------------------------------------------------------
    // Pure rules
    // ------------------------------------------------------------------

    /** An existing file about to be replaced: the web server must be able to write it (a read-only file on Windows is not). */
    private static function replaceable(string $target, string $name, string $folder): string
    {
        if (!Disk::writable($target)) {
            throw new DiskException('"' . $name . '" in "' . $folder . '" cannot be replaced: the web server has no write permission on that file.');
        }

        return $target;
    }

    /** Whether a file name could run as code or reconfigure the server. */
    public static function isExecutableName(string $name): bool
    {
        $name = strtolower(trim($name));

        if ($name === '' || in_array($name, self::RESERVED_NAMES, true) || str_starts_with($name, '.ht')) {
            return true;
        }

        // Every dot-separated part, not just the last: `shell.php.jpg` runs on
        // servers that map handlers by any extension.
        foreach (array_slice(explode('.', $name), 1) as $extension) {
            if (in_array(trim($extension), self::EXECUTABLE, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Where a stored file would be written, or why it must not be.
     *
     * @param string|null $to site folder; null = where the file came from
     * @param bool $allowCode false = whoever asked may not write server code this time, whatever the account may do
     * @return string absolute path of the file to write
     *
     * @throws RuntimeException with a plain-English reason
     */
    public static function destination(Scope $scope, FileEntry $entry, ?string $to, bool|string $overwrite, bool $allowCode = true): string
    {
        $name = basename(str_replace('\\', '/', (string) $entry->local_path));

        if ($name === '' || $name === '.' || $name === '..') {
            throw new RuntimeException('The stored file has no usable name.');
        }

        if (($problem = static::nameProblem($name)) !== null) {
            throw new TransferConflict('name_not_allowed', $problem);
        }

        if (static::isExecutableName($name) && !static::mayEditCode($scope->principal())) {
            throw new RuntimeException('"' . $name . '" is an executable or server-configuration file and can only be restored by someone who may edit code.');
        }

        if (!$allowCode && static::isExecutableName($name)) {
            throw new RuntimeException('"' . $name . '" is an executable or server-configuration file, and this call may not write code (eMCP: code tools and the mcp:code scope).');
        }

        if ($to === null || trim($to) === '') {
            $folder = dirname(str_replace('\\', '/', (string) $entry->local_path));
            $folder = $folder === '.' ? '' : $folder;
        } elseif (str_contains(str_replace('\\', '/', (string) $entry->local_path), '/') && str_starts_with(str_replace('\\', '/', (string) $entry->local_path), rtrim((string) Paths::clean($to), '/') . '/')) {
            // A recursive fetch: the entry already names its subfolder under the destination.
            $folder = dirname(str_replace('\\', '/', (string) $entry->local_path));
        } else {
            $folder = Paths::clean($to);

            if ($folder === null) {
                throw new RuntimeException('The destination folder is not a valid path.');
            }
        }

        // A store names the files of a recursive fetch: `..` must never climb out.
        if (Paths::clean($folder) === null) {
            throw new RuntimeException('The destination folder is not a valid path.');
        }

        $directory = Paths::absolute($folder);
        $target = rtrim($directory, '/') . '/' . $name;

        // Rules that need no folder to exist: root, protected folders, file groups.
        if (($reason = $scope->denyFile($target)) !== null) {
            throw new RuntimeException('The destination "' . $folder . '" is not available to you (' . $reason . ').');
        }

        // The folder may have been removed by a `move` rule; it is recreated, but
        // only below a folder the user could have created it in themselves.
        $probe = static::existingParent($directory);

        if ($scope->denyDirectory($probe) !== null || !$scope->canCreateIn($probe)) {
            throw new RuntimeException('You may not add files to "' . $folder . '".');
        }

        // The manager may, but the web server's account must be able to as well.
        if (!Disk::writable($probe)) {
            throw new DiskException('The site cannot write into "' . $folder . '": the web server has no write permission there.');
        }

        // Only now is the folder's contents looked at; the new name passes the rules of the asked one.
        if ($overwrite === 'rename') {
            $name = static::freeName($directory, $name);
            $target = rtrim($directory, '/') . '/' . $name;

            if (($reason = $scope->denyFile($target)) !== null) {
                throw new RuntimeException('"' . $name . '" in "' . $folder . '" is not available to you (' . $reason . ').');
            }
        }

        if (is_link($target) || is_dir($target)) {
            throw new RuntimeException('"' . $name . '" cannot be written: a link or folder is in the way.');
        }

        if (($twin = static::caseTwin($directory, $name)) !== null) {
            throw new TransferConflict('case_collision', '"' . $twin . '" is already in "' . $folder . '", and this server\'s disk treats it as the same name as "'
                . $name . '" - nothing was replaced.');
        }

        if (!file_exists($target) || $overwrite === self::LATER) {
            return $target;
        }

        if ($overwrite === 'skip') {
            throw new TransferConflict('conflict', '"' . $name . '" is already in "' . $folder . '" - kept (replacing files is not allowed for this transfer).');
        }

        if ($overwrite === 'newer') {
            $here = (int) @filemtime($target);
            if ((int) $entry->mtime <= $here) {
                throw new TransferConflict('conflict', '"' . $name . '" in "' . $folder . '" is newer here (or as new) - kept.');
            }
            if (!$scope->canModify($target)) {
                throw new RuntimeException('"' . $name . '" already exists in "' . $folder . '" and you may not replace it.');
            }

            return static::replaceable($target, $name, $folder);
        }

        if (!$overwrite || !$scope->canModify($target)) {
            throw new RuntimeException('"' . $name . '" already exists in "' . $folder . '"' . ($overwrite ? ' and you may not replace it.' : '.'));
        }

        return static::replaceable($target, $name, $folder);
    }

    /** `$name`, or the first of `name(1).ext`, `name(2).ext`... nobody has taken (as the CMS file browser numbers uploads). */
    public static function freeName(string $directory, string $name): string
    {
        $directory = rtrim($directory, '/');
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = $extension === '' ? $name : substr($name, 0, -strlen($extension) - 1);
        $free = $name;

        for ($i = 1; file_exists($directory . '/' . $free) || is_link($directory . '/' . $free) || static::caseTwin($directory, $free) !== null; $i++) {
            $free = $stem . '(' . $i . ')' . ($extension === '' ? '' : '.' . $extension);
        }

        return $free;
    }

    /** The nearest folder that exists, the given one included. */
    public static function existingParent(string $directory): string
    {
        while (!is_dir($directory) && $directory !== dirname($directory)) {
            $directory = dirname($directory);
        }

        return $directory;
    }

    /**
     * Stream one remote file to `$absolute` through `<name>.amount-part`.
     *
     * @param callable(int): bool|null $progress return false to abort
     *
     * @param bool $sized false for a document the store exports: its size is not known before it is here
     *
     * @throws RuntimeException|TransferAborted
     */
    public static function download(Filesystem $fs, string $remotePath, string $absolute, ?int $mtime = null, bool $overwrite = false, ?callable $progress = null, bool $sized = true): void
    {
        if (file_exists($absolute) && !$overwrite) {
            throw new RuntimeException('"' . basename($absolute) . '" already exists.');
        }

        $directory = dirname($absolute);

        if (Disk::makeFolder($directory) === null) {
            throw new RuntimeException('The folder "' . basename($directory) . '" cannot be created.');
        }

        $part = $absolute . '.amount-part';

        if (is_link($part)) {
            throw new RuntimeException('A link is in the way of the temporary file.');
        }

        if (file_exists($part)) {
            @unlink($part);
        }

        $expected = $sized ? (int) $fs->fileSize($remotePath) : null;
        $in = $fs->readStream($remotePath);
        $out = @fopen($part, 'wb');

        if (!is_resource($out)) {
            if (is_resource($in)) {
                fclose($in);
            }

            throw new RuntimeException('The file cannot be written to "' . basename($directory) . '".');
        }

        if ($progress !== null) {
            ProgressStream::attach($in, $progress);
        }

        try {
            if (stream_copy_to_stream($in, $out) === false) {
                throw new RuntimeException('The download was interrupted.');
            }
        } catch (Throwable $e) {
            fclose($out);
            is_resource($in) && fclose($in);
            @unlink($part);

            throw $e;
        }

        fclose($out);
        is_resource($in) && fclose($in);
        clearstatcache(true, $part);

        $got = (int) filesize($part);

        if ($expected !== null && $got !== $expected) {
            @unlink($part);

            throw new RuntimeException('Size mismatch after download: expected ' . $expected . ' bytes, got ' . $got . '.');
        }

        if (!@rename($part, $absolute)) {
            @unlink($part);

            throw new RuntimeException('The downloaded file could not be moved into place.');
        }

        Disk::fileMode($absolute);

        if ($mtime !== null && $mtime > 0) {
            @touch($absolute, $mtime);
        }
    }

    private static function mayEditCode(Principal $principal): bool
    {
        foreach (['save_snippet', 'save_plugin', 'save_module'] as $permission) {
            if ($principal->can($permission)) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // The run
    // ------------------------------------------------------------------

    /** @return bool true = the run reached a final state */
    public function work(?float $deadline = null): bool
    {
        $payload = is_array($this->run->payload_json) ? $this->run->payload_json : [];
        $ids = array_values(array_map('intval', (array) ($payload['entries'] ?? [])));
        $results = (array) ($payload['results'] ?? []);
        unset($payload['retry']); // Patience keeps it in the run while a file is tried
        $to = isset($payload['to']) && $payload['to'] !== '' ? (string) $payload['to'] : null;
        $overwrite = in_array($payload['on_conflict'] ?? null, self::STRATEGIES, true) ? (string) $payload['on_conflict'] : !empty($payload['overwrite']);
        $deleteRemote = !empty($payload['delete_remote']);
        $quota = isset($payload['quota']) ? (int) $payload['quota'] : null;
        $allowCode = (bool) ($payload['allow_code'] ?? true);
        $processed = 0;
        $exports = Drivers::get($this->mount->driver)->exports();

        if (!Runs::advance($this->run, [
            'status' => Run::UPLOADING,
            'started_at' => $this->run->started_at ?? now(),
            'files_total' => count($ids),
            'bytes_done' => $this->bytesOf($results), // without what a killed worker had of a file it did not finish
            'heartbeat_at' => now(),
        ])) {
            return true;
        }

        if (!isset($payload['folders_made'])) {
            [$payload['folders_made'], $payload['folder_errors']] = $this->makeFolders((array) ($payload['folders'] ?? []));
            unset($payload['folders']);

            if (!Runs::advance($this->run, ['payload_json' => $payload, 'heartbeat_at' => now()])) {
                return true;
            }
        }

        foreach ($ids as $id) {
            if (isset($results[$id])) {
                continue;
            }

            if (Runs::stopped($this->run)) {
                return true;
            }

            if ($processed > 0 && $deadline !== null && microtime(true) >= $deadline) {
                return false;
            }

            $processed++;
            $entry = FileEntry::query()->whereKey($id)->where('rule_id', $this->rule->getKey())->first();

            if ($entry === null) {
                $results[$id] = ['ok' => false, 'error' => 'The file is no longer known to aMount.'];
            } else {
                try {
                    $results[$id] = $this->restore($entry, $to, $overwrite, $deleteRemote, $quota, $allowCode, $exports);
                } catch (TransferConflict $e) {
                    $results[$id] = ['ok' => false, 'skipped' => true, 'code' => $e->errorCode, 'error' => mb_substr($e->getMessage(), 0, 500)];
                } catch (ComputerAway | AccessLost | SliceOver $e) {
                    throw $e;
                } catch (TransferAborted $e) {
                    return true;
                } catch (Throwable $e) {
                    if (Runs::stopped($this->run)) {
                        return true;
                    }

                    $results[$id] = ['ok' => false, 'error' => Mounts::redact(Reason::of($e), $this->mount)];
                }

                if (!$results[$id]['ok']) {
                    $results[$id]['path'] = (string) $entry->local_path;
                }
            }

            $done = count(array_filter($results, static fn ($r) => !empty($r['ok'])));
            $failed = count(array_filter($results, static fn ($r) => empty($r['ok']) && ($r['code'] ?? '') !== 'conflict')); // kept as asked is no failure
            $bytes = $this->bytesOf($results);

            $payload['results'] = $results;

            if (!Runs::advance($this->run, [
                'payload_json' => $payload,
                'files_done' => $done,
                'files_failed' => $failed,
                'bytes_done' => $bytes,
                'current_file' => null,
                'heartbeat_at' => now(),
            ])) {
                return true;
            }

            $this->emit(!empty($results[$id]['ok']) ? 'Downloaded ' . basename((string) ($entry->local_path ?? '')) : self::named($results[$id]), empty($results[$id]['ok']) ? 'warning' : 'info');
        }

        $done = (int) $this->run->files_done;
        $folders = (int) ($payload['folders_made'] ?? 0);
        $problems = $this->run->notWritten();
        $kept = array_values(array_filter($problems, static fn (array $p) => $p['kept']));
        $broken = array_values(array_filter($problems, static fn (array $p) => !$p['kept']));
        $first = static fn (array $list) => self::named(['path' => $list[0]['path'], 'error' => $list[0]['reason']]);
        $message = 'Downloaded ' . $done . ' file(s)'
            . ($folders > 0 ? ', made ' . $folders . ' folder(s)' : '')
            . ($kept !== [] ? '; ' . count($kept) . ' not written (already here): ' . $first($kept) : '')
            . ($broken !== [] ? '; ' . count($broken) . ' failed: ' . $first($broken) : '');

        // Files that are all here already are no failure: asking again for a folder is how new files in it are fetched.
        $status = $broken !== [] && $done === 0 && $folders === 0 ? Run::FAILED : Run::DONE;

        if (Runs::advance($this->run, [
            'status' => $status,
            'message' => mb_substr(rtrim($message, '.') . '.', 0, 500),
            'finished_at' => now(),
        ])) {
            EventLog::run($this->run);
        }

        $this->emit($message, $status === Run::FAILED ? 'error' : 'info');

        return true;
    }

    /** @param array<int, array<string, mixed>> $results by entry id */
    private function bytesOf(array $results): int
    {
        return (int) FileEntry::query()->whereIn('id', array_keys($results))->sum('size');
    }

    /**
     * The folders of the tree asked for, empty ones included. Made here and not when the download
     * was asked for, so the account that writes the files is the one that owns their folders.
     *
     * @param string[] $folders site paths, parents first
     * @return array{0: int, 1: array<int, array{path: string, error: string}>}
     */
    private function makeFolders(array $folders): array
    {
        $made = 0;
        $errors = [];

        foreach ($folders as $folder) {
            try {
                $made += count(SiteFolder::create($this->scope, (string) $folder));
            } catch (Throwable $e) {
                $errors[] = ['path' => (string) $folder, 'error' => Reason::of($e)];
            }
        }

        return [$made, $errors];
    }

    /** A reason with the file it is about, unless it names the file itself. */
    private static function named(array $result): string
    {
        $error = (string) ($result['error'] ?? 'unknown error');
        $name = basename((string) ($result['path'] ?? ''));

        return $name === '' || str_contains($error, $name) ? $error : '"' . $name . '": ' . $error;
    }

    /** Bytes in the destination folder, measured once per run and kept up to date. */
    private ?int $folderUsed = null;

    private int $folderMeasured = 0;

    /** Seconds: a folder of thousands of files is not walked for each of them. */
    private const MEASURED_FOR = 60;

    /**
     * @param array<string, string> $exports {@see \Elcreator\aMount\Drivers\Driver::exports()}
     * @return array{ok: bool, error?: string, warning?: string}
     */
    private function restore(FileEntry $entry, ?string $to, bool|string $overwrite, bool $deleteRemote, ?int $quota = null, bool $allowCode = true, array $exports = []): array
    {
        if ($entry->status !== FileEntry::UPLOADED) {
            return ['ok' => false, 'error' => 'The file is not stored remotely.'];
        }

        if ($this->fs instanceof ComputerFilesystem) {
            return $this->fromComputer($entry, $to, $overwrite, $deleteRemote, $quota, $allowCode);
        }

        // Re-validated here, as the user stands now, not as they stood when they asked.
        $target = static::destination($this->scope, $entry, $to, $overwrite, $allowCode);

        // The site folder's quota: checked before a byte moves.
        if ($quota !== null && $to !== null) {
            $this->folderUsed ??= static::folderBytes(Paths::absolute((string) Paths::clean($to)));
            $replacing = is_file($target) ? (int) filesize($target) : 0;
            if ($this->folderUsed - $replacing + (int) $entry->size > $quota) {
                throw new TransferConflict('quota_exceeded', '"' . basename($target) . '" would take "' . $to . '" over its quota of '
                    . round($quota / 1048576) . ' MB (' . round($this->folderUsed / 1048576) . ' MB used).');
            }
        }

        $lastBeat = microtime(true);
        $read = 0;
        $base = (int) $this->run->bytes_done;
        $file = (string) $entry->local_path;
        $sized = $exports === [] || !isset($exports[$this->fs->mimeType($entry->remote_path)]);

        static::download($this->fs, $entry->remote_path, $target, (int) $entry->mtime, $overwrite !== 'rename' && (bool) $overwrite, function (int $chunk) use (&$read, &$lastBeat, $base, $file): bool {
            $read += $chunk;

            if (microtime(true) - $lastBeat < $this->heartbeatEvery) {
                return true;
            }

            $lastBeat = microtime(true);
            $this->emit('Downloading ' . basename($file), 'info', ['file' => $file, 'bytes_done' => $base + $read]);

            return Runs::advance($this->run, ['bytes_done' => $base + $read, 'current_file' => mb_substr($file, 0, 1000), 'heartbeat_at' => now()]);
        }, $sized);

        if ($quota !== null && $this->folderUsed !== null) {
            $this->folderUsed += (int) $entry->size;
        }

        return $this->restored($entry, $target, $overwrite, $deleteRemote, $sized ? [] : ['size' => (int) @filesize($target)]);
    }

    /**
     * From a computer: the part that is here already is kept when the line breaks, and the next
     * try goes on from it ({@see ComputerTransfer}).
     *
     * @return array{ok: bool, error?: string, warning?: string}
     */
    private function fromComputer(FileEntry $entry, ?string $to, bool|string $overwrite, bool $deleteRemote, ?int $quota, bool $allowCode): array
    {
        $lastBeat = microtime(true);
        $base = (int) $this->run->bytes_done;
        $file = (string) $entry->local_path;
        $folder = (string) Paths::clean((string) $to);

        $where = function (bool $again) use ($entry, $to, $overwrite, $allowCode): array {
            if ($again && $this->recheck !== null) {
                $now = ($this->recheck)();
                [$this->principal, $this->scope, $this->fs] = [$now['principal'], $now['scope'], $now['fs']];
            }

            return [$this->fs, static::destination($this->scope, $entry, $to, $overwrite, $allowCode)];
        };

        $replacing = 0;
        $measured = static fn (): int => static::folderBytes(Paths::absolute($folder));

        // Asked when the computer has said how large the file is now, before a byte of it moves,
        // and again before it takes its name: others may have filled the folder meanwhile.
        $room = function (int $size, string $target, string $part, bool $last = false) use ($quota, $to, $folder, $measured, &$replacing): void {
            $replacing = is_file($target) ? (int) filesize($target) : 0;

            if ($quota === null || $to === null) {
                return;
            }

            if ($last || $this->folderUsed === null || time() - $this->folderMeasured > self::MEASURED_FOR) {
                [$this->folderUsed, $this->folderMeasured] = [$measured(), time()];
            }

            $over = fn (): int => $this->folderUsed + Part::bytes($folder, $part) - $replacing + $size - $quota;

            if ($over() > 0) {
                Part::makeRoom($over(), static fn (): bool => $over() <= 0, $part, $folder);
            }

            if ($over() > 0) {
                throw new TransferConflict('quota_exceeded', '"' . basename($target) . '" would take "' . $to . '" over its quota of '
                    . round($quota / 1048576) . ' MB (' . round(($this->folderUsed + Part::bytes($folder, $part)) / 1048576) . ' MB used).');
            }
        };

        $progress = function (int $here) use (&$lastBeat, $base, $file): bool {
            if (microtime(true) - $lastBeat < $this->heartbeatEvery) {
                return true;
            }

            $lastBeat = microtime(true);
            $this->emit('Downloading ' . basename($file), 'info', ['file' => $file, 'bytes_done' => $base + $here]);

            return Runs::advance($this->run, ['bytes_done' => $base + $here, 'current_file' => mb_substr($file, 0, 1000), 'heartbeat_at' => now()]);
        };

        try {
            if ($quota !== null && $to !== null) {
                // The computer is told the limit too, so both sides know each other's.
                if ($this->folderUsed === null) {
                    [$this->folderUsed, $this->folderMeasured] = [$measured(), time()];
                }

                Client::$destination = ['folder' => (string) $to, 'quota' => $quota, 'used' => $this->folderUsed];
            }

            $got = (new ComputerTransfer($this->run, $this->handOver))->fetch((string) $entry->remote_path, (int) $this->mount->getKey(), $folder, $where, $room, $progress);
        } catch (ComputerAway $e) {
            $e->base = $base;

            throw $e;
        } finally {
            Client::$destination = null;
        }

        Disk::fileMode($got['target']);
        $mtime = $got['mtime'] > 0 ? $got['mtime'] : (int) $entry->mtime;

        if ($mtime > 0) {
            @touch($got['target'], $mtime);
        }

        if ($this->folderUsed !== null) {
            $this->folderUsed += $got['size'] - $replacing;
        }

        return $this->restored($entry, $got['target'], $overwrite, $deleteRemote, ['size' => $got['size'], 'mtime' => $mtime]);
    }

    /**
     * Note in the index that the file is here, and delete the store's copy when asked to.
     *
     * @param array<string, int> $update what turned out different from the index
     * @return array{ok: bool, warning?: string, path?: string, stored_as?: string}
     */
    private function restored(FileEntry $entry, string $target, bool|string $overwrite, bool $deleteRemote, array $update): array
    {
        $file = (string) $entry->local_path;
        $result = ['ok' => true];
        if ($overwrite === 'rename' && basename($target) !== basename($file)) {
            $result += ['path' => $file, 'stored_as' => basename($target)];
        }

        if (rtrim($target, '/') === rtrim(Paths::absolute($entry->local_path), '/')) {
            // Back where it was: index it as present, so a `move` rule's next scan
            // treats it as unchanged rather than new.
            $update += ['local_removed' => false, 'seen_at' => now()];
        }

        if ($deleteRemote) {
            try {
                $this->fs->delete($entry->remote_path);
                $update += ['status' => FileEntry::EXPIRED, 'error' => null];
            } catch (Throwable $e) {
                $result['warning'] = 'Downloaded, but the remote copy could not be deleted.';
            }
        }

        if ($update !== []) {
            $entry->forceFill($update)->save();
        }

        return $result;
    }

    /** Total size of the files under a folder (the quota's "used"). */
    public static function folderBytes(string $absolute): int
    {
        if (!is_dir($absolute)) {
            return 0;
        }
        $total = 0;
        $besides = Part::besides();
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($absolute, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            // A finished download on its way to its name is counted with the parts.
            if ($file->isFile() && !$file->isLink() && !isset($besides[$file->getFilename()])) {
                $total += $file->getSize();
            }
        }

        return $total;
    }

    private function emit(string $message, string $level = 'info', array $context = []): void
    {
        if ($this->report !== null) {
            ($this->report)(Run::UPLOADING, $this->run->percent(), mb_substr($message, 0, 255), $level, $context + ['run_uuid' => (string) $this->run->uuid]);
        }
    }
}
