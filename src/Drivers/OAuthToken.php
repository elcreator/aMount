<?php

namespace Elcreator\aMount\Drivers;

use Elcreator\aMount\Support\Vault;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Exchanges a long-lived refresh token for a short-lived access token, and
 * remembers the result until it is nearly stale.
 *
 * Google Drive, Dropbox and OneDrive all hand out access tokens that live about
 * an hour, while an upload run lives for as long as the files take. Asking for a
 * fresh token on every filesystem build would burn the provider's token quota;
 * the cache keeps one per credential set, keyed by a hash so the secret itself
 * never becomes a cache key.
 *
 * Microsoft answers with a new refresh token each time, and the one the mount was
 * saved with dies after 90 days. The newest is kept beside the mount under the hash of
 * the original: that works for mounts from configuration and unsaved drafts too.
 */
final class OAuthToken
{
    private const RENEWED = 'renewed_';

    /** A renewed token unused for this long is dead at Microsoft as well. */
    public const KEEP_DAYS = 100;

    /** Tests replace the HTTP client. */
    public static ?Client $http = null;

    /**
     * @param array<string, string> $form the token request body, with the `refresh_token` as configured
     * @throws RuntimeException when the provider refuses
     */
    public static function get(string $identity, string $url, array $form): string
    {
        $hash = self::hash($identity, $url);
        $cached = Cache::get('amount.oauth.' . $hash);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $given = (string) $form['refresh_token'];
        $renewed = (string) (Vault::get(self::RENEWED . $hash)['token'] ?? '');
        $data = self::ask($url, ($renewed !== '' ? ['refresh_token' => $renewed] : []) + $form);

        if ($renewed !== '' && empty($data['access_token'])) {
            $data = self::ask($url, $form);
        }

        if (empty($data['access_token'])) {
            throw new RuntimeException('The provider refused the refresh token: ' . ($data['error_description'] ?? $data['error'] ?? 'no access token in the answer'));
        }

        $next = $data['refresh_token'] ?? null;

        if (is_string($next) && $next !== '' && $next !== $given) {
            Vault::put(self::RENEWED . $hash, ['token' => $next]);
        }

        Cache::put('amount.oauth.' . $hash, (string) $data['access_token'], max(60, (int) ($data['expires_in'] ?? 3600) - 120));

        return (string) $data['access_token'];
    }

    public static function forget(string $identity, string $url): void
    {
        Cache::forget('amount.oauth.' . self::hash($identity, $url));
    }

    public static function purge(): void
    {
        Vault::forgetOlderThan(self::RENEWED, self::KEEP_DAYS);
    }

    /** @return array<string, mixed> */
    private static function ask(string $url, array $form): array
    {
        try {
            $response = (self::$http ?? new Client(['timeout' => 30]))->post($url, ['form_params' => $form, 'http_errors' => false]);
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not reach the token endpoint: ' . $e->getMessage(), 0, $e);
        }

        $data = json_decode((string) $response->getBody(), true);

        return is_array($data) ? $data : ['error' => 'unreadable answer'];
    }

    private static function hash(string $identity, string $url): string
    {
        return sha1($identity . '|' . $url);
    }
}
