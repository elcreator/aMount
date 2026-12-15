<?php

namespace Elcreator\aMount\Drivers\Adapters;

use Google\Http\Batch;
use Google\Service\Exception as GoogleException;
use RuntimeException;
use Throwable;

/** A batch that tries again when Google asks to slow down, and records what it still refused. */
class GoogleDriveBatch extends Batch
{
    private const TRIES = 3;

    /** Replaces sleep() in tests. @var (callable(int $seconds): void)|null */
    public static $sleep = null;

    private int $added = 0;

    public function __construct(private GoogleDriveService $service)
    {
        parent::__construct($service->getClient(), false, $service->rootUrlTemplate ?? $service->rootUrl, $service->batchPath);
    }

    public function add(\Psr\Http\Message\RequestInterface $request, $key = false)
    {
        $this->added++;
        $uri = $request->getUri();

        // The adapter leaves this out when it looks items up by id: one in a shared drive is then "not found".
        if ($this->service->allDrives && !str_contains($uri->getQuery(), 'supportsAllDrives=')) {
            $request = $request->withUri($uri->withQuery(ltrim($uri->getQuery() . '&supportsAllDrives=true', '&')));
        }

        parent::add($request, $key);
    }

    public function execute()
    {
        for ($try = 1; ; $try++) {
            $results = null;
            $refused = null;

            try {
                $results = parent::execute();
                $refused = $this->refusal($results);
            } catch (Throwable $e) {
                $refused = $e;
            }

            // Every request of the adapter's batches only reads, so a repeat is safe.
            if ($refused !== null && $try < self::TRIES && self::busy($refused)) {
                (self::$sleep ?? 'sleep')(2 ** ($try - 1));

                continue;
            }

            $this->service->refused ??= $refused;

            if ($results === null && $refused !== null) {
                throw $refused;
            }

            return $results;
        }
    }

    private function refusal(?array $results): ?Throwable
    {
        foreach ($results ?? [] as $result) {
            // "Not found" is an answer, not a refusal.
            if ($result instanceof GoogleException && (int) $result->getCode() !== 404) {
                return $result;
            }
        }

        return count($results ?? []) < $this->added ? new RuntimeException('Google Drive left a part of the request unanswered.') : null;
    }

    private static function busy(Throwable $e): bool
    {
        if (in_array((int) $e->getCode(), [429, 500, 502, 503, 504], true)) {
            return true;
        }

        $reason = $e instanceof GoogleException ? (string) ($e->getErrors()[0]['reason'] ?? '') : '';

        return in_array($reason, ['userRateLimitExceeded', 'rateLimitExceeded'], true);
    }
}
