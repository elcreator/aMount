<?php

namespace Elcreator\aMount\Queue;

use Carbon\Carbon;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Support\Config;
use Elcreator\aMount\Workers\SyncWorker;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Seiger\sTask\Models\sTaskModel;
use Seiger\sTask\Models\sWorker;
use Seiger\sTask\Services\TaskExecution;
use Seiger\sTask\Services\WorkerDiscovery;
use Seiger\sTask\Workers\BaseWorker;
use Throwable;

/**
 * sTask, when it is installed.
 *
 * Soft dependency: nothing here is touched unless sTask's classes exist, and
 * the worker class itself is file-guarded the same way. sTask has no cancel of
 * its own, so cancellation and progress live in `amount_runs`. A long run is
 * several tasks, see {@see slice()}.
 */
final class STaskQueue implements Queue
{
    public const IDENTIFIER = 'aMountSync';

    public function name(): string
    {
        return 'stask';
    }

    public function available(): bool
    {
        try {
            return class_exists(BaseWorker::class)
                && class_exists(SyncWorker::class)
                && class_exists(sTaskModel::class)
                && Schema::hasTable('s_tasks')
                && Schema::hasTable('s_workers');
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * How long one task may work: [between files, in the middle of a file], in seconds.
     *
     * Since 2.4 sTask kills a task after `execution_timeout` (900 s), and a killed run stands still
     * until it is taken for abandoned. One file may also take {@see \Elcreator\aMount\Computer\Link}'s
     * eleven minutes of asking the person at the computer, which the first figure leaves room for.
     *
     * @return array{0: ?float, 1: ?float} nulls = an sTask that lets a task run as long as it takes
     */
    public static function slice(?int $timeout = null): array
    {
        $timeout ??= class_exists(TaskExecution::class) ? (int) config('seiger.settings.sTask.execution_timeout', 900) : 0;

        if ($timeout <= 0) {
            return [null, null];
        }

        $timeout = max(10, $timeout);

        return [
            (float) max(5, min((int) Config::limit('slice_seconds', 240), $timeout - 720)),
            (float) max(5, $timeout - 120),
        ];
    }

    public function health(): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'message' => 'sTask is not installed.'];
        }

        try {
            $worker = sWorker::query()->where('identifier', self::IDENTIFIER)->first();
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'The sTask worker list is unavailable.'];
        }

        return $worker !== null && $worker->active
            ? ['ok' => true, 'message' => 'sTask worker registered.']
            : ['ok' => true, 'message' => 'sTask is installed; the aMount worker is registered on first use.'];
    }

    public function dispatch(Run $run, bool $afterWait = false): void
    {
        if (!$this->available()) {
            throw new RuntimeException('sTask is not installed.');
        }

        static::ensureRegistered();

        $worker = app(SyncWorker::class);
        $stale = Carbon::now()->subSeconds(max(60, (int) Config::limit('stale_after', 900)));

        // sTask returns the running task for identical meta. For a run whose
        // heartbeat stopped that task is a corpse; fail it so a fresh one can
        // be created. The one of a run that waited has nothing left to do but end.
        $duplicate = sTaskModel::findActiveDuplicate(self::IDENTIFIER, 'make', ['run_uuid' => (string) $run->uuid]);

        if ($duplicate !== null && (int) $duplicate->status !== sTaskModel::TASK_STATUS_QUEUED
            && ($afterWait || $run->heartbeat_at === null || $run->heartbeat_at->lessThan($stale))) {
            $duplicate->markAsFailed($afterWait ? 'The run goes on in a new task.' : 'Abandoned: the worker stopped reporting.');
        }

        $task = $worker->createTask('make', ['run_uuid' => (string) $run->uuid]);

        Run::query()->whereKey($run->getKey())->update(['queue' => $this->name(), 'task_id' => (int) $task->getKey()]);
        $run->forceFill(['queue' => $this->name(), 'task_id' => (int) $task->getKey()])->syncOriginal();
    }

    /**
     * Make sure sTask knows the worker and has it switched on. Idempotent.
     */
    public static function ensureRegistered(): bool
    {
        if (!class_exists(BaseWorker::class) || !class_exists(SyncWorker::class)) {
            return false;
        }

        try {
            $worker = sWorker::query()->where('identifier', self::IDENTIFIER)->first();

            if ($worker === null) {
                $worker = app(WorkerDiscovery::class)->registerWorker(SyncWorker::class);
            }

            if ($worker !== null && !$worker->active) {
                $worker->active = true;
                $worker->save();
            }

            return $worker !== null;
        } catch (Throwable $e) {
            return false;
        }
    }
}
