<?php

namespace Elcreator\aMount\Support;

use Illuminate\Support\Facades\DB;

/** Small secrets kept encrypted in `amount_state`: app credentials, pending grants, renewed tokens. */
final class Vault
{
    /** @return array<string, mixed>|null null when absent or unreadable with the current secret */
    public static function get(string $key): ?array
    {
        return self::open(DB::table('amount_state')->where('key', $key)->value('value'));
    }

    /** @return array<string, array<string, mixed>> key => value, oldest first */
    public static function all(string $prefix): array
    {
        $found = [];

        foreach (DB::table('amount_state')->orderBy('updated_at')->orderBy('key')->get(['key', 'value']) as $row) {
            if (str_starts_with((string) $row->key, $prefix) && ($value = self::open($row->value)) !== null) {
                $found[(string) $row->key] = $value;
            }
        }

        return $found;
    }

    /** @param array<string, mixed> $value */
    public static function put(string $key, array $value): void
    {
        DB::table('amount_state')->updateOrInsert(['key' => $key], [
            'value' => Crypt::encrypt((string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function forget(string $key): void
    {
        DB::table('amount_state')->where('key', $key)->delete();
    }

    public static function forgetOlderThan(string $prefix, int $days): void
    {
        DB::table('amount_state')->where('key', 'like', $prefix . '%')
            ->where('updated_at', '<', date('Y-m-d H:i:s', time() - $days * 86400))->delete();
    }

    private static function open(mixed $stored): ?array
    {
        $json = Crypt::decrypt(is_string($stored) ? $stored : null);
        $value = $json === null ? null : json_decode($json, true);

        return is_array($value) ? $value : null;
    }
}
