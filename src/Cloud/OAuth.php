<?php

namespace Elcreator\aMount\Cloud;

use Elcreator\aMount\Computer\Connect;
use Elcreator\aMount\Support\Config;
use GuzzleHttp\Client as HttpClient;
use RuntimeException;

/**
 * "Connect": the authorization code flow with PKCE (S256) against Google, Microsoft and Dropbox,
 * asking for one folder of the drive and never for the whole of it unless the form says so.
 *
 * - Google: `drive.file`, the files aMount itself creates. What a person puts there is invisible to
 *   it, so this is for sending files out; a folder to fetch from is shared with a service account.
 * - OneDrive: `Files.ReadWrite.AppFolder`, the folder Apps/<app>, the person's own files there included.
 * - Dropbox: the app's own setting ("App folder") decides; the request cannot narrow it.
 *
 * The address to return to is one fixed public page ({@see RETURN_PATH}): providers match it
 * exactly, Microsoft allows no query in it for personal accounts, and the manager refuses a
 * foreign Referer. The manager's callback path travels in `state`, which the session proves.
 */
final class OAuth
{
    public const RETURN_PATH = '/amount/connect-return';

    public const FOLDER = 'aMount';

    private const FORWARDED = ['code', 'state', 'error'];

    /** Tests replace the HTTP client. */
    public static ?HttpClient $http = null;

    public static function scope(string $driver, string $access = ''): string
    {
        return match ($driver) {
            'gdrive' => 'https://www.googleapis.com/auth/drive.file',
            'onedrive' => ($access === 'full' ? 'Files.ReadWrite.All' : 'Files.ReadWrite.AppFolder') . ' offline_access',
            default => '',
        };
    }

    public static function tokenUrl(string $driver, string $tenant = 'common'): string
    {
        return match ($driver) {
            'gdrive' => 'https://oauth2.googleapis.com/token',
            'onedrive' => 'https://login.microsoftonline.com/' . rawurlencode($tenant) . '/oauth2/v2.0/token',
            default => 'https://api.dropboxapi.com/oauth2/token',
        };
    }

