<?php

namespace Elcreator\aMount\Cloud;

use Elcreator\aMount\Services\AmountException;
use Elcreator\aMount\Support\Config;
use Elcreator\aMount\Support\Vault;

/**
 * What an administrator sets up once so that managers connect their drives without keys or tokens:
 * the site's OAuth apps ("Connect") and Google service accounts ("share a folder with this address").
 *
 * Configuration (`cms.settings.aMount.apps`) wins over what was entered on the page.
 *
 * A service account sees every folder shared with it, whoever shared it, so anybody who may use one
 * can mount any of those folders once they know its link. Each account therefore says whom it is
 * for: `admins` (the default), one manager (`user`), or `all`. One given to a manager is closed to
 * administrators as well, as their personal mounts are.
 */
final class Apps
{
    /** Drivers with a "Connect" button. */
    public const CONNECT = ['gdrive', 'onedrive', 'dropbox'];

    public const ACCESS = ['admins', 'user', 'all'];

    private const ROBOT = 'robot_';

    // --- OAuth apps ---------------------------------------------------------------------------

    /** @return array{client_id: string, client_secret: string, tenant: string}|null */
    public static function client(string $driver): ?array
    {
        if (!in_array($driver, self::CONNECT, true)) {
            return null;
        }

        $found = (array) Config::get('apps.' . $driver, []);

        if (trim((string) ($found['client_id'] ?? '')) === '') {
            $found = Vault::get('app_' . $driver) ?? [];
        }

        $id = trim((string) ($found['client_id'] ?? ''));
        $secret = trim((string) ($found['client_secret'] ?? ''));

        return $id === '' || $secret === '' ? null
            : ['client_id' => $id, 'client_secret' => $secret, 'tenant' => trim((string) ($found['tenant'] ?? '')) ?: 'common'];
    }

    /** An empty secret keeps the stored one while the client id stays. @throws AmountException */
    public static function saveClient(string $driver, string $id, string $secret, string $tenant = ''): void
    {
        if (!in_array($driver, self::CONNECT, true)) {
            throw AmountException::invalid('error_driver_unknown');
        }

        $stored = Vault::get('app_' . $driver) ?? [];

        if ($secret === '' && $id !== '' && $id === ($stored['client_id'] ?? null)) {
            $secret = (string) $stored['client_secret'];
        }

        $errors = [];

        foreach (['client_id' => $id, 'client_secret' => $secret] as $field => $value) {
            if ($value === '' || strlen($value) > 2048) {
                $errors[$field] = AmountException::text('aMount::global.error_field_required');
            }
        }

        if ($tenant !== '' && preg_match('/^[A-Za-z0-9.-]{1,120}$/D', $tenant) !== 1) {
            $errors['tenant'] = AmountException::text('aMount::global.error_invalid');
        }

        if ($errors !== []) {
            throw AmountException::fields($errors);
        }

        Vault::put('app_' . $driver, ['client_id' => $id, 'client_secret' => $secret, 'tenant' => $tenant]);
    }

    public static function forgetClient(string $driver): void
    {
        Vault::forget('app_' . $driver);
    }

    // --- Google service accounts --------------------------------------------------------------

    /** @return array<string, array{id: string, email: string, access: string, user_id: int, key: array<string, mixed>, source: string}> by address */
    private static function robots(): array
    {
        $found = [];

        foreach (Vault::all(self::ROBOT) as $id => $row) {
            $found[(string) $row['email']] = ['id' => substr($id, strlen(self::ROBOT)), 'source' => 'page'] + $row;
        }

        foreach ((array) Config::get('apps.google_accounts', []) as $row) {
            $json = trim((string) ($row['json'] ?? ''));
            $key = self::key($json !== '' && $json[0] !== '{' && is_file($json) ? (string) file_get_contents($json) : $json);

            if ($key !== null) {
                $email = (string) $key['client_email'];
                $found[$email] = ['id' => sha1($email), 'email' => $email, 'key' => $key, 'source' => 'config']
                    + self::access((string) ($row['access'] ?? 'admins'), (int) ($row['user_id'] ?? 0));
            }
        }

        return $found;
    }

