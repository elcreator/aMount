<?php

namespace Elcreator\aMount\Computer;

use Elcreator\aMount\Support\Disk;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The part of a file from a computer that is here already, kept when the line breaks.
 *
 * It lies in the site's storage under a random name and not beside its target: there anyone could
 * fetch half a database dump by guessing its address. What it is a part of is written in
 * `amount_state`. It holds opened (plain) blocks only, because every session has keys of its own,
 * and only blocks that `fsync` put on the disk count. One process at a time holds the lock.
 */
final class Part
{
    public const TTL = 7 * 86400; // since it last grew
    /** The name of a finished file beside its target, before it takes its own. */
    public const BESIDE = '/^\.[a-f0-9]{32}\.amount-part$/';
    private const PREFIX = 'part_';
    private const SYNC_EVERY = 16; // blocks
    private const SUM = 'xxh128';

    /** Tests put storage and target "on different disks" with it. @var (callable(string, string): bool)|null */
    public static $link = null;

    /** @var resource */
    private $handle;

    private int $at = 0;

    private \HashContext $hash;

    /** Of the whole blocks written: a part the disk or a person damaged is not gone on with. */
    private string $sum = '';

    /** @param array<string, mixed> $record */
    private function __construct(private readonly string $key, private array $record, $handle)
    {
        $this->handle = $handle;
        $this->hash = hash_init(self::SUM);
    }

    public static function root(): string
    {
        $base = defined('EVO_STORAGE_PATH') ? rtrim((string) EVO_STORAGE_PATH, '/\\') : sys_get_temp_dir();

        return $base . '/amount-parts';
    }

    public static function key(int $mount, string $remote, string $directory): string
    {
        return self::PREFIX . sha1($mount . '|' . $remote . '|' . rtrim($directory, '/'));
    }

    /**
     * Take the part of this file, or start one.
     *
     * @param string $folder the site folder whose quota it counts toward
     * @throws ComputerException `part_busy` while another worker writes it
     */
    public static function open(string $key, int $mount, string $folder, string $run): self
    {
        $root = self::root();

        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new RuntimeException('This site cannot keep the parts of a transfer (storage is not writable).');
        }

        $record = self::record($key);

        $raw = DB::table('amount_state')->where('key', $key)->value('value');

        if ($record !== null) {
            $path = $root . '/' . $record['file'];
            $handle = is_file($path) && !is_link($path) ? @fopen($path, 'r+b') : false;

            if ($handle !== false) {
                if (!flock($handle, LOCK_EX | LOCK_NB)) {
                    fclose($handle);
                    throw new ComputerException('part_busy', 'Another worker is already fetching this file.');
                }

                clearstatcache(true, $path);
                $size = (int) fstat($handle)['size'];

                self::clearBeside($record);
                unset($record['beside']);
                $part = new self($key, ['folder' => $folder, 'run' => $run] + $record, $handle);

                if ($record['touched'] >= time() - self::TTL && $size >= $record['offset'] && is_file($path) && $part->reopen()) {
                    $part->save();

                    return $part;
                }

                self::remove($path, $handle);
            }
        }

        $record = ['file' => bin2hex(random_bytes(16)) . '.part', 'mount' => $mount, 'folder' => $folder, 'run' => $run,
            'rev' => null, 'size' => 0, 'offset' => 0, 'sum' => '', 'touched' => time()];
        $path = $root . '/' . $record['file'];
        $umask = umask(0177);
        $handle = @fopen($path, 'x+b');
        umask($umask);

        if ($handle === false) {
            throw new RuntimeException('This site cannot keep the parts of a transfer (storage is not writable).');
        }

        flock($handle, LOCK_EX | LOCK_NB);

        // Only one of two workers that start at once gets the record.
        if ($raw !== null) {
            DB::table('amount_state')->where('key', $key)->where('value', $raw)->delete();
        }

        if (DB::table('amount_state')->insertOrIgnore(['key' => $key, 'value' => json_encode($record), 'updated_at' => date('Y-m-d H:i:s')]) === 0) {
            self::remove($path, $handle);
            throw new ComputerException('part_busy', 'Another worker is already fetching this file.');
        }

