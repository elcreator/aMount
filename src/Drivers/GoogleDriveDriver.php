<?php

namespace Elcreator\aMount\Drivers;

use Elcreator\aMount\Cloud\Apps;
use Elcreator\aMount\Drivers\Adapters\GoogleDriveFiles;
use Elcreator\aMount\Drivers\Adapters\GoogleDriveService;
use Elcreator\aMount\Support\Lang;
use Google\Client as GoogleClient;
use Google\Service\Drive;
use Google\Service\Exception as GoogleException;
use GuzzleHttp\Client as HttpClient;
use League\Flysystem\FilesystemAdapter;
use Masbug\Flysystem\GoogleDriveAdapter;
use RuntimeException;

/**
 * Google Drive, four ways in (`auth`):
 *
 * - `robot`: one folder the person shared with a service account of the site. They need no keys, and
 *   files they add later are seen. It reads only, unless the folder is in a shared drive.
 * - `connect`: a folder aMount makes for itself (`drive.file`), for sending files out.
 * - `service`, `oauth`: the mount's own service account or OAuth client; the last one sees the whole drive.
 */
final class GoogleDriveDriver extends Driver
{
    use ConnectsWithApp {
        prepare as private prepareConnect;
    }

    /** Tests replace the HTTP client. */
    public static ?HttpClient $http = null;

