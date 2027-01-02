<?php

namespace Elcreator\aMount\Services;

use Closure;
use Elcreator\aMount\Computer\ComputerException;
use Elcreator\aMount\Computer\Part;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Support\Config;
use Elcreator\aMount\Support\TransferAborted;
use GuzzleHttp\Exception\GuzzleException;
use Throwable;

/**
 * How long to keep trying one file of a computer when the line breaks.
 *
 * A few quick tries; then the run gives its worker back and waits, ever longer, for as long as
 * the part of the file is kept. Only growth of what is safely on the receiving disk, of the same
 * version of the file, counts as getting on. The count lives in the run's payload, so it
 * survives the waits.
 */
final class Patience
{
    private const PAUSES = [5, 15, 45];     // seconds
    private const WAITS = [300, 900, 3600]; // seconds, the last one again and again
    private const CHANGES = 3;

    /** The connection, not a decision: worth another try. */
    private const TRANSIENT = ['computer_offline', 'gateway_unreachable', 'session_closed', 'stalled', 'no_answer', 'moved_lost',
        'direct_failed', 'direct_timeout', 'direct_refused', 'relay_failed', 'chunk_cut', 'too_many_sessions', 'transfer_failed', 'idle', 'part_busy', 'http_429'];

    /** Replaces sleep() in the tests. @var (callable(int): void)|null */
    public static $sleep = null;

    private const FRESH = ['tries' => 0, 'total' => 0, 'changed' => 0, 'rev' => null, 'offset' => 0, 'wait' => 0, 'until' => null];

    /** @var array{key: string, tries: int, total: int, changed: int, rev: ?string, offset: int, since: int, wait: int, until: ?int} */
    private array $state;

    /** Whether the other side can go on; an older program cannot, and a break is a failure as before. */
    private bool $resumable = true;

    public function __construct(private readonly Run $run, string $key)
    {
        $kept = $this->payload()['retry'] ?? null;
        $this->state = is_array($kept) && ($kept['key'] ?? null) === $key ? $kept
            : ['key' => $key, 'since' => time()] + self::FRESH;
    }

    /**
     * @template T
     * @param Closure(self): T $attempt
     * @return T
     * @throws ComputerAway when the run should wait
     */
    public function run(Closure $attempt): mixed
    {
        try {
            $result = $this->attempts($attempt);
        } catch (ComputerAway | SliceOver $e) {
            throw $e;
        } catch (TransferAborted $e) {
            Part::dropOfRun((string) $this->run->uuid); // the cancel could not: this worker held it

            throw $e;
        } catch (Throwable $e) {
            Part::dropOfRun((string) $this->run->uuid); // given up: nothing will ask for it
            $this->forget();

            throw $e;
        }

        $this->forget();

        return $result;
    }

    private function attempts(Closure $attempt): mixed
    {
        while (true) {
            $limit = max(1, (int) Config::limit('computer_attempts', 500));

            if ($this->state['total'] >= $limit) {
                throw new ComputerException('too_many_attempts', 'Given up after ' . $limit . ' interrupted attempts.');
            }

            $this->state['total']++;
            $this->resumable = true;

            try {
                return $attempt($this);
            } catch (SliceOver $e) {
                $this->state['total']--; // no interruption
                $this->save();

                throw $e;
            } catch (Throwable $e) {
                if (Runs::stopped($this->run)) {
                    throw new TransferAborted('The transfer was cancelled.');
                }

                if (self::code($e) === 'source_changed') {
                    $this->changed();
                    $this->state['rev'] = null; // counted: the next version is not a second change
                    $this->pause(self::PAUSES[0]);
                    continue;
                }

                if (!self::transient($e) || !$this->resumable) {
                    throw $e;
                }

                $this->again($e);
            }
        }
    }

    /**
     * Which version of the file this try is about; null when it cannot be told (just written).
     *
     * @throws SourceKeepsChanging when every try finds another one
     */
    public function version(bool $resumable, ?string $rev): void
    {
        $this->resumable = $resumable;

        if ($rev === null) {
            return;
        }

        if ($this->state['rev'] === $rev) {
            $this->state['changed'] = 0;
        } elseif ($this->state['rev'] !== null) {
            $this->state['offset'] = 0;
            $this->changed();
        }

        $this->state['rev'] = $rev;
    }

    public function resumable(): bool
    {
        return $this->resumable;
    }

    /** How much of that version the receiving side has safely on its disk. Only its growth is progress. */
    public function kept(int $offset): void
    {
        if ($offset > $this->state['offset']) {
            $this->state = ['offset' => $offset, 'tries' => 0, 'wait' => 0, 'since' => time()] + $this->state;
        }
    }

    private function changed(): void
    {
        if (++$this->state['changed'] >= self::CHANGES) {
            throw new SourceKeepsChanging();
        }
    }

    private function again(Throwable $e): void
    {
        $tries = $this->state['tries'];

        if ($tries < count(self::PAUSES)) {
            $this->state['tries']++;
            $this->pause(self::PAUSES[$tries]);

            return;
        }

        if (time() - $this->state['since'] >= Part::TTL) {
            throw $e;
        }

        $this->state['until'] = time() + self::WAITS[min($this->state['wait'], count(self::WAITS) - 1)];
        $this->state['wait']++;
        $this->save();

        throw new ComputerAway($this->state['until'], self::deepest($e)?->getMessage() ?? $e->getMessage());
    }

    private function pause(int $seconds): void
    {
        $this->save();

        while ($seconds > 0) {
            $step = min(5, $seconds);
            self::$sleep !== null ? (self::$sleep)($step) : sleep($step);
            $seconds -= $step;

            if (!Runs::advance($this->run, ['heartbeat_at' => now()])) {
                throw new TransferAborted('The transfer was cancelled.');
            }
        }
    }

    private function save(): void
    {
        if (!Runs::advance($this->run, ['payload_json' => ['retry' => $this->state] + $this->payload(), 'heartbeat_at' => now()])) {
            throw new TransferAborted('The transfer was cancelled.');
        }
    }

    private function forget(): void
    {
        $payload = $this->payload();

        if (isset($payload['retry'])) {
            unset($payload['retry']);
            Runs::advance($this->run, ['payload_json' => $payload === [] ? null : $payload]);
        }
    }

    private function payload(): array
    {
        return is_array($this->run->payload_json) ? $this->run->payload_json : [];
    }

    public static function transient(Throwable $e): bool
    {
        $cause = self::deepest($e);

        if ($cause === null) {
            for (; $e !== null; $e = $e->getPrevious()) {
                if ($e instanceof GuzzleException) {
                    return true;
                }
            }

            return false;
        }

        // A computer that cannot open the request will not open the next one either.
        return (in_array($cause->errorCode, self::TRANSIENT, true) || str_starts_with($cause->errorCode, 'http_5'))
            && !str_contains($cause->getMessage(), 'not sealed for this computer');
    }

    public static function code(Throwable $e): ?string
    {
        return self::deepest($e)?->errorCode;
    }

    /** Flysystem wraps what the computer said. */
    private static function deepest(Throwable $e): ?ComputerException
    {
        for (; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof ComputerException) {
                return $e;
            }
        }

        return null;
    }
}
