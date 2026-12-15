<?php

namespace Elcreator\aMount\Support;

use Elcreator\aMount\Models\FileEntry;
use Elcreator\aMount\Models\Mount;
use Elcreator\aMount\Models\Rule;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Services\Mounts;
use Throwable;

/**
 * Failures in the CMS's own event log (Tools, System events), where an administrator looks.
 *
 * One entry per run, never per file, and nothing for what went as asked: a file kept because
 * the name was taken, a cancelled run. The CMS shows the text as HTML and it quotes file names
 * from a store, so it is escaped here. Logging must never break a transfer.
 */
final class EventLog
{
    public const WARNING = 2;

    public const ERROR = 3;

    private const FILES = 20;

    /** Replaces evo()->logEvent() in tests. @var (callable(int $type, string $html): void)|null */
    public static $writer = null;

    /** A finished run: an error when it failed, a warning when some of its files did. */
    public static function run(Run $run): void
    {
        try {
            $failures = self::failures($run);

            if ($run->status !== Run::FAILED && ($run->status !== Run::DONE || $failures === [])) {
                return;
            }

            $payload = is_array($run->payload_json) ? $run->payload_json : [];
            $rule = $run->rule_id > 0 ? Rule::query()->find($run->rule_id) : null;
            $mount = $rule !== null ? Mount::query()->find($rule->mount_id) : Mount::query()->where('uuid', (string) ($payload['mount'] ?? ''))->first();
            $what = ['up' => 'Upload', 'down' => 'Download', 'size' => 'Measurement'][$run->direction] ?? 'Run';

            $lines = [
                $what . ($run->status === Run::FAILED ? ' failed' : ' finished with errors') . ($rule !== null ? ': ' . $rule->name : ''),
                'Mount: ' . ($mount?->name ?? '?') . '; run ' . $run->uuid . ', started by user ' . (int) $run->started_by,
                (string) $run->message,
            ];

            foreach (array_slice($failures, 0, self::FILES) as $failure) {
                $lines[] = '- ' . $failure['path'] . ': ' . $failure['reason'];
            }

            if (count($failures) > self::FILES) {
                $lines[] = '... and ' . (count($failures) - self::FILES) . ' more';
            }

            self::write($run->status === Run::FAILED ? self::ERROR : self::WARNING, $lines, $mount);
        } catch (Throwable) {
        }
    }

    /** Something that failed before there was a run to record it. */
    public static function refused(string $what, string $reason, ?Mount $mount = null, int $type = self::WARNING): void
    {
        try {
            self::write($type, [$what . ($mount !== null ? ' (mount: ' . $mount->name . ')' : ''), $reason], $mount);
        } catch (Throwable) {
        }
    }

    /** What went wrong in a run, files kept on purpose left out. @return array<int, array{path: string, reason: string}> */
    private static function failures(Run $run): array
    {
        if ($run->direction === 'down') {
            return array_values(array_filter($run->notWritten(), static fn (array $f) => !$f['kept']));
        }

        if ($run->direction !== 'up' || (int) $run->files_failed === 0) {
            return [];
        }

        return FileEntry::query()->where('rule_id', $run->rule_id)->where('status', FileEntry::FAILED)
            ->where('updated_at', '>=', $run->started_at ?? $run->created_at)->orderBy('id')->limit(self::FILES + 1)->get()
            ->map(static fn (FileEntry $e) => ['path' => (string) $e->local_path, 'reason' => (string) $e->error])->all();
    }

    /** @param string[] $lines */
    private static function write(int $type, array $lines, ?Mount $mount): void
    {
        $html = implode('<br>', array_map(static function (string $line) use ($mount): string {
            return htmlspecialchars($mount === null ? $line : Mounts::redact($line, $mount), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }, array_filter($lines, static fn (string $line) => trim($line) !== '')));

        if (self::$writer !== null) {
            (self::$writer)($type, $html);

            return;
        }

        evo()->logEvent(0, $type, $html, 'aMount');
    }
}
