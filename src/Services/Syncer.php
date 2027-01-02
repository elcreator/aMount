<?php

namespace Elcreator\aMount\Services;

use Closure;
use Elcreator\aMount\Computer\ComputerFilesystem;
use Elcreator\aMount\Drivers\Drivers;
use Elcreator\aMount\Models\FileEntry;
use Elcreator\aMount\Models\Mount;
use Elcreator\aMount\Models\Rule;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Support\Config;
use Elcreator\aMount\Support\Disk;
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
 * Carries out one run of a rule: scan the folder, upload what is new or changed,
 * verify, and — for `move` rules — remove the local copy.
 *
 * Three promises hold everywhere in here:
 *
 *  - **Visibility is asked again.** The rule's owner is re-read from the
 *    database at the start of every slice and every file is checked against
 *    {@see Scope} again right before it is opened. A rule that was allowed when
 *    it was saved never gets more than its owner can see *now*.
 *  - **A step can run twice.** A worker may die anywhere. Uploads go to the
 *    final key (overwriting is idempotent), and a local file is deleted only
 *    after the remote size matches AND the local file is unchanged since it was
 *    read.
 *  - **A cancel wins.** Every write goes through {@see Runs::advance()}, which
 *    refuses once the run is no longer active, and the progress filter aborts
 *    the copy in flight.
 *
 * Downloads (`direction=down`) are handed to {@see Transfer}.
 */
final class Syncer
{
    /** How many left-out files a run names one by one; the rest are only counted. */
    private const NOT_TRANSFERRED_LISTED = 100;

    /** Seconds between heartbeat/progress writes while a file streams. Lowered by tests. */
    public float $heartbeatEvery = 2.0;

    private ?Closure $report;

    /** When a file from or to a computer is put down unfinished (see {@see work()}). */
    private ?float $handOver = null;

    /** @param callable(string, int, string, string, array): void|null $report step, percent, message, level, context */
    public function __construct(private Run $run, ?callable $report = null)
    {
        $this->report = $report === null ? null : Closure::fromCallable($report);
    }

    /**
     * Work for at most about $budgetSeconds, never abandoning a file mid-upload
     * on purpose, and always finishing at least one file per call so a tiny
     * budget cannot starve a run.
     *
     * @param float|null $mostSeconds a queue that kills its tasks: after this long even a file is left
     *        unfinished, when what is there of it is kept (a computer's) and the next slice goes on with it
     * @return bool true = the run reached a final state; false = more to do: queue a successor,
     *              unless the run is `waiting` for a computer - then the scheduler does it later
     */
    public function work(?float $budgetSeconds = null, ?float $mostSeconds = null): bool
    {
        $this->handOver = $mostSeconds === null ? null : microtime(true) + $mostSeconds;
        $this->run->refresh();

        if ($this->run->isFinished()) {
            return true;
        }

        $deadline = $budgetSeconds === null ? null : microtime(true) + max(0.0, $budgetSeconds);

        try {
            if ($this->run->direction === 'size') {
                return $this->measure();
            }

            $context = $this->context();

            if ($this->run->isDownload()) {
                return $this->ended($context['mount'], (new Transfer(
                    $this->run,
                    $context['rule'],
                    $context['mount'],
                    $context['principal'],
                    $context['scope'],
                    $context['fs'],
                    $this->report,
                    $this->heartbeatEvery,
                    fn (): array => $this->contextAgain(),
                    $this->handOver
                ))->work($deadline));
            }

            if ($this->run->status !== Run::UPLOADING) {
                if (!$this->scan($context)) {
                    return true;
                }
            }

            return $this->ended($context['mount'], $this->upload($context, $deadline));
        } catch (SliceOver) {
            return Runs::stopped($this->run);
        } catch (ComputerAway $e) {
            $message = 'Waiting for the computer: ' . $e->getMessage();

            // The worker is free meanwhile. Nothing failed, so nothing is counted or logged.
            $payload = (array) $this->run->payload_json;
            $payload['retry']['base'] = $e->base;

            if (!Runs::advance($this->run, ['status' => Run::WAITING, 'payload_json' => $payload,
                'bytes_done' => $e->base + (int) ($payload['retry']['offset'] ?? 0), // what is safely there, however short the last try was
                'message' => mb_substr($message, 0, 500), 'heartbeat_at' => now()])) {
                return true;
            }

            $this->emit($message, 'warning');

            return false;
        } catch (Throwable $e) {
            if (Runs::stopped($this->run)) {
                return true;
            }

            $this->fail(Reason::of($e));

            return true;
        }
    }

    /** A run that moved files has shown that the computer is there: others may wait for the same one. */
    private function ended(Mount $mount, bool $final): bool
    {
        if ($final && $this->run->refresh()->status === Run::DONE && $this->run->files_done > 0) {
            (new Runs())->computerAnswered($mount);
        }

        return $final;
    }