    /** @param array{client_id: string, tenant: string} $client */
    public static function authorizeUrl(string $driver, array $client, string $redirectUri, string $state, string $challenge, string $access = ''): string
    {
        [$url, $extra] = match ($driver) {
            // Without `consent` Google gives a refresh token only the first time.
            'gdrive' => ['https://accounts.google.com/o/oauth2/v2/auth', ['access_type' => 'offline', 'prompt' => 'consent']],
            'onedrive' => ['https://login.microsoftonline.com/' . rawurlencode($client['tenant']) . '/oauth2/v2.0/authorize', ['prompt' => 'select_account']],
            default => ['https://www.dropbox.com/oauth2/authorize', ['token_access_type' => 'offline']],
        };

        return $url . '?' . http_build_query(array_filter([
            'client_id' => $client['client_id'],
            'response_type' => 'code',
            'redirect_uri' => $redirectUri,
            'scope' => self::scope($driver, $access),
            'state' => $state,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], static fn (string $v) => $v !== '') + $extra, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Trade the code for tokens.
     *
     * @param array{client_id: string, client_secret: string, tenant: string} $client
     * @return array{refresh_token: string, access_token: string}
     * @throws RuntimeException with a reason a person can be shown
     */
    public static function exchange(string $driver, array $client, string $redirectUri, string $code, string $verifier, string $access = ''): array
    {
        $answer = self::call('POST', self::tokenUrl($driver, $client['tenant']), ['form_params' => [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'code_verifier' => $verifier,
            'client_id' => $client['client_id'], 'client_secret' => $client['client_secret'],
        ]]);

        if (!is_string($answer['access_token'] ?? null) || !is_string($answer['refresh_token'] ?? null) || $answer['refresh_token'] === '') {
            throw new RuntimeException(isset($answer['error']) ? self::reason($answer) : 'no refresh token in the answer');
        }

        // The person may untick a permission on the consent page. No `scope` in the answer means "as asked" (RFC 6749, 5.1).
        $given = trim((string) ($answer['scope'] ?? ''));
        $needed = match (true) {
            $driver === 'gdrive' => '~(^|/|\s)drive\.file(\s|$)~i',
            $driver === 'onedrive' && $access === 'full' => '~(^|/|\s)Files\.ReadWrite\.All(\s|$)~i',
            $driver === 'onedrive' => '~(^|/|\s)Files\.ReadWrite(\.|\s|$)~i', // an app allowed more before may be told so
            default => '~~',
        };

        if ($given !== '' && preg_match($needed, $given) !== 1) {
            throw new RuntimeException('access to the files was not allowed');
        }

        return ['refresh_token' => $answer['refresh_token'], 'access_token' => $answer['access_token']];
    }

    /**
     * aMount's own folder in a Google Drive: the one it made before when that is still there, else a
     * new one. Found by id, since with `drive.file` the drive itself cannot be looked through.
     *
     * @throws RuntimeException
     */
    public static function googleFolder(string $accessToken, string $known = ''): string
    {
        $api = 'https://www.googleapis.com/drive/v3/files';
        $headers = ['Authorization' => 'Bearer ' . $accessToken];

        if ($known !== '') {
            $found = self::call('GET', $api . '/' . rawurlencode($known) . '?fields=id,trashed', ['headers' => $headers]);

            if (($found['id'] ?? '') === $known && empty($found['trashed'])) {
                return $known;
            }
        }

        $made = self::call('POST', $api . '?fields=id', ['headers' => $headers, 'json' => ['name' => self::FOLDER, 'mimeType' => 'application/vnd.google-apps.folder']]);

        if (!is_string($made['id'] ?? null) || $made['id'] === '') {
            throw new RuntimeException('the folder could not be made: ' . self::reason($made));
        }

        return $made['id'];
    }

    // --- The way back -------------------------------------------------------------------------

    /** The address to register at the provider. */
    public static function redirectUri(string $siteOrigin): string
    {
        $configured = trim((string) Config::get('apps.redirect_uri', ''));
        $base = defined('MODX_BASE_URL') ? trim((string) MODX_BASE_URL, '/') : '';

        return $configured !== '' ? $configured : rtrim($siteOrigin, '/') . ($base === '' ? '' : '/' . $base) . self::RETURN_PATH;
    }

    /** One-time, and telling the public page which callback to forward to. */
    public static function state(string $random, string $callbackPath): string
    {
        return $random . '.' . rtrim(strtr(base64_encode($callbackPath), '+/', '-_'), '=');
    }

    /**
     * Where the public page forwards to: a callback path on this host, never an address from outside.
     *
     * @param array<string, mixed> $query
     */
    public static function returnTarget(array $query): ?string
    {
        $state = is_string($query['state'] ?? null) ? $query['state'] : '';
        $path = (string) base64_decode(strtr(explode('.', $state, 2)[1] ?? '', '-_', '+/'), true);

        if (preg_match('#^/[A-Za-z0-9._~/-]{1,200}/connect/callback$#D', $path) !== 1 || str_contains($path, '..') || str_contains($path, '//')) {
            return null;
        }

        $forward = [];

        foreach (self::FORWARDED as $name) {
            if (is_string($query[$name] ?? null) && strlen($query[$name]) <= 4096) {
                $forward[$name] = $query[$name];
            }
        }

        return $path . '?' . http_build_query($forward, '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array{verifier: string, challenge: string, state: string} */
    public static function pkce(): array
    {
        return Connect::pkce();
    }

    /** @return array<string, mixed> the decoded answer, an error one included */
    private static function call(string $method, string $url, array $options): array
    {
        $http = self::$http ?? new HttpClient(['timeout' => 30, 'connect_timeout' => 10]);

        try {
            $response = $http->request($method, $url, $options + ['http_errors' => false, 'headers' => []]);
        } catch (\Throwable) {
            throw new RuntimeException('the provider could not be reached'); // its message may carry the request
        }

        $answer = json_decode((string) $response->getBody(), true);

        return is_array($answer) ? $answer : ['error' => 'HTTP ' . $response->getStatusCode()];
    }

    private static function reason(array $answer): string
    {
        $error = $answer['error'] ?? 'unreadable answer';
        $text = $answer['error_description'] ?? (is_array($error) ? ($error['message'] ?? 'refused') : $error);

        return mb_substr(is_string($text) ? strtok($text, "\r\n") ?: 'refused' : 'refused', 0, 200);
    }
}
