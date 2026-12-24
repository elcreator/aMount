<?php

namespace Elcreator\aMount\Mcp;

use Elcreator\aMount\Services\AmountException;
use Elcreator\aMount\Services\Delivery;
use Elcreator\aMount\Services\NamesTaken;
use Elcreator\aMount\Services\Transfer;

/**
 * What every MCP tool does, as plain functions over {@see Delivery}.
 *
 * Kept free of Laravel MCP on purpose: the tool classes only map the protocol
 * (schema, request, response) onto these methods, so the behaviour that matters
 * to an agent's safety - argument checks, bounds, the shape of an ambiguity -
 * runs in the ordinary test suite where eMCP is not installed.
 *
 * Nothing here accepts or returns a user id: the acting manager is fixed by the
 * Delivery instance, which {@see AmountTool} builds from the identity eMCP
 * established for the request, never from an argument the agent could choose.
 */
final class Operations
{
    /** eMCP's classes (soft dependency; properties so tests can stand in for them). */
    public static string $callGate = '\\EvolutionCMS\\eMCP\\Support\\CallPermissions';

    public static string $scopePolicy = '\\EvolutionCMS\\eMCP\\Services\\ScopePolicy';

    /** @param array<string, mixed> $a */
    public static function mounts(Delivery $d, array $a): array
    {
        $hint = self::text($a, 'name');

        return $hint === '' ? ['mounts' => $d->mounts()] : ['mount' => $d->resolveMount($hint)];
    }

    /** @param array<string, mixed> $a */
    public static function browse(Delivery $d, array $a): array
    {
        return $d->browse(self::required($a, 'mount'), self::text($a, 'path'));
    }

    /** @param array<string, mixed> $a */
    public static function deliver(Delivery $d, array $a): array
    {
        self::checkSite($a);

        return $d->deliver(
            self::required($a, 'path'),
            self::text($a, 'mount') ?: null,
            self::text($a, 'folder') ?: null,
            ['move' => self::destructiveFlag($a, 'move'), 'public' => self::flag($a, 'public'), 'origin' => 'mcp',
                'on_conflict' => self::conflictPolicy($a), 'allow_code' => self::codeAllowed()]
        );
    }

    /** @param array<string, mixed> $a */
    public static function fetch(Delivery $d, array $a): array
    {
        self::checkSite($a);
        $onConflict = self::siteConflictPolicy($a);

        return self::sayingHowToResolve(static fn () => $d->fetch(
            self::required($a, 'mount'),
            self::required($a, 'remote'),
            self::required($a, 'to'),
            ['on_conflict' => $onConflict, 'recursive' => self::flag($a, 'recursive'),
                'delete_remote' => self::destructiveFlag($a, 'delete_remote'), 'origin' => 'mcp', 'allow_code' => self::codeAllowed()]
        ));
    }

    /** @param array<string, mixed> $a */
    public static function computers(Delivery $d, array $a): array
    {
        return $d->computers();
    }

    /**
     * What a download into the site does with a name already taken here ({@see Transfer::STRATEGIES}),
     * or null when the agent did not say: then nothing is written if any name is taken, and the
     * refusal tells it how to choose ({@see sayingHowToResolve()}). `newer` and `overwrite` replace
     * files, so they need eMCP's destructive permission.
     *
     * @param array<string, mixed> $a
     */
    public static function siteConflictPolicy(array $a): ?string
    {
        $asked = self::text($a, 'on_conflict');
        $asked = $asked === '' && self::flag($a, 'overwrite') ? 'overwrite' : $asked;

        if ($asked === '') {
            return null;
        }

        if (!in_array($asked, Transfer::STRATEGIES, true)) {
            throw AmountException::fields(['on_conflict' => AmountException::text('aMount::global.error_on_conflict_site')]);
        }

        if (in_array($asked, ['newer', 'overwrite'], true) && !self::destructiveAllowed()) {
            throw new AmountException('destructive_denied', AmountException::text('aMount::global.error_replace_denied', ['strategy' => $asked]), 403);
        }

        return $asked;
    }