    /**
     * The remote folder a rule writes into.
     *
     * Mount root, then — on a site mount, for a manager who cannot administer —
     * the jail `u<id>/` that keeps one manager out of another's files, then the
     * rule's own prefix. The jail sits *before* the rule prefix so no prefix can
     * climb out of it.
     *
     * @throws RuntimeException when a stored prefix is not a clean path
     */
    public static function remotePrefix(Rule $rule, Mount $mount, Principal $principal): string
    {
        $parts = [];

        foreach ([(string) $mount->option('root', ''), $mount->owner_id === null && !$principal->mayManage() ? 'u' . $principal->id : '', (string) $rule->remote_prefix] as $part) {
            $clean = Paths::clean($part);

            if ($clean === null) {
                throw new RuntimeException('The remote folder "' . $part . '" is not a valid path.');
            }

            if ($clean !== '') {
                $parts[] = $clean;
            }
        }

        return implode('/', $parts);
    }

    // ------------------------------------------------------------------
    // Context
    // ------------------------------------------------------------------

    /** @return array{rule: Rule, mount: Mount, principal: Principal, scope: Scope, fs: Filesystem} */
    private function context(): array
    {
        $rule = Rule::query()->find($this->run->rule_id);

        if ($rule === null) {
            throw new RuntimeException('The rule of this run no longer exists.');
        }

        if (!$this->run->isDownload() && !$rule->enabled) {
            throw new RuntimeException('The rule is disabled.');
        }

        $mount = Mount::query()->find($rule->mount_id);

        if ($mount === null) {
            throw new RuntimeException('The mount of this rule no longer exists.');
        }

        // Uploads run as the rule's owner; a download runs as the person who asked.
        $userId = $this->run->isDownload() && (int) $this->run->started_by > 0 ? (int) $this->run->started_by : (int) $rule->owner_id;
        $principal = Principal::forUser($userId);

        if (!$principal->active) {
            throw new RuntimeException('The account behind this run is blocked or no longer exists.');
        }

        if (!$principal->mayUse()) {
            throw new RuntimeException('The account behind this run no longer has permission to use aMount.');
        }

        if ($this->run->isDownload() && (int) $rule->owner_id !== $userId && !$principal->mayManage()) {
            throw new RuntimeException('The account behind this run no longer has access to these files.');
        }

        if (!Runs::mountUsable($mount, $principal)) {
            throw new RuntimeException('The account behind this run may no longer use this mount.');
        }

        $fs = $mount->filesystem();

        // A run that began with a computer is held to it, whatever its rule points to now.
        if ($fs instanceof ComputerFilesystem || isset($this->run->payload_json['place'])) {
            $this->keepPlace($rule, $mount, $principal);
        }

        return [
            'rule' => $rule,
            'mount' => $mount,
            'principal' => $principal,
            'scope' => Scope::for($principal),
            'fs' => $fs,
        ];
    }

    /**
     * A run with a computer may wait for days between two tries, and its files' places were worked
     * out at its start: when the mount or the rule leads elsewhere since, it must not go on - it
     * would write to, or delete from, a place nobody chose for these files.
     */
    private function keepPlace(Rule $rule, Mount $mount, Principal $principal): void
    {
        $place = $mount->storeMark($this->run->uuid . ($this->run->isDownload() ? '' : '|' . $rule->local_path . '|' . self::remotePrefix($rule, $mount, $principal)));
        $payload = is_array($this->run->payload_json) ? $this->run->payload_json : [];

        if (!isset($payload['place'])) {
            Runs::advance($this->run, ['payload_json' => ['place' => $place] + $payload]);
        } elseif (!hash_equals((string) $payload['place'], $place)) {
            throw new RuntimeException('The mount or a folder of the rule was changed after this run had started. Start it again.');
        }
    }

    /** @throws AccessLost */
    private function contextAgain(): array
    {
        try {
            return $this->context();
        } catch (Throwable $e) {
            throw new AccessLost($e->getMessage(), 0, $e);
        }
    }

    // ------------------------------------------------------------------
    // Measuring
    // ------------------------------------------------------------------