    /**
     * The address a manager shares their folder with: their own account first, then the common one.
     *
     * @param bool $administrator whether the accounts kept for administrators count
     */
    public static function robotFor(int $userId, bool $administrator): ?string
    {
        $usable = array_filter(self::robots(), static fn (array $r) => self::usable($r, $userId, $administrator));
        $rank = ['user' => 0, 'admins' => 1, 'all' => 2];
        uasort($usable, static fn (array $a, array $b) => $rank[$a['access']] <=> $rank[$b['access']]);

        return array_key_first($usable);
    }

    /** The key of an account, for whoever may use it *now*. @return array<string, mixed>|null */
    public static function robotKey(string $email, ?int $userId, bool $administrator): ?array
    {
        $robot = self::robots()[$email] ?? null;

        return $robot !== null && self::usable($robot, (int) $userId, $administrator) ? $robot['key'] : null;
    }

    private static function usable(array $robot, int $userId, bool $administrator): bool
    {
        return match ($robot['access']) {
            'all' => true,
            'user' => $userId > 0 && $robot['user_id'] === $userId,
            default => $administrator,
        };
    }

    /** Adding the same account again replaces its key. @return string the address @throws AmountException */
    public static function saveRobot(string $json, string $access, int $userId = 0): string
    {
        $key = self::key($json);

        if ($key === null) {
            throw AmountException::fields(['json' => AmountException::text('aMount::global.error_service_json')]);
        }

        $email = (string) $key['client_email'];
        Vault::put(self::ROBOT . sha1($email), ['email' => $email, 'key' => $key] + self::access($access, $userId));

        return $email;
    }

    /** @throws AmountException */
    public static function allowRobot(string $id, string $access, int $userId = 0): void
    {
        $row = Vault::get(self::ROBOT . $id);

        if ($row === null) {
            throw AmountException::notFound(AmountException::text('aMount::global.what_service_account'));
        }

        Vault::put(self::ROBOT . $id, self::access($access, $userId) + $row);
    }

    public static function forgetRobot(string $id): void
    {
        Vault::forget(self::ROBOT . $id);
    }

    /** @return array{access: string, user_id: int} closed to managers unless clearly opened */
    private static function access(string $access, int $userId): array
    {
        $access = in_array($access, self::ACCESS, true) && ($access !== 'user' || $userId > 0) ? $access : 'admins';

        return ['access' => $access, 'user_id' => $access === 'user' ? $userId : 0];
    }

    /** Only what signing needs: the rest of a pasted file is not kept. @return array<string, string>|null */
    private static function key(string $json): ?array
    {
        $data = json_decode($json, true);

        if (!is_array($data) || ($data['type'] ?? '') !== 'service_account'
            || filter_var($data['client_email'] ?? '', FILTER_VALIDATE_EMAIL) === false
            || !str_contains((string) ($data['private_key'] ?? ''), 'PRIVATE KEY')) {
            return null;
        }

        return array_filter(array_map(static fn ($v) => is_string($v) ? $v : '', array_intersect_key($data,
            array_flip(['type', 'project_id', 'private_key_id', 'private_key', 'client_email', 'client_id']))), static fn (string $v) => $v !== '');
    }

    // --- For the page -------------------------------------------------------------------------

    /** What a manager's form needs: no identifiers of the apps, only their own address. @return array<string, mixed> */
    public static function forManager(int $userId, bool $administrator): array
    {
        $robot = self::robotFor($userId, $administrator);

        return [
            'connect' => array_values(array_filter(self::CONNECT, static fn (string $d) => self::client($d) !== null)),
            'robot' => $robot,
            'robot_shared' => $robot !== null && self::robots()[$robot]['access'] !== 'user',
            'granted' => Grants::pending($userId),
        ];
    }

    /** For the administrator's dialog; never a secret. @return array<string, mixed> */
    public static function describe(): array
    {
        $clients = [];

        foreach (self::CONNECT as $driver) {
            $client = self::client($driver);
            $clients[$driver] = ['client_id' => $client['client_id'] ?? '', 'tenant' => $client['tenant'] ?? 'common', 'set' => $client !== null,
                'source' => trim((string) Config::get('apps.' . $driver . '.client_id', '')) !== '' ? 'config' : 'page'];
        }

        return ['clients' => $clients, 'robots' => array_values(array_map(
            static fn (array $r) => array_intersect_key($r, array_flip(['id', 'email', 'access', 'user_id', 'source'])),
            self::robots()
        ))];
    }

    /** Values to mask in error texts. @return string[] */
    public static function secrets(string $driver): array
    {
        $client = self::client($driver);

        return $client === null ? [] : [$client['client_secret']];
    }
}