    /** Google's own document types and the file each is downloaded as: [extension, MIME type]. */
    public const EXPORTS = [
        'application/vnd.google-apps.document' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'application/vnd.google-apps.spreadsheet' => ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'application/vnd.google-apps.presentation' => ['pptx', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'application/vnd.google-apps.drawing' => ['pdf', 'application/pdf'],
        'application/vnd.google-apps.script' => ['json', 'application/vnd.google-apps.script+json'],
    ];

    public function id(): string
    {
        return 'gdrive';
    }

    public function label(): string
    {
        return 'Google Drive';
    }

    public function group(): string
    {
        return self::GROUP_CLOUD;
    }

    public function packages(): array
    {
        return ['masbug/flysystem-google-drive-ext'];
    }

    protected function probeClass(): string
    {
        return GoogleDriveAdapter::class;
    }

    protected function connectField(): string
    {
        return 'auth';
    }

    public function fields(): array
    {
        $own = ['show' => ['auth' => 'oauth']];

        return [
            ['label' => 'aMount::global.f_connection'] + self::select('auth', [
                'robot' => 'aMount::global.o_gdrive_robot', 'connect' => 'aMount::global.o_gdrive_connect',
                'service' => 'aMount::global.o_gdrive_service', 'oauth' => 'aMount::global.o_gdrive_oauth',
            ], 'oauth', false, ['fresh' => 'robot']),
            self::text('folder_link', false, ['show' => ['auth' => ['robot', 'service']], 'help' => 'aMount::global.h_gdrive_folder_link']),
            self::text('client_id', false, ['help' => 'aMount::global.h_gdrive_oauth'] + $own),
            self::secret('client_secret', false, $own),
            self::secret('refresh_token', false, $own),
            self::area('service_account_json', false, ['show' => ['auth' => 'service'], 'help' => 'aMount::global.h_gdrive_service']),
            self::text('folder', false, ['show' => ['auth' => ['service', 'oauth']], 'help' => 'aMount::global.h_gdrive_folder']),
            self::text('team_drive_id', false, ['show' => ['auth' => ['service', 'oauth']], 'help' => 'aMount::global.h_gdrive_team']),
            self::hidden('robot'),
            self::hidden('granted_for'),
            self::hidden('folder_id'),
        ];
    }

    /** The folder id in a "Copy link" address, or the id itself; '' when there is none. */
    public static function folderId(string $link): string
    {
        $link = trim($link);

        if (preg_match('~^https://drive\.google\.com/(?:[^?#]*/)?folders/([A-Za-z0-9_-]{10,100})(?:[/?#]|$)~', $link, $m)
            || preg_match('~^https://drive\.google\.com/open\?(?:[^#]*&)?id=([A-Za-z0-9_-]{10,100})(?:[&#]|$)~', $link, $m)
            || preg_match('~^([A-Za-z0-9_-]{10,100})$~D', $link, $m)) {
            return $m[1];
        }

        return '';
    }

    public function prepare(array $config, int $userId, bool $administrator): array
    {
        if (($config['auth'] ?? '') === 'robot' && Apps::robotKey((string) ($config['robot'] ?? ''), $userId, $administrator) === null) {
            return ['robot' => (string) Apps::robotFor($userId, $administrator)] + $config;
        }

        return $this->prepareConnect($config, $userId, $administrator);
    }

    public function validate(array $config): array
    {
        $link = trim((string) ($config['folder_link'] ?? ''));
        $badLink = $link !== '' && self::folderId($link) === '' ? ['folder_link' => 'aMount::global.error_folder_link'] : [];

        return match ($config['auth'] ?? 'oauth') {
            'robot' => trim((string) ($config['robot'] ?? '')) === '' ? ['auth' => 'aMount::global.error_robot_none'] : $badLink + $this->missing($config, 'folder_link'),
            'connect' => $this->connectErrors($config),
            'service' => $badLink + (json_decode((string) ($config['service_account_json'] ?? ''), true) === null
                ? ['service_account_json' => 'aMount::global.error_field_required'] : []),
            default => $this->missing($config, 'client_id', 'client_secret', 'refresh_token'),
        };
    }

    /** The id of the one folder the mount is limited to, '' when it starts at the drive. */
    private static function only(array $config): string
    {
        return match ($config['auth'] ?? 'oauth') {
            'robot', 'service' => self::folderId((string) ($config['folder_link'] ?? '')),
            'connect' => (string) ($config['folder_id'] ?? ''),
            default => '',
        };
    }

    /** A service account has no space of its own: in a folder of somebody's drive it can read, not create. */
    public function testsByReading(array $config = []): bool
    {
        return in_array($config['auth'] ?? '', ['robot', 'service'], true) && self::only($config) !== '';
    }

    /** Asks for the folder itself, since an empty one and one that was never shared list alike. */
    public function readTestMessage(array $config, array $options = []): string
    {
        try {
            $folder = (new GoogleDriveService($this->client($config, $options)))->files->get(self::only($config), [
                'fields' => 'name,mimeType,trashed,driveId,capabilities/canAddChildren', 'supportsAllDrives' => true,
            ]);
        } catch (GoogleException $e) {
            throw (int) $e->getCode() === 404
                ? new RuntimeException(Lang::get('aMount::global.error_folder_not_shared', ['address' => self::address($config)]))
                : new RuntimeException((string) ($e->getErrors()[0]['message'] ?? '') ?: 'Google answered HTTP ' . $e->getCode());
        }

        if ($folder->getMimeType() !== 'application/vnd.google-apps.folder' || $folder->getTrashed()) {
            throw new RuntimeException(Lang::get('aMount::global.error_folder_link'));
        }

        $writable = (string) $folder->getDriveId() !== '' && $folder->getCapabilities()?->getCanAddChildren();

        return Lang::get('aMount::global.' . ($writable ? 'test_ok_folder' : 'test_ok_folder_read'), ['folder' => (string) $folder->getName()]);
    }

    /** The service account's own address. */
    private static function address(array $config): string
    {
        return ($config['auth'] ?? '') === 'robot' ? (string) ($config['robot'] ?? '')
            : (string) (json_decode((string) ($config['service_account_json'] ?? ''), true)['client_email'] ?? '');
    }

    /** @param array<string, mixed> $options `_owner_id` and `_trusted` say who uses the site's account, and that is asked again here */
    private function client(array $config, array $options): GoogleClient
    {
        $client = new GoogleClient();
        $client->setApplicationName('aMount');

        if (self::$http !== null) {
            $client->setHttpClient(self::$http);
        }

        $auth = $config['auth'] ?? 'oauth';

        if ($auth !== 'robot' && $auth !== 'service') {
            $client->setAccessToken(['access_token' => $this->accessToken($this->oauthClient($config)), 'expires_in' => 3000, 'created' => time()]);

            return $client;
        }

        $key = $auth === 'service' ? json_decode((string) $config['service_account_json'], true)
            : Apps::robotKey((string) $config['robot'], $options['_owner_id'] ?? null, !empty($options['_trusted']));

        if (!is_array($key)) {
            throw new RuntimeException(Lang::get('aMount::global.error_robot_gone', ['address' => self::address($config)]));
        }

        $client->setAuthConfig($key);
        $client->setScopes([Drive::DRIVE]); // reaches only what was shared with the account

        if (self::$http !== null) {
            $client->fetchAccessTokenWithAssertion(self::$http); // the adapter would ask Google through a client of its own
        }

        return $client;
    }

    public function exports(): array
    {
        return array_map(static fn (array $as) => $as[0], self::EXPORTS);
    }

    protected function adapter(array $config, array $options): FilesystemAdapter
    {
        $service = new GoogleDriveService($this->client($config, $options));

        if (($only = self::only($config)) !== '') {
            // The folder may lie in a shared drive, and the API keeps quiet about those unless asked.
            $service->allDrives = true;
            $adapter = new GoogleDriveFiles($service, null, ['sharedFolderId' => $only, 'parameters' => ['files.list' => ['includeItemsFromAllDrives' => true]]]);
            $adapter->enableTeamDriveSupport();

            return $adapter;
        }

        $settings = [];

        if (trim((string) ($config['team_drive_id'] ?? '')) !== '') {
            $settings['teamDriveId'] = trim((string) $config['team_drive_id']);
        }

        $folder = trim((string) ($config['folder'] ?? ''), '/');

        return new GoogleDriveFiles($service, $folder !== '' ? $folder . '/' : null, $settings);
    }
}