    /**
     * Count what a mount, a rule's remote folder or a rule's local folder holds.
     *
     * Read-only. Not sliced: a count has no state worth resuming, and the
     * budget is ignored. Progress is persisted as it goes (a snapshot in the
     * run's payload plus the counters), so the page shows live numbers; the
     * final figures are also written to the mount or rule for instant display.
     */
    private function measure(): bool
    {
        $payload = is_array($this->run->payload_json) ? $this->run->payload_json : [];
        $target = (string) ($payload['target'] ?? 'mount');
        $sub = (string) (Paths::clean((string) ($payload['path'] ?? '')) ?? '');

        if (!Runs::advance($this->run, ['status' => Run::SCANNING, 'started_at' => $this->run->started_at ?? now(), 'heartbeat_at' => now(), 'message' => null])) {
            return true;
        }

        $principal = Principal::forUser((int) $this->run->started_by);

        if (!$principal->active || !$principal->mayUse()) {
            throw new RuntimeException('The account behind this measurement may no longer use aMount.');
        }

        $mount = Mount::query()->where('uuid', (string) ($payload['mount'] ?? ''))->first();
        $rule = empty($payload['rule']) ? null : Rule::query()->where('uuid', (string) $payload['rule'])->first();

        if ($mount === null || ($target !== 'mount' && $rule === null)) {
            throw new RuntimeException('The mount or rule to measure no longer exists.');
        }

        if (!Runs::mountUsable($mount, $principal)) {
            throw new RuntimeException('The account behind this measurement may not use this mount.');
        }

        if ($rule !== null && (int) $rule->owner_id !== $principal->id && !$principal->mayManage()) {
            throw new RuntimeException('The account behind this measurement has no access to this rule.');
        }

        if ($target === 'mount' && !$mount->isPersonal() && !$principal->mayManage()) {
            throw new RuntimeException('Only an administrator can measure a whole site mount.');
        }

        $rows = [];
        $files = 0;
        $bytes = 0;
        $lastBeat = microtime(true);

        $count = function (string $label, int $size, string $current) use (&$rows, &$files, &$bytes, &$lastBeat, &$payload): bool {
            $files++;
            $bytes += $size;
            $rows[$label] ??= ['label' => $label, 'bytes' => 0, 'files' => 0, 'partial' => true];
            $rows[$label]['bytes'] += $size;
            $rows[$label]['files']++;

            if ($files % 500 !== 0 && microtime(true) - $lastBeat < $this->heartbeatEvery) {
                return true;
            }

            $lastBeat = microtime(true);
            $payload['usage'] = ['bytes' => $bytes, 'files' => $files, 'partial' => true, 'rows' => array_values($rows)];
            $this->emit('Measuring: ' . $files . ' file(s)', 'info', ['files' => $files, 'bytes' => $bytes]);

            return Runs::advance($this->run, [
                'files_done' => $files,
                'bytes_done' => $bytes,
                'current_file' => mb_substr($current, 0, 1000),
                'payload_json' => $payload,
                'heartbeat_at' => now(),
            ]);
        };

        if ($target === 'local') {
            $scope = Scope::for($principal);
            $folder = (string) Paths::clean($rule->local_path);
            $absolute = Paths::absolute($sub === '' ? $folder : $folder . '/' . $sub);

            if (is_file($absolute)) {
                $items = $scope->allowsFile($absolute) ? [['path' => $absolute, 'size' => (int) filesize($absolute)]] : [];
            } elseif (is_dir($absolute) && ($reason = $scope->denyDirectory($absolute)) === null) {
                $items = $scope->files($absolute, true);
            } else {
                throw new RuntimeException('The folder "' . $folder . '" is not visible to you.');
            }

            foreach ($items as $item) {
                $below = ltrim(substr((string) Paths::relative($item['path']), strlen($folder)), '/');
                $label = str_contains($below, '/') ? explode('/', $below, 2)[0] : '/';

                if (!$count($label, (int) $item['size'], (string) Paths::relative($item['path']))) {
                    return true;
                }
            }
        } else {
            $prefix = $target === 'rule'
                ? static::remotePrefix($rule, $mount, Principal::forUser((int) $rule->owner_id))
                : Paths::remote((string) Paths::clean((string) $mount->option('root', '')), '');
            $prefix = Paths::remote($prefix, $sub);
            $fs = $mount->filesystem();

            foreach (RemoteTree::walk($mount, $fs, $prefix, true) as $item) {
                if ($item['dir']) {
                    continue;
                }

                $label = str_contains($item['rel'], '/') ? explode('/', $item['rel'], 2)[0] : '/';

                if (!$count($label, (int) $item['size'], $item['path'])) {
                    return true;
                }
            }
        }

        foreach ($rows as &$row) {
            $row['partial'] = false;
        }
        unset($row);

        uasort($rows, static fn ($a, $b) => $b['bytes'] <=> $a['bytes']);

        $usage = ['bytes' => $bytes, 'files' => $files, 'measured_at' => now()->toIso8601String(), 'rows' => array_values($rows)];
        $payload['usage'] = $usage;

        // The whole mount, or a rule's whole remote folder, is what the cached
        // figure on the row stands for; a sub-folder or the local count is not.
        if ($sub === '' && $target !== 'local') {
            $model = $target === 'rule' ? $rule : $mount;
            $model::query()->whereKey($model->getKey())->update(['usage_json' => json_encode($usage)]);
        }

        // Where "Test connection" only reads too, a mount just read must not go on saying "Not
        // tested" or show an old error. Elsewhere the test also writes, which reading does not prove.
        if ($target === 'mount' && $mount->status !== Mount::STATUS_OK && Drivers::get($mount->driver)->testsByReading($mount->credentials())) {
            if ($files > 0) {
                // Not when somebody gave it other settings or tested it meanwhile: that is newer than this count.
                Mount::query()->whereKey($mount->getKey())->where('config_enc', $mount->config_enc)
                    ->where('last_checked_at', $mount->getRawOriginal('last_checked_at'))->update(['status' => Mount::STATUS_OK, 'last_error' => null, 'last_checked_at' => now()]);
            } else {
                // An empty folder and one that was never shared list alike; the test tells them apart.
                (new Mounts(Actor::for($principal->id)))->test($mount->refresh());
            }
        }

        $message = 'Measured ' . $files . ' file(s), ' . Paths::bytes($bytes) . '.';

        Runs::advance($this->run, [
            'status' => Run::DONE,
            'files_total' => $files,
            'files_done' => $files,
            'bytes_total' => $bytes,
            'bytes_done' => $bytes,
            'payload_json' => $payload,
            'message' => $message,
            'current_file' => null,
            'finished_at' => now(),
        ]);
        $this->emit($message);

        if ($target !== 'local') {
            (new Runs())->computerAnswered($mount);
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Scan
    // ------------------------------------------------------------------

    /**
     * Walk the rule folder once and bring the index up to date.
     *
     * @return bool false when the run was cancelled meanwhile
     */
    private function scan(array $c): bool
    {
        /** @var Rule $rule */
        $rule = $c['rule'];
        /** @var Scope $scope */
        $scope = $c['scope'];

        if (!Runs::advance($this->run, [
            'status' => Run::SCANNING,
            'started_at' => $this->run->started_at ?? now(),
            'heartbeat_at' => now(),
            'message' => null,
        ])) {
            return false;
        }

        $folder = Paths::clean($rule->local_path);

        if ($folder === null) {
            throw new RuntimeException('The rule folder is not a valid path.');
        }

        $absolute = Paths::absolute($folder);
        $single = is_file($absolute);
        $left = [];
        $leftCount = 0;

        if ($single) {
            $reason = $scope->denyFile($absolute) ?? $scope->denyDirectory(dirname($absolute));
            $files = $reason === null ? [['path' => $absolute, 'size' => (int) filesize($absolute), 'mtime' => (int) filemtime($absolute)]] : [];
        } else {
            $reason = is_dir($absolute) ? $scope->denyDirectory($absolute) : 'missing';
            $files = $reason === null ? $scope->files($absolute, (bool) $rule->recursive, function (string $path, bool $isFolder) use (&$left, &$leftCount, $rule, $folder): void {
                $below = ltrim(substr($path, strlen(Paths::absolute($folder))), '/');

                // A folder may hold files the include patterns name, so only exclusions apply to it.
                if (!Paths::matches($below, $isFolder ? [] : $rule->includes(), $rule->excludes())) {
                    return;
                }

                if (++$leftCount <= self::NOT_TRANSFERRED_LISTED) {
                    $left[] = ['path' => ($folder === '' ? '' : $folder . '/') . $below . ($isFolder ? '/' : ''),
                        'reason' => 'A Windows device name (CON, NUL, COM1...) is never transferred' . ($isFolder ? ', nor is anything in such a folder.' : '.')];
                }
            }) : [];
        }

        if ($reason !== null) {
            throw new RuntimeException(
                $reason === 'missing'
                    ? 'The folder "' . $folder . '" does not exist.'
                    : 'The folder "' . $folder . '" is not visible to the rule owner (' . $reason . ').'
            );
        }

        $prefix = static::remotePrefix($rule, $c['mount'], $c['principal']);
        $include = $rule->includes();
        $exclude = $rule->excludes();
        $now = time();
        $lastBeat = microtime(true);

        foreach ($files as $file) {
            $site = Paths::relative($file['path']);

            if ($site === null || str_ends_with($site, '.amount-part')) {
                continue;
            }

            $below = $single ? basename($site) : ltrim(substr($site, strlen($folder)), '/');

            if (!Paths::matches($below, $include, $exclude)) {
                continue;
            }

            if ($now - $file['mtime'] < (int) $rule->min_age) {
                continue;
            }

            if ($file['size'] < (int) $rule->min_size || ((int) $rule->max_size > 0 && $file['size'] > (int) $rule->max_size)) {
                continue;
            }

            $this->index($rule, $site, Paths::remote($prefix, $below), $file['size'], $file['mtime']);

            if (microtime(true) - $lastBeat >= $this->heartbeatEvery) {
                $lastBeat = microtime(true);

                if (!Runs::advance($this->run, ['heartbeat_at' => now()])) {
                    return false;
                }
            }
        }

        if ($rule->mirror_deletes) {
            $this->mirrorDeletes($rule, $scope, $c['fs']);
        }

        if ((int) $rule->retention_days > 0) {
            $this->expireOld($rule, $c['fs']);
        }

        $todo = $this->candidates($rule);
        $payload = is_array($this->run->payload_json) ? $this->run->payload_json : [];

        if ($leftCount > 0) {
            $payload['not_transferred'] = ['count' => $leftCount, 'files' => $left];
        } else {
            unset($payload['not_transferred']);
        }

        return Runs::advance($this->run, [
            'status' => Run::UPLOADING,
            'payload_json' => $payload === [] ? null : $payload,
            'files_total' => $todo->count(),
            'bytes_total' => (int) $todo->sum('size'),
            'files_done' => 0,
            'files_failed' => 0,
            'bytes_done' => 0,
            'heartbeat_at' => now(),
        ]);
    }

    /** Insert or refresh one index row from what the scan saw. */
    private function index(Rule $rule, string $site, string $remote, int $size, int $mtime): void
    {
        $hash = Paths::hash($site);
        $entry = FileEntry::query()->where('rule_id', $rule->getKey())->where('path_hash', $hash)->first();

        if ($entry === null) {
            FileEntry::query()->create([
                'rule_id' => $rule->getKey(),
                'mount_id' => $rule->mount_id,
                'path_hash' => $hash,
                'local_path' => $site,
                'remote_path' => $remote,
                'size' => $size,
                'mtime' => $mtime,
                'visibility' => $rule->visibility,
                'status' => FileEntry::PENDING,
                'attempts' => 0,
                'seen_at' => now(),
            ]);

            return;
        }

        $changed = (int) $entry->size !== $size || (int) $entry->mtime !== $mtime || $entry->remote_path !== $remote;

        if ($changed) {
            $entry->forceFill([
                'remote_path' => $remote,
                'size' => $size,
                'mtime' => $mtime,
                'visibility' => $rule->visibility,
                'status' => FileEntry::PENDING,
                'attempts' => 0,
                'error' => null,
                'local_removed' => false,
                'seen_at' => now(),
            ])->save();

            return;
        }

        // Unchanged. An uploaded file is just re-seen; a failed or expired one
        // is left alone (an expired copy must not be re-uploaded on every scan).
        if ($entry->status === FileEntry::UPLOADED) {
            $entry->forceFill(['seen_at' => now()])->save();
        }
    }

    /**
     * Follow local deletions to the store. A file counts as vanished only when
     * it is gone from the disk, not merely absent from this scan (it may have
     * been filtered out or become invisible), and only when its owner could
     * delete it.
     */
    private function mirrorDeletes(Rule $rule, Scope $scope, Filesystem $fs): void
    {
        FileEntry::query()->where('rule_id', $rule->getKey())->where('status', FileEntry::UPLOADED)
            ->where('local_removed', false)->orderBy('id')->get()
            ->each(function (FileEntry $entry) use ($scope, $fs) {
                $absolute = Paths::absolute($entry->local_path);

                if (file_exists($absolute) || is_link($absolute) || !$scope->canModify($absolute)) {
                    return;
                }

                $this->expire($entry, $fs);
            });
    }

    /** Delete store copies older than the rule's retention. */
    private function expireOld(Rule $rule, Filesystem $fs): void
    {
        FileEntry::query()->where('rule_id', $rule->getKey())->where('status', FileEntry::UPLOADED)
            ->where('uploaded_at', '<', now()->subDays((int) $rule->retention_days))
            ->orderBy('id')->get()
            ->each(fn (FileEntry $entry) => $this->expire($entry, $fs));
    }

    /** A store only holds what was sent; in a computer's folder a person works on the files too. */
    private function editedOnComputer(FileEntry $entry, Filesystem $fs): bool
    {
        return $entry->mount?->driver === 'ai-computer' && $fs->fileExists($entry->remote_path)
            && ($fs->fileSize($entry->remote_path) !== (int) $entry->size
                || abs($fs->lastModified($entry->remote_path) - (int) $entry->mtime) > 2); // FAT keeps even seconds
    }

    private function expire(FileEntry $entry, Filesystem $fs): void
    {
        try {
            if ($this->editedOnComputer($entry, $fs)) {
                $entry->forceFill(['error' => 'The file was changed on the computer after it was sent; it was not deleted there.'])->save();

                return;
            }

            $fs->delete($entry->remote_path);
        } catch (Throwable $e) {
            $entry->forceFill(['error' => mb_substr('Could not delete the remote copy: ' . $e->getMessage(), 0, 500)])->save();

            return;
        }

        $entry->forceFill(['status' => FileEntry::EXPIRED, 'error' => null])->save();
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------

    private function upload(array $c, ?float $deadline): bool
    {
        /** @var Rule $rule */
        $rule = $c['rule'];
        $cursor = 0;
        $processed = 0;

        // A worker killed in the middle of a file left that file's progress in the count, and the
        // file is counted again: start from what is really behind this run.
        $behind = max(0, (int) $this->run->bytes_total - (int) $this->candidates($rule)->sum('size'));

        if ($behind !== (int) $this->run->bytes_done && !Runs::advance($this->run, ['bytes_done' => $behind])) {
            return true;
        }

        while (true) {
            if (Runs::stopped($this->run)) {
                return true;
            }

            if ($processed > 0 && $deadline !== null && microtime(true) >= $deadline) {
                return false;
            }

            $entry = $this->candidateQuery($rule)->where('id', '>', $cursor)->orderBy('id')->first();

            if ($entry === null) {
                break;
            }

            $cursor = (int) $entry->getKey();
            $processed++;

            if ($this->uploadOne($c, $entry) === 'cancelled') {
                return true;
            }
        }

        $this->finish($rule);

        return true;
    }

    private function candidateQuery(Rule $rule)
    {
        $max = max(1, (int) Config::limit('max_attempts', 5));

        return FileEntry::query()->where('rule_id', $rule->getKey())->where(function ($query) use ($max) {
            $query->whereIn('status', [FileEntry::PENDING, FileEntry::UPLOADING])
                ->orWhere(function ($failed) use ($max) {
                    $failed->where('status', FileEntry::FAILED)->where('attempts', '<', $max);
                });
        });
    }

    private function candidates(Rule $rule)
    {
        return $this->candidateQuery($rule)->get(['id', 'size']);
    }

    /** @return string ok | failed | skipped | cancelled */
    private function uploadOne(array $c, FileEntry $entry): string
    {
        /** @var Rule $rule */
        $rule = $c['rule'];
        /** @var Mount $mount */
        $mount = $c['mount'];
        /** @var Scope $scope */
        $scope = $c['scope'];
        /** @var Filesystem $fs */
        $fs = $c['fs'];

        $absolute = Paths::absolute($entry->local_path);
        $size = (int) $entry->size;
        $baseBytes = (int) $this->run->bytes_done;

        clearstatcache(true, $absolute);

        // Asked again, per file, as the owner stands now: the cheapest defence
        // against a restriction added between the scan and this moment.
        $reason = $scope->denyFile($absolute) ?? $scope->denyDirectory(dirname($absolute));

        if ($reason !== null) {
            return $this->giveUp($entry, 'No longer visible to the rule owner (' . $reason . ').', $baseBytes + $size);
        }

        if (!is_file($absolute)) {
            return $this->giveUp($entry, 'The file no longer exists.', $baseBytes + $size);
        }

        // Not worth retrying: the web server's account has no read permission on it.
        if (!Disk::readable($absolute)) {
            return $this->giveUp($entry, 'The web server cannot read this file (no read permission).', $baseBytes + $size);
        }

        $size = (int) filesize($absolute);
        $mtime = (int) filemtime($absolute);

        // Still being written since the scan: leave it for the next run.
        if (($size !== (int) $entry->size || $mtime !== (int) $entry->mtime) && time() - $mtime < (int) $rule->min_age) {
            $entry->forceFill(['size' => $size, 'mtime' => $mtime])->save();

            return 'skipped';
        }

        $entry->forceFill(['status' => FileEntry::UPLOADING, 'size' => $size, 'mtime' => $mtime, 'visibility' => $rule->visibility])->save();

        if ($fs instanceof ComputerFilesystem) {
            try {
                $c = $this->sendToComputer($c, $entry, $absolute, $baseBytes, $size, $mtime);
            } catch (ComputerAway $e) {
                $e->base = $baseBytes;

                throw $e;
            } catch (SliceOver $e) {
                throw $e;
            } catch (AccessLost $e) {
                $entry->forceFill(['status' => FileEntry::PENDING])->save();

                throw $e;
            } catch (Throwable $e) {
                return $this->uploadFailed($e, $entry, $mount, $baseBytes + $size);
            }

            return $this->uploaded($c, $entry, $absolute, $size, $mtime, $baseBytes);
        }

        $stream = @fopen($absolute, 'rb');

        if (!is_resource($stream)) {
            return $this->failEntry($entry, 'The file cannot be read.', $baseBytes + $size);
        }

        $read = 0;
        $lastBeat = microtime(true);

        ProgressStream::attach($stream, function (int $chunk) use (&$read, &$lastBeat, $baseBytes, $entry): bool {
            $read += $chunk;

            if (microtime(true) - $lastBeat < $this->heartbeatEvery) {
                return true;
            }

            $lastBeat = microtime(true);

            return $this->heartbeat($entry->local_path, $baseBytes + $read);
        });

        try {
            $driver = Drivers::get($mount->driver);
            // The file's own size and date travel with it (a computer decides a conflict by
            // "newer"), and so does what the rule allows when the name is taken.
            $fs->writeStream($entry->remote_path, $stream, $driver->writeConfig($mount->options(), (string) $rule->visibility)
                + ['amount_size' => $size, 'amount_mtime' => $mtime, 'amount_on_conflict' => (string) ($rule->on_conflict ?: 'skip')]);

            $remoteSize = (int) $fs->fileSize($entry->remote_path);

            if ($remoteSize !== $size) {
                throw new RuntimeException('Size mismatch after upload: sent ' . $size . ' bytes, the store reports ' . $remoteSize . '.');
            }
        } catch (Throwable $e) {
            if (is_resource($stream)) {
                fclose($stream);
            }

            // A half-written object is worse than none: it has the right name. Not on a store
            // that writes atomically: there the name may hold somebody's newer file that the
            // store just refused to replace.
            if (!Drivers::get($mount->driver)->writesAtomically()) {
                try {
                    $fs->delete($entry->remote_path);
                } catch (Throwable $ignored) {
                }
            }

            return $this->uploadFailed($e, $entry, $mount, $baseBytes + $size);
        }

        if (is_resource($stream)) {
            fclose($stream);
        }

        return $this->uploaded($c, $entry, $absolute, $size, $mtime, $baseBytes);
    }

    /**
     * To a computer: goes on where an interrupted upload stopped, and asks everything again at every try.
     *
     * @return array the context of the last try
     */
    private function sendToComputer(array $c, FileEntry $entry, string $absolute, int $baseBytes, int &$size, int &$mtime): array
    {
        $lastBeat = microtime(true);

        (new ComputerTransfer($this->run, $this->handOver))->send($entry->remote_path,
            function (bool $again) use (&$c, $entry, $absolute, &$size, &$mtime): array {
                if (!$again) {
                    return [$c['fs'], $absolute, (string) ($c['rule']->on_conflict ?: 'skip')];
                }

                $c = $this->contextAgain();
                clearstatcache(true, $absolute);
                $reason = $c['scope']->denyFile($absolute) ?? $c['scope']->denyDirectory(dirname($absolute));

                if ($reason !== null || !$c['fs'] instanceof ComputerFilesystem) {
                    throw new RuntimeException('No longer visible to the rule owner (' . $reason . ').');
                }

                if (!is_file($absolute) || !Disk::readable($absolute)) {
                    throw new RuntimeException('The file no longer exists.');
                }

                $size = (int) filesize($absolute);
                $mtime = (int) filemtime($absolute);
                $entry->forceFill(['size' => $size, 'mtime' => $mtime])->save();

                return [$c['fs'], $absolute, (string) ($c['rule']->on_conflict ?: 'skip')];
            },
            function (int $sent) use (&$lastBeat, $baseBytes, $entry): bool {
                if (microtime(true) - $lastBeat < $this->heartbeatEvery) {
                    return true;
                }

                $lastBeat = microtime(true);

                return $this->heartbeat($entry->local_path, $baseBytes + $sent);
            });

        return $c;
    }

    /** @return string failed | cancelled */
    private function uploadFailed(Throwable $e, FileEntry $entry, Mount $mount, int $bytes): string
    {
        if ($e instanceof TransferAborted || Runs::stopped($this->run)) {
            $entry->forceFill(['status' => FileEntry::PENDING])->save();

            return 'cancelled';
        }

        return $this->failEntry($entry, Mounts::redact(Reason::of($e), $mount), $bytes);
    }

    private function uploaded(array $c, FileEntry $entry, string $absolute, int $size, int $mtime, int $baseBytes): string
    {
        /** @var Rule $rule */
        $rule = $c['rule'];
        $scope = $c['scope'];

        clearstatcache(true, $absolute);
        $unchanged = is_file($absolute) && (int) filesize($absolute) === $size && (int) filemtime($absolute) === $mtime;
        $removed = false;

        // Removing server code or configuration (a .htaccess) changes what the server does, so a
        // run asked for without the code permission copies it and leaves it in place.
        $keepCode = ($this->run->payload_json['allow_code'] ?? true) === false && Transfer::isExecutableName(basename($absolute));

        if ($rule->isMove() && $unchanged && !$keepCode && $scope->canModify($absolute)) {
            $removed = @unlink($absolute);
        }

        $entry->forceFill([
            'status' => FileEntry::UPLOADED,
            'attempts' => 0,
            'error' => null,
            'local_removed' => $removed,
            'uploaded_at' => now(),
            'seen_at' => now(),
        ])->save();

        $this->advanceCounters(['files_done' => (int) $this->run->files_done + 1], $baseBytes + $size, $entry->local_path, 'Uploaded ' . basename($entry->local_path)
            . ($rule->isMove() && $keepCode ? ' (kept on the site: this call may not remove code)' : ''));

        return 'ok';
    }

    /** A file that will never be retried until it changes: invisible or gone. */
    private function giveUp(FileEntry $entry, string $message, int $bytes): string
    {
        $entry->forceFill([
            'status' => FileEntry::FAILED,
            'attempts' => max(1, (int) Config::limit('max_attempts', 5)),
            'error' => $message,
        ])->save();

        $this->advanceCounters(['files_failed' => (int) $this->run->files_failed + 1], $bytes, $entry->local_path, $message, 'warning');

        return 'failed';
    }

    private function failEntry(FileEntry $entry, string $message, int $bytes): string
    {
        $entry->forceFill([
            'status' => FileEntry::FAILED,
            'attempts' => (int) $entry->attempts + 1,
            'error' => mb_substr($message, 0, 500),
        ])->save();

        $this->advanceCounters(['files_failed' => (int) $this->run->files_failed + 1], $bytes, $entry->local_path, $message, 'warning');

        return 'failed';
    }

    private function advanceCounters(array $counters, int $bytesDone, string $file, string $message, string $level = 'info'): void
    {
        Runs::advance($this->run, $counters + ['bytes_done' => $bytesDone, 'current_file' => mb_substr($file, 0, 1000), 'heartbeat_at' => now()]);
        $this->emit($message, $level, ['file' => $file]);
    }

    /**
     * Progress tick while a file streams: tell the reporter, renew the
     * heartbeat, and learn whether the run was cancelled.
     */
    private function heartbeat(string $file, int $bytesDone): bool
    {
        $this->emit('Uploading ' . basename($file), 'info', ['file' => $file, 'bytes_done' => $bytesDone]);

        return Runs::advance($this->run, ['bytes_done' => $bytesDone, 'current_file' => mb_substr($file, 0, 1000), 'heartbeat_at' => now()]);
    }

    private function emit(string $message, string $level = 'info', array $context = []): void
    {
        if ($this->report === null) {
            return;
        }

        ($this->report)($this->run->status ?: Run::UPLOADING, $this->run->percent(), mb_substr($message, 0, 255), $level, $context + ['run_uuid' => (string) $this->run->uuid]);
    }

    // ------------------------------------------------------------------
    // End
    // ------------------------------------------------------------------

    private function finish(Rule $rule): void
    {
        $done = (int) $this->run->files_done;
        $failed = (int) $this->run->files_failed;

        if ($done === 0 && $failed === 0) {
            $message = 'Nothing to upload.';
        } else {
            // `bytes_done` is progress: it counts the failed files too.
            $bytes = (int) FileEntry::query()->where('rule_id', $rule->getKey())->where('status', FileEntry::UPLOADED)
                ->where('uploaded_at', '>=', $this->run->started_at)->sum('size');
            $message = 'Uploaded ' . $done . ' file(s), ' . Paths::bytes($bytes) . ($failed > 0 ? '; ' . $failed . ' failed.' : '.');
        }

        $status = $failed > 0 && $done === 0 ? Run::FAILED : Run::DONE;
        $payload = is_array($this->run->payload_json) ? $this->run->payload_json : [];

        if ($rule->isMove() && ($payload['allow_code'] ?? true) === false) {
            $kept = FileEntry::query()->where('rule_id', $rule->getKey())->where('status', FileEntry::UPLOADED)->where('local_removed', false)
                ->pluck('local_path')->filter(static fn ($path) => Transfer::isExecutableName(basename((string) $path)))->count();

            if ($kept > 0) {
                $message .= ' ' . $kept . ' server code or configuration file(s) were copied but kept on the site: this call may not remove code.';
            }
        }

        if (!empty($payload['not_transferred'])) {
            $left = $payload['not_transferred'];
            $names = array_column(array_slice((array) $left['files'], 0, 3), 'path');
            $message .= ' Not transferred (Windows device name): ' . (int) $left['count'] . ' - ' . implode(', ', $names)
                . ((int) $left['count'] > count($names) ? ', ...' : '') . '.';
        }

        if (Runs::advance($this->run, ['status' => $status, 'message' => $message, 'current_file' => null, 'finished_at' => now(), 'heartbeat_at' => now()])) {
            Runs::schedule($rule);
            EventLog::run($this->run);
        }

        $this->emit($message, $status === Run::DONE ? 'info' : 'error');
    }

    private function fail(string $message): void
    {
        $message = mb_substr($message, 0, 500);

        if (Runs::advance($this->run, ['status' => Run::FAILED, 'message' => $message, 'current_file' => null, 'finished_at' => now()])) {
            $rule = Rule::query()->find($this->run->rule_id);

            if ($rule !== null && !$this->run->isDownload()) {
                Runs::schedule($rule);
            }

            EventLog::run($this->run);
        }

        $this->emit($message, 'error');
    }
}
