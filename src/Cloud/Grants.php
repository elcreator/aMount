<?php

namespace Elcreator\aMount\Cloud;

use Elcreator\aMount\Support\Vault;

/**
 * What a manager allowed with "Connect" for a mount that is not saved yet: kept here, encrypted,
 * until they save it. Theirs alone, and forgotten after an hour.
 */
final class Grants
{
    private const TTL = 3600;

    /** @param array<string, string> $grant the driver fields it fills */
    public static function put(int $userId, string $driver, array $grant): void
    {
        Vault::put(self::key($userId, $driver), ['at' => time(), 'fields' => $grant]);
    }

    /** @return array<string, string>|null */
    public static function get(int $userId, string $driver): ?array
    {
        $row = Vault::get(self::key($userId, $driver));

        return $row === null || time() - (int) $row['at'] > self::TTL ? null : (array) $row['fields'];
    }

    public static function forget(int $userId, string $driver): void
    {
        Vault::forget(self::key($userId, $driver));
    }

    /** @return array<string, string> the drivers with one waiting => the access it is for ('' where there is no choice) */
    public static function pending(int $userId): array
    {
        $found = array_filter(array_map(static fn (string $driver) => self::get($userId, $driver), array_combine(Apps::CONNECT, Apps::CONNECT)));

        return array_map(static fn (array $grant) => (string) ($grant['granted_access'] ?? ''), $found);
    }

    private static function key(int $userId, string $driver): string
    {
        return 'grant_' . $driver . '_' . $userId;
    }
}
