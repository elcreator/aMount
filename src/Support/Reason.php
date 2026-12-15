<?php

namespace Elcreator\aMount\Support;

use Throwable;

/**
 * Why something failed, in words a person can be shown.
 *
 * Adapters wrap the store's answer (`new Exception($e)` puts a whole stack trace, server paths
 * included, into the message) or hide it under Flysystem's own text. This keeps the reason of
 * every level once and drops the trace.
 */
final class Reason
{
    public static function of(Throwable $e): string
    {
        $parts = [];

        for (; $e !== null; $e = $e->getPrevious()) {
            $text = self::clean($e->getMessage());

            if ($text !== '' && !str_contains(implode("\n", $parts), $text)) {
                $parts[] = $text;
            }
        }

        return implode(': ', $parts);
    }

    public static function clean(string $message): string
    {
        // "Some\Class: the message in /path/File.php:12\nStack trace:\n#0 ..."
        $message = (string) preg_replace('~ in (?:[A-Za-z]:)?[\\\\/][^\n]*:\d+\s*\n\s*Stack trace:.*$~s', '', $message, 1, $traced);
        // Without a trace only a namespaced name is surely a class and not the first word of the reason.
        $message = (string) preg_replace($traced > 0 ? '~^[A-Za-z_][\w\\\\]*: ~' : '~^(?:[A-Za-z_]\w*\\\\)+\w+: ~', '', $message);

        return trim((string) preg_replace('/\s*\n\s*/', ' ', $message));
    }
}
