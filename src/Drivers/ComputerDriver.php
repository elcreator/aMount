<?php

namespace Elcreator\aMount\Drivers;

use Elcreator\aMount\Computer\Adapter;
use Elcreator\aMount\Computer\Client;
use Elcreator\aMount\Computer\ComputerFilesystem;
use Elcreator\aMount\Computer\Gateway;
use Elcreator\aMount\Computer\KeySource;
use Elcreator\aMount\Computer\X25519;
use Elcreator\aMount\Support\Lang;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use RuntimeException;

/**
 * "My computer": the folders a person shares from their own computer with the LendSpare
 * application - Windows, macOS or Linux, behind any NAT (lendspare.com; the shared folders moved
 * there from ai.artur.work, whose docs/features/29-computer-files.md describes the protocol).
 *
 * Nothing on the computer is reachable but what its person shared, and only after they
 * approved this site (they compare this site's code, shown on the aMount page). Bytes are
 * sealed end to end: the gateway in between can neither read nor forge them. The path is
 * picked per transfer: straight to the computer on the same network, the computer calling
 * this site's own mailbox, the owner's own relay, or the gateway's relay.
 *
 * The API key (a LendSpare key): this mount's own, else `cms.settings.aMount.computers.api_key`.
 * It needs "Shared folders on your computers" switched on for it on the LendSpare profile.
 */
final class ComputerDriver extends Driver
{
    /** Tests replace the gateway (fn (string $key, string $url): Gateway). */
    public static ?\Closure $gatewayFactory = null;

    public function id(): string
    {
        return 'ai-computer';
    }

    public function label(): string
    {
        return 'My computer (LendSpare)';
    }

    public function group(): string
    {
        return self::GROUP_COMPUTER;
    }

    public function packages(): array
    {
        // Already in every Evolution CMS core; the seal needs ext-sodium or PHP 8.4's OpenSSL.
        return ['guzzlehttp/guzzle'];
    }

    protected function probeClass(): string
    {
        return \GuzzleHttp\Client::class;
    }

    public function available(): bool
    {
        return parent::available() && X25519::available();
    }

    public function installCommand(): string
    {
        return X25519::available() ? parent::installCommand() : 'Enable the sodium PHP extension (or use PHP 8.4 or newer)';
    }

    /**
     * A computer refuses hidden names, and deleting is off in its folders unless its person
     * allowed it: a written probe could not pass, or would stay on their disk.
     */
    public function testsByReading(array $config = []): bool
    {
        return true;
    }

    /** The computer writes through a temporary name: a refused write leaves nothing to clean up. */
    public function writesAtomically(): bool
    {
        return true;
    }

    public function fields(): array
    {
        return [
            // The form offers the account's computers to pick from (`picker`), once LendSpare is connected.
            self::text('computer', true, ['help' => 'aMount::global.h_computer', 'picker' => 'computers']),
            self::text('share', false, ['help' => 'aMount::global.h_computer_share']),
            self::secret('api_key', false, ['help' => 'aMount::global.h_computer_api_key']),
            self::text('gateway', false, ['default' => Gateway::DEFAULT_URL]),
            self::toggle('direct', true, ['help' => 'aMount::global.h_computer_direct']),
            self::toggle('site_mailbox', true, ['help' => 'aMount::global.h_computer_site_mailbox']),
            self::text('relay_url', false, ['help' => 'aMount::global.h_computer_relay_url']),
            self::number('site_quota_mb', 10240, ['help' => 'aMount::global.h_computer_site_quota_mb']),
        ];
    }

    public function destinations(array $config): array
    {
        return ['gateway' => trim((string) ($config['gateway'] ?? ''))];
    }

    /**
     * A listing proves the computer answers, not that its person let this site in (they are
     * asked at first use), so the verdict also says what the site may do with each folder tested.
     */
    public function readTestMessage(array $config, array $options = []): string
    {
        $config += $this->defaults();
        $named = trim((string) ($config['share'] ?? ''), '/') ?: explode('/', trim((string) ($options['root'] ?? ''), '/'))[0];
        $folders = [];

        foreach ($this->client($config, $options)->shares() as $share) {
            $name = (string) ($share['name'] ?? '');

            if ($named !== '' && strcasecmp($name, $named) !== 0) {
                continue;
            }

            $access = (string) ($share['access'] ?? '');
            $access = $access === 'write' && ($share['writable'] ?? true) === false ? 'read' : $access;
            $folders[] = Lang::get(match ($access) {
                'write' => 'aMount::global.test_computer_write',
                'read' => 'aMount::global.test_computer_read',
                default => 'aMount::global.test_computer_none',
            }, ['share' => $name]);
        }

        return trim(parent::readTestMessage($config, $options) . ' ' . implode(' ', $folders));
    }

    protected function adapter(array $config, array $options): FilesystemAdapter
    {
        return new Adapter($this->client($config, $options), trim((string) ($config['share'] ?? ''), '/'));
    }

    /** The transfers of a run go on after an interruption, which Flysystem has no call for. */
    protected function wrap(FilesystemAdapter $adapter): Filesystem
    {
        return $adapter instanceof Adapter ? new ComputerFilesystem($adapter) : parent::wrap($adapter);
    }

    /** @param array<string, mixed> $config */
    private function client(array $config, array $options): Client
    {
        $owner = isset($options['_owner_id']) ? (int) $options['_owner_id'] : null;
        $key = KeySource::resolve((string) ($config['api_key'] ?? ''), $owner);
        if ($key === null) {
            throw new RuntimeException('No LendSpare API key: give this mount one, or set cms.settings.aMount.computers.api_key.');
        }
        $url = trim((string) ($config['gateway'] ?? ''));
        // The form saves its own default, and older mounts the old one: both mean the configured
        // LendSpare, or the key it issued would go to another server ("Invalid API key").
        if (in_array(rtrim($url, '/'), ['', Gateway::DEFAULT_URL, Gateway::LEGACY_URL], true)) {
            $url = Gateway::defaultUrl();
        }
        $gateway = self::$gatewayFactory !== null ? (self::$gatewayFactory)($key, $url) : new Gateway($key, $url);

        return new Client($gateway, trim((string) $config['computer']), [
            'relay_url' => trim((string) ($config['relay_url'] ?? '')) ?: null,
            'site_mailbox' => filter_var($config['site_mailbox'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'direct' => filter_var($config['direct'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ]);
    }

    /** The quota of a site folder files from this computer may fill, in bytes. Always set. */
    public static function siteQuota(array $config): int
    {
        $mb = (int) ($config['site_quota_mb'] ?? 10240);

        return max(1, $mb > 0 ? $mb : 10240) * 1024 * 1024;
    }
}
