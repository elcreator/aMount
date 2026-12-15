<?php

namespace Elcreator\aMount\Drivers;

use League\Flysystem\FilesystemAdapter;
use Spatie\Dropbox\Client;
use Spatie\FlysystemDropbox\DropboxAdapter;

/**
 * Dropbox. Whether the app sees its own folder (Apps/<app name>) or everything is set where the app is
 * created and cannot be asked for here, so the form says which to choose.
 */
final class DropboxDriver extends Driver
{
    use ConnectsWithApp;

    public function id(): string
    {
        return 'dropbox';
    }

    public function label(): string
    {
        return 'Dropbox';
    }

    public function group(): string
    {
        return self::GROUP_CLOUD;
    }

    public function packages(): array
    {
        return ['spatie/flysystem-dropbox'];
    }

    protected function probeClass(): string
    {
        return DropboxAdapter::class;
    }

    protected function connectField(): string
    {
        return 'connection';
    }

    public function fields(): array
    {
        $manual = ['show' => ['connection' => 'manual']];

        return [
            self::select('connection', ['connect' => 'aMount::global.o_connect', 'manual' => 'aMount::global.o_manual'], 'manual', false,
                ['fresh' => 'connect', 'help' => 'aMount::global.h_dropbox_connection']),
            self::text('app_key', false, ['help' => 'aMount::global.h_dropbox'] + $manual),
            self::secret('app_secret', false, $manual),
            self::secret('refresh_token', false, $manual),
            self::secret('access_token', false, ['help' => 'aMount::global.h_dropbox_token'] + $manual),
            self::text('prefix', false, ['help' => 'aMount::global.h_prefix']),
            self::hidden('granted_for'),
        ];
    }

    public function validate(array $config): array
    {
        if ($this->connects($config)) {
            return $this->connectErrors($config);
        }

        if (trim((string) ($config['refresh_token'] ?? '')) !== '') {
            return $this->missing($config, 'app_key', 'app_secret');
        }

        return trim((string) ($config['access_token'] ?? '')) === '' ? ['refresh_token' => 'aMount::global.error_field_required'] : [];
    }

    protected function adapter(array $config, array $options): FilesystemAdapter
    {
        $use = $this->oauthClient($config, 'app_key', 'app_secret');

        $client = $use['refresh_token'] !== ''
            ? new Client(new DropboxTokenProvider($use['client_id'], $use['client_secret'], $use['refresh_token']))
            : new Client(trim((string) $config['access_token']));

        return new DropboxAdapter($client, self::prefix($config));
    }
}
