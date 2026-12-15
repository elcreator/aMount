<?php

namespace Elcreator\aMount\Drivers;

use Elcreator\aMount\Cloud\OAuth;
use Elcreator\aMount\Drivers\Adapters\OneDriveFiles;
use Justus\FlysystemOneDrive\OneDriveAdapter;
use League\Flysystem\FilesystemAdapter;
use Microsoft\Graph\Graph;

/**
 * Microsoft OneDrive (personal, business, SharePoint document libraries) over
 * Microsoft Graph. A new mount sees only the app's own folder, Apps/<app name>, where the person
 * can put files too; the whole drive or a library when that was chosen.
 */
final class OneDriveDriver extends Driver
{
    use ConnectsWithApp;

    public function id(): string
    {
        return 'onedrive';
    }

    public function label(): string
    {
        return 'Microsoft OneDrive';
    }

    public function group(): string
    {
        return self::GROUP_CLOUD;
    }

    public function packages(): array
    {
        return ['justus/flysystem-onedrive'];
    }

    protected function probeClass(): string
    {
        return OneDriveAdapter::class;
    }

    protected function connectField(): string
    {
        return 'connection';
    }

    public function fields(): array
    {
        $manual = ['connection' => 'manual'];

        return [
            self::select('connection', ['connect' => 'aMount::global.o_connect', 'manual' => 'aMount::global.o_manual'], 'manual', false, ['fresh' => 'connect']),
            self::select('access', ['app_folder' => 'aMount::global.o_access_app_folder', 'full' => 'aMount::global.o_access_full'], 'full', false,
                ['fresh' => 'app_folder', 'help' => 'aMount::global.h_onedrive_access']),
            self::text('tenant', true, ['default' => 'common', 'help' => 'aMount::global.h_onedrive_tenant', 'show' => $manual]),
            self::text('client_id', true, ['show' => $manual]),
            self::secret('client_secret', true, ['show' => $manual]),
            self::secret('refresh_token', true, ['show' => $manual]),
            self::text('drive_id', false, ['help' => 'aMount::global.h_onedrive_drive', 'show' => ['access' => 'full']]),
            self::hidden('granted_for'),
            self::hidden('granted_access'),
        ];
    }

    public function validate(array $config): array
    {
        return $this->connects($config) ? $this->connectErrors($config) : $this->missing($config, 'client_id', 'client_secret', 'refresh_token');
    }

    protected function adapter(array $config, array $options): FilesystemAdapter
    {
        $folder = ($config['access'] ?? 'full') === 'app_folder';
        // With the person's own app it is not known what they allowed: `.default` is all of that.
        $scope = $this->connects($config) ? OAuth::scope('onedrive', (string) ($config['access'] ?? 'full')) : 'https://graph.microsoft.com/.default offline_access';

        $graph = new Graph();
        $graph->setAccessToken($this->accessToken($this->oauthClient($config), $scope));

        if ($folder) {
            return new OneDriveFiles($graph, 'drive', ['directory_type' => 'me', 'app_folder' => true]);
        }

        $driveId = trim((string) ($config['drive_id'] ?? ''));

        // /me/drive/root, or /drives/{id}/root for a named drive or library.
        return $driveId === ''
            ? new OneDriveFiles($graph, 'drive', ['directory_type' => 'me'])
            : new OneDriveFiles($graph, $driveId, ['directory_type' => 'drives']);
    }
}