    /**
     * Runs a download; when it is refused because names are taken, says which and which
     * `on_conflict` values this call may use.
     *
     * @param callable(): array<string, mixed> $download
     */
    private static function sayingHowToResolve(callable $download): array
    {
        try {
            return $download();
        } catch (AmountException $e) {
            if (!$e->getPrevious() instanceof NamesTaken) {
                throw $e;
            }

            $message = AmountException::text('aMount::global.error_names_taken', ['files' => $e->getMessage()]);

            if (!self::destructiveAllowed()) {
                $message .= ' ' . AmountException::text('aMount::global.error_names_taken_keep');
            }

            throw new AmountException('conflict', $message, 409, $e);
        }
    }

    /**
     * What a delivery does when a name is already taken at the other end, for this call. Replacing a
     * file is destructive, so it follows eMCP's destructive permission
     * (`CallPermissions::destructiveAllowed()`): allowed, a newer file replaces an older one
     * (never the reverse); not allowed, the existing file is kept and the result says so. An
     * agent that asks for `newer` without the permission is refused rather than quietly
     * downgraded.
     *
     * @param array<string, mixed> $a
     */
    public static function conflictPolicy(array $a): string
    {
        $asked = self::text($a, 'on_conflict');
        $asked = $asked === '' && self::flag($a, 'overwrite') ? 'newer' : $asked;
        $allowed = self::destructiveAllowed();
        if ($asked !== '' && !in_array($asked, ['skip', 'newer'], true)) {
            throw AmountException::fields(['on_conflict' => AmountException::text('aMount::global.error_on_conflict')]);
        }
        if ($asked === 'newer' && !$allowed) {
            throw new AmountException('destructive_denied', AmountException::text('aMount::global.error_destructive_denied'), 403);
        }

        return $asked !== '' ? $asked : ($allowed ? 'newer' : 'skip');
    }

    /** Whether this MCP call may destroy data (eMCP soft dependency; without eMCP: no). */
    public static function destructiveAllowed(): bool
    {
        $gate = self::$callGate;

        return class_exists($gate) && $gate::destructiveAllowed();
    }