        return new self($key, $record, $handle);
    }

    /** The version it is a part of; null when it cannot be continued. */
    public function rev(): ?string
    {
        return $this->record['rev'];
    }

    public function offset(): int
    {
        return (int) $this->record['offset'];
    }

    public function length(): int
    {
        return $this->at;
    }

    /** The computer said what it sends: version, size, and from where. */
    public function begin(?string $rev, int $size, int $offset): void
    {
        if ($offset !== $this->at) {
            if ($offset !== 0) {
                throw new ComputerException('integrity', 'The computer goes on from another place than asked.');
            }

            $this->hash = hash_init(self::SUM);
            $this->sum = '';
            $this->rewindTo(0);
        }

        $this->record = ['rev' => $rev, 'size' => $size, 'offset' => $offset, 'sum' => $this->sum] + $this->record;
        $this->save();
    }

    /**
     * Go on after the last confirmed block - or before it when it was the file's last, because a
     * transfer always carries that one. False when these are not the bytes that were confirmed.
     */
    private function reopen(): bool
    {
        $offset = (int) $this->record['offset'];
        $from = min($offset, intdiv(max((int) $this->record['size'] - 1, 0), Seal::CHUNK) * Seal::CHUNK);
        rewind($this->handle);

        if ($from > 0) {
            if (hash_update_stream($this->hash, $this->handle, $from) !== $from) {
                return false;
            }

            $this->sum = hash_final(hash_copy($this->hash));
        }

        $all = hash_copy($this->hash);

        if ($offset > $from && hash_update_stream($all, $this->handle, $offset - $from) !== $offset - $from) {
            return false;
        }

        if ($offset > 0 && hash_final($all) !== (string) ($this->record['sum'] ?? '')) {
            return false;
        }

        $this->rewindTo($from);
        $this->record = ['offset' => $from, 'sum' => $this->sum] + $this->record;

        return true;
    }

    public function write(string $block): void
    {
        for ($done = 0, $length = strlen($block); $done < $length; $done += $n) {
            $n = @fwrite($this->handle, $done === 0 ? $block : substr($block, $done));

            if ($n === false || $n === 0) {
                throw new RuntimeException('The file could not be written to this site\'s storage (is the disk full?).');
            }
        }

        $this->at += $length;
        hash_update($this->hash, $block);

        if ($this->at % Seal::CHUNK === 0) {
            $this->sum = hash_final(hash_copy($this->hash));
        }

        if ($this->at - $this->record['offset'] >= self::SYNC_EVERY * Seal::CHUNK) {
            $this->confirm();
        }
    }

    private function confirm(): void
    {
        if (!fflush($this->handle) || !fsync($this->handle)) {
            throw new RuntimeException('The file could not be written to this site\'s storage (is the disk full?).');
        }

        $whole = intdiv($this->at, Seal::CHUNK) * Seal::CHUNK;

        if ($whole > $this->record['offset']) {
            $this->record = ['offset' => $whole, 'sum' => $this->sum, 'touched' => time()] + $this->record;
            $this->save();
        }
    }

    /** The line broke: keep what is safely here. */
    public function pause(): void
    {
        if ($this->record['rev'] === null) {
            $this->drop(); // no version to go on with

            return;
        }

        try {
            $this->confirm();
        } catch (RuntimeException) {
            // What was confirmed before still counts.
        }
        fclose($this->handle);
    }

    public function drop(): void
    {
        if (!is_resource($this->handle)) {
            return;
        }

        self::remove($this->path(), $this->handle);
        self::forget($this->key);
    }

    /**
     * Give the finished file its name. The part may be on another disk than the target, where a
     * rename would write the target bit by bit: so it first gets a name beside it - a second link,
     * else a copy - is measured, and only then replaces the target in one step.
     *
     * @param callable(): void $beat called now and then while copying
     * @param callable(): string $decide the name, decided anew in the same folder; throws when the
     *        file there is to be kept
     * @return string the name it got
     */
    public function moveTo(string $target, callable $beat, callable $decide): string
    {
        $this->confirm();
        $size = $this->at;
        $path = $this->path();
        // The folder may be a public one: nobody can guess this name, and no file of the site has it.
        $beside = dirname($target) . '/.' . bin2hex(random_bytes(16)) . '.amount-part';
        $this->record['beside'] = $beside; // written down, so that a killed worker leaves nothing for good
        $this->save();

        try {
            if (!self::link($path, $beside)) {
                $this->copyTo($beside, $beat);
            }

            clearstatcache(true, $beside);

            if ((int) @filesize($beside) !== $size) {
                throw new RuntimeException('Size mismatch after download: expected ' . $size . ' bytes, got ' . (int) @filesize($beside) . '.');
            }

            // Still 0600: the folder may be served, and this name is nobody's to read. Opened up once in place.
            for ($try = 0; $try < 3; $try++) {
                clearstatcache();
                $target = $decide();

                $free = !file_exists($target);

                // It is replaced only when that was decided with the file already there.
                if (!$free && $decide() !== $target) {
                    continue;
                }

                // A free name is taken by a second link, which never replaces a file that just appeared.
                if ($free && self::link($beside, $target)) {
                    @chmod($target, Disk::newFileMode()); // in one step: never wider than it is to be

                    return $target;
                }

                // A disk without second names: an empty file holds the name, if it is still free.
                if ($free) {
                    $hold = @fopen($target, 'xb');

                    if ($hold === false) {
                        continue;
                    }

                    fclose($hold);
                }

                if (@rename($beside, $target)) {
                    @chmod($target, Disk::newFileMode()); // in one step: never wider than it is to be

                    return $target;
                }

                $free && @unlink($target);
                break;
            }

            throw new RuntimeException('The downloaded file could not be moved into place.');
        } finally {
            is_file($beside) && @unlink($beside);
            $this->drop();
        }
    }

    private function copyTo(string $beside, callable $beat): void
    {
        $umask = umask(0177);
        $out = @fopen($beside, 'xb');
        umask($umask);

        if ($out === false) {
            throw new RuntimeException('The file cannot be written to "' . basename(dirname($beside)) . '".');
        }

        try {
            rewind($this->handle);

            while (!feof($this->handle)) {
                $piece = (string) fread($this->handle, Seal::CHUNK);

                if ($piece !== '' && @fwrite($out, $piece) !== strlen($piece)) {
                    throw new RuntimeException('The file cannot be written to "' . basename(dirname($beside)) . '" (is the disk full?).');
                }

                $beat();
            }

            if (!fflush($out) || !fsync($out)) {
                throw new RuntimeException('The file cannot be written to "' . basename(dirname($beside)) . '" (is the disk full?).');
            }
        } finally {
            fclose($out);
        }
    }

    private static function link(string $from, string $to): bool
    {
        return self::$link !== null ? (bool) (self::$link)($from, $to) : function_exists('link') && @link($from, $to);
    }

    /**
     * Room on the disk for the rest of the file, and for a second copy of it when the target is
     * on another disk. Abandoned parts give way first.
     *
     * @throws RuntimeException
     */
    public function needRoom(string $directory, int $size): void
    {
        $rest = $size - $this->at;
        $copy = $this->mustCopy($directory);
        $same = @stat(self::root())['dev'] === @stat($directory)['dev'];
        $need = $rest + ($copy && $same ? $size : 0); // "same": one disk, but it knows no second names
        $enough = static fn (): bool => ($free = Disk::free(self::root())) === null || $free >= $need;

        if (!$enough()) {
            self::makeRoom($need - (int) Disk::free(self::root()), $enough, $this->key);
        }

        $there = $copy && !$same ? Disk::free($directory) : null;

        if (!$enough() || ($there !== null && $there < $size)) {
            throw new RuntimeException('There is not enough free disk space on this server for the file.');
        }
    }

    private function mustCopy(string $directory): bool
    {
        $probe = self::root() . '/' . bin2hex(random_bytes(16)) . '.probe';
        $there = $directory . '/.' . bin2hex(random_bytes(8)) . '.amount-part';
        @touch($probe);
        $linked = self::link($probe, $there);
        @unlink($probe);
        $linked && @unlink($there);

        return !$linked;
    }

    private function path(): string
    {
        return self::root() . '/' . $this->record['file'];
    }

    private function rewindTo(int $offset): void
    {
        if (!ftruncate($this->handle, $offset) || fseek($this->handle, $offset) !== 0) {
            throw new RuntimeException('The part of the file kept here cannot be used.');
        }

        $this->at = $offset;
    }

    private function save(): void
    {
        DB::table('amount_state')->updateOrInsert(['key' => $this->key],
            ['value' => json_encode($this->record), 'updated_at' => date('Y-m-d H:i:s')]);
    }

    // ------------------------------------------------------------------ all of them

    private static function record(string $key): ?array
    {
        return self::decode(DB::table('amount_state')->where('key', $key)->value('value'));
    }

    private static function decode(mixed $value): ?array
    {
        $record = is_string($value) ? json_decode($value, true) : null;

        return is_array($record) && preg_match('/^[a-f0-9]{32}\.part$/', (string) ($record['file'] ?? '')) ? $record : null;
    }

    /** @return array<string, true> names of the finished files on their way, which count as parts and not as files */
    public static function besides(): array
    {
        return array_fill_keys(array_filter(array_map(static fn (array $r) => basename((string) ($r['beside'] ?? '')), self::all())), true);
    }

    /** What a worker killed between the copy and the rename left beside the target. */
    private static function clearBeside(array $record): void
    {
        $path = (string) ($record['beside'] ?? '');

        if (preg_match(self::BESIDE, basename($path)) && is_file($path) && !is_link($path)) {
            @unlink($path);
        }
    }

    private static function forget(string $key): void
    {
        DB::table('amount_state')->where('key', $key)->delete();
    }

    /** @return array<string, array<string, mixed>> by key, the one that waits longest first */
    private static function all(): array
    {
        $out = [];

        foreach (DB::table('amount_state')->where('key', 'like', self::PREFIX . '%')->get(['key', 'value']) as $row) {
            if (str_starts_with($row->key, self::PREFIX) && ($record = self::decode($row->value)) !== null) {
                $out[$row->key] = $record;
            }
        }

        uasort($out, static fn (array $a, array $b) => $a['touched'] <=> $b['touched']);

        return $out;
    }

    /** Windows removes no open file, elsewhere it goes before the lock does. @param resource $handle */
    private static function remove(string $path, $handle): void
    {
        $gone = @unlink($path);
        fclose($handle);
        $gone || @unlink($path);
    }

    /** Delete a part nobody is writing. */
    private static function discard(string $key, array $record): bool
    {
        $path = self::root() . '/' . $record['file'];
        $handle = is_file($path) ? @fopen($path, 'r+b') : false;

        if ($handle !== false) {
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);

                return false;
            }

            self::remove($path, $handle);
        } elseif (is_file($path)) {
            return false;
        }

        self::clearBeside($record);
        self::forget($key);

        return true;
    }

    private static function onDisk(array $record): int
    {
        clearstatcache(true, self::root() . '/' . $record['file']);

        return (int) @filesize(self::root() . '/' . $record['file']);
    }

    private static function busy(array $record): bool
    {
        $handle = @fopen(self::root() . '/' . $record['file'], 'r+b');
        $busy = $handle !== false && !flock($handle, LOCK_EX | LOCK_NB);
        $handle !== false && fclose($handle);

        return $busy;
    }

    /** Bytes the parts meant for a site folder take, but for one. */
    public static function bytes(string $folder, string $but = ''): int
    {
        // One being written holds the room it will take, or two at once could fill the same.
        return array_sum(array_map(static fn (array $r) => self::busy($r) ? max((int) $r['size'], self::onDisk($r)) : self::onDisk($r),
            array_filter(self::all(), static fn (array $r, string $key) => self::within($r['folder'], $folder) && $key !== $but, ARRAY_FILTER_USE_BOTH)));
    }

    /**
     * Remove abandoned parts, oldest first, until there is enough - but none when even all of
     * them would not do.
     *
     * @param callable(): bool $enough
     */
    public static function makeRoom(int $missing, callable $enough, string $but = '', ?string $folder = null): void
    {
        $list = array_filter(self::all(), static fn (array $r, string $key) => $key !== $but && ($folder === null || self::within($r['folder'], $folder)), ARRAY_FILTER_USE_BOTH);

        $list = array_filter($list, static fn (array $r) => !self::busy($r));

        if (array_sum(array_map(self::onDisk(...), $list)) < $missing) {
            return;
        }

        foreach ($list as $key => $record) {
            if ($enough()) {
                return;
            }

            self::discard($key, $record);
        }
    }

    private static function within(string $folder, string $quota): bool
    {
        return $folder === $quota || str_starts_with($folder, rtrim($quota, '/') . '/');
    }

    /** The run was cancelled or has given the file up. */
    public static function dropOfRun(string $run): void
    {
        foreach (self::all() as $key => $record) {
            if ($record['run'] === $run) {
                self::discard($key, $record);
            }
        }
    }

    public static function dropOfMount(int $mount): void
    {
        foreach (self::all() as $key => $record) {
            if ((int) $record['mount'] === $mount) {
                self::discard($key, $record);
            }
        }
    }

    /** Old parts, and files in their folder nothing is known about. */
    public static function sweep(): void
    {
        $all = self::all();

        foreach ($all as $key => $record) {
            if ($record['touched'] < time() - self::TTL) {
                self::discard($key, $record);
            }
        }

        $known = array_column($all, 'file');

        foreach (@scandir(self::root()) ?: [] as $name) {
            $path = self::root() . '/' . $name;

            if (preg_match('/^[a-f0-9]{32}\.(part|probe)$/', $name) && !in_array($name, $known, true) && (int) @filemtime($path) < time() - 86400) {
                @unlink($path);
            }
        }
    }
}