    /**
     * Whether this MCP call may put or remove code the server runs: eMCP's rules for
     * `ExecutesCode` tools (`security.enable_code_tools`, write permission and, for a token, the
     * code scope). The manager's own code permission is checked on top, per file. Anything that
     * cannot be established is "no" (no eMCP, an older one, an error).
     */
    public static function codeAllowed(): bool
    {
        $gate = self::$callGate;
        $policy = self::$scopePolicy;

        try {
            if (!class_exists($gate)) {
                return false;
            }

            if (method_exists($gate, 'codeAllowed')) {
                return (bool) $gate::codeAllowed();
            }

            if (!(bool) config('cms.settings.eMCP.security.enable_code_tools', false)
                || !method_exists($gate, 'writeAllowed') || !$gate::writeAllowed()) {
                return false;
            }

            if (strtolower(trim((string) config('cms.settings.eMCP.auth.mode', 'sapi_jwt'))) === 'none'
                || !(bool) config('cms.settings.eMCP.auth.require_scopes', true)) {
                return true;
            }

            if (!class_exists($policy) || !app()->bound('request')) {
                return false;
            }

            $request = app('request');
            $scopes = new $policy();
            $has = static fn (string $key, string $default): bool => $scopes->requestHasScope(
                $request, trim((string) config('cms.settings.eMCP.auth.' . $key, $default)) ?: $default
            );

            // Writing was allowed without the write scope only on the manager-session route,
            // which has no token scopes at all. Every token must also carry the code scope.
            return !$has('write_scope', 'mcp:write') || $has('code_scope', 'mcp:code');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A flag that removes or replaces files: asked for without the destructive permission, the
     * call is refused.
     *
     * @param array<string, mixed> $a
     */
    private static function destructiveFlag(array $a, string $key): bool
    {
        if (!self::flag($a, $key)) {
            return false;
        }

        if (!self::destructiveAllowed()) {
            throw new AmountException('destructive_denied', AmountException::text('aMount::global.error_destructive_flag', ['flag' => $key]), 403);
        }

        return true;
    }

    /**
     * "...to site.com": the agent may name the site; a site this installation does not serve is
     * refused with the ones it does, instead of writing somewhere else.
     *
     * @param array<string, mixed> $a
     */
    private static function checkSite(array $a): void
    {
        $site = self::text($a, 'site');
        if ($site === '' || \Elcreator\aMount\Computer\SiteAddress::find($site) !== null) {
            return;
        }
        $domains = \Elcreator\aMount\Computer\SiteAddress::domains();
        throw new AmountException('wrong_site', AmountException::text('aMount::global.error_wrong_site',
            ['site' => $site, 'domains' => $domains === [] ? '-' : implode(', ', $domains)]), 409);
    }

    /** @param array<string, mixed> $a */
    public static function status(Delivery $d, array $a): array
    {
        return $d->status(self::required($a, 'run'));
    }

    /** @param array<string, mixed> $a */
    public static function runs(Delivery $d, array $a): array
    {
        return $d->runs(self::flag($a, 'active'), self::text($a, 'rule') ?: null);
    }

    /** @param array<string, mixed> $a */
    public static function cancel(Delivery $d, array $a): array
    {
        return $d->cancel(self::required($a, 'run'));
    }

    /** @param array<string, mixed> $a */
    public static function rules(Delivery $d, array $a): array
    {
        return $d->rules();
    }

    /** @param array<string, mixed> $a */
    public static function files(Delivery $d, array $a): array
    {
        return $d->files(
            self::required($a, 'rule'),
            ['status' => self::text($a, 'status'), 'q' => self::text($a, 'q')],
            max(1, (int) ($a['page'] ?? 1))
        );
    }

    /** @param array<string, mixed> $a */
    public static function recall(Delivery $d, array $a): array
    {
        $ids = is_array($a['files'] ?? null) ? $a['files'] : [];

        $onConflict = self::siteConflictPolicy($a);

        return self::sayingHowToResolve(static fn () => $d->recall($ids, self::text($a, 'to') ?: null, false,
            self::destructiveFlag($a, 'delete_remote'), self::codeAllowed(), $onConflict));
    }

    /** @param array<string, mixed> $a */
    public static function deleteRemote(Delivery $d, array $a): array
    {
        // eMCP already gates the tool (DestructiveSite); checked again for an eMCP that does not.
        if (!self::destructiveAllowed()) {
            throw new AmountException('destructive_denied', AmountException::text('aMount::global.error_destructive_flag', ['flag' => 'amount.delete_remote']), 403);
        }

        return $d->deleteRemote((int) ($a['file'] ?? 0), self::flag($a, 'confirm'));
    }

    /** @param array<string, mixed> $a */
    public static function measure(Delivery $d, array $a): array
    {
        return $d->measure(self::text($a, 'mount') ?: null, self::text($a, 'rule') ?: null, self::text($a, 'path') ?: null, self::flag($a, 'local'));
    }

    /**
     * The one-line error an agent sees. An ambiguity carries its candidates
     * (uuid, name, driver only) so the agent can ask the person which one was
     * meant and call again with the uuid; the structured copy would be lost in
     * the validation error the protocol layer turns this into.
     */
    public static function explain(AmountException $e): string
    {
        if ($e->candidates === []) {
            return $e->getMessage();
        }

        $list = array_map(static fn (array $c) => array_intersect_key($c, array_flip(['uuid', 'name', 'driver', 'scope'])), $e->candidates);

        return $e->getMessage() . ' candidates=' . json_encode(array_values($list), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $a */
    private static function text(array $a, string $key): string
    {
        $value = $a[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @param array<string, mixed> $a */
    private static function required(array $a, string $key): string
    {
        $value = self::text($a, $key);

        if ($value === '') {
            throw AmountException::fields([$key => AmountException::text('aMount::global.error_field_required')]);
        }

        return $value;
    }

    /** @param array<string, mixed> $a */
    private static function flag(array $a, string $key): bool
    {
        return filter_var($a[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}
