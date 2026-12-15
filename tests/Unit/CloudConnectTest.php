<?php

use Elcreator\aMount\Cloud\Apps;
use Elcreator\aMount\Cloud\Grants;
use Elcreator\aMount\Cloud\OAuth;
use Elcreator\aMount\Computer\Connect;
use Elcreator\aMount\Drivers\Drivers;
use Elcreator\aMount\Drivers\GoogleDriveDriver;
use Elcreator\aMount\Drivers\OAuthToken;
use Elcreator\aMount\Http\Controllers\BootstrapController;
use Elcreator\aMount\Http\Controllers\ConnectController;
use Elcreator\aMount\Listeners\Cleanup;
use Elcreator\aMount\Listeners\ConnectReturn;
use Elcreator\aMount\Models\Mount;
use Elcreator\aMount\Services\Actor;
use Elcreator\aMount\Services\AmountException;
use Elcreator\aMount\Services\Mounts;
use Elcreator\aMount\Support\Vault;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

/**
 * Connecting Google Drive, OneDrive and Dropbox without keys: a folder shared with the site's
 * service account, or the "Connect" button. The providers are faked at the HTTP client.
 */

const CC_MODULE = '/manager/modules/abc123';

function ccHttp(array $answers, array &$sent = []): HttpClient
{
    $stack = HandlerStack::create(new MockHandler(array_map(
        static fn ($a) => $a instanceof Response ? $a : new Response(200, ['Content-Type' => 'application/json'], json_encode($a)),
        $answers
    )));
    $stack->push(Middleware::history($sent));

    return new HttpClient(['handler' => $stack, 'http_errors' => false]);
}

/** @return array<string, string> the form a provider was sent */
function ccForm(array $sent, int $i = 0): array
{
    parse_str((string) $sent[$i]['request']->getBody(), $form);

    return $form;
}

function ccRequest(string $path, array $query = [], string $method = 'GET'): Request
{
    return Request::create('https://cms.example.com' . CC_MODULE . $path, $method, $query);
}

function ccRobotJson(string $email): string
{
    return json_encode(['type' => 'service_account', 'project_id' => 'p', 'private_key_id' => 'k1', 'client_id' => '1', 'extra' => 'dropped',
        'private_key' => "-----BEGIN PRIVATE KEY-----\nSECRETKEY\n-----END PRIVATE KEY-----\n", 'client_email' => $email]);
}

/** Logs the manager in. */
function ccActor(int $id): Actor
{
    AmountTestCore::$loginUserId = amountUser($id);

    return Actor::current();
}

function ccNeeds(string $driver): void
{
    Drivers::get($driver)->available() || test()->markTestSkipped($driver . ' package not installed');
}

/** @return array<string, string> the fields refused */
function ccErrors(callable $call): array
{
    try {
        $call();
    } catch (AmountException $e) {
        return $e->toArray()['errors'] ?? ['_' => $e->getMessage()];
    }

    return [];
}

/** Press "Connect" and come back allowed. @return string where the browser ends */
function ccRoundTrip(array $start, array $answers, array &$sent = []): string
{
    $controller = new ConnectController();
    parse_str((string) parse_url($controller->start(ccRequest('/connect/start', $start))->getTargetUrl(), PHP_URL_QUERY), $q);
    OAuth::$http = ccHttp($answers, $sent);

    return $controller->callback(ccRequest('/connect/callback', ['code' => 'c1', 'state' => $q['state'] ?? '']))->getTargetUrl();
}

beforeEach(function () {
    amountReset();
    Container::getInstance()->instance('cache', new Repository(new ArrayStore()));
    Facade::clearResolvedInstance('cache');
    $_SESSION = [];
});

afterEach(function () {
    OAuth::$http = OAuthToken::$http = GoogleDriveDriver::$http = null;
    Container::getInstance()->forgetInstance('cache');
    Facade::clearResolvedInstance('cache');
    $_SESSION = [];
});

// --- The folder link -------------------------------------------------------------------------

it('finds the folder in what "Copy link" gives, and in nothing else', function (string $link, string $id) {
    expect(GoogleDriveDriver::folderId($link))->toBe($id);
})->with([
    ['https://drive.google.com/drive/folders/1AbC_def-GHIjklMNO?usp=sharing', '1AbC_def-GHIjklMNO'],
    ['https://drive.google.com/drive/u/0/folders/1AbC_def-GHIjklMNO', '1AbC_def-GHIjklMNO'],
    [' https://drive.google.com/open?id=1AbC_def-GHIjklMNO&usp=drive_fs ', '1AbC_def-GHIjklMNO'],
    ['1AbC_def-GHIjklMNO', '1AbC_def-GHIjklMNO'],
    ['https://drive.google.com/file/d/1AbC_def-GHIjklMNO/view', ''],
    ['https://evil.example/drive/folders/1AbC_def-GHIjklMNO', ''],
    ["1AbC_def-GHIjklMNO' or name='x", ''],
    ['My folder', ''],
]);

// --- Service accounts ------------------------------------------------------------------------

it('keeps a service account encrypted and closed to managers until it is opened', function () {
    $email = Apps::saveRobot(ccRobotJson('site@p.iam.gserviceaccount.com'), '');
    $stored = (string) DB::table('amount_state')->where('key', 'like', 'robot%')->value('value');

    expect($stored)->not->toContain('SECRETKEY')->and($stored)->not->toContain($email)
        ->and(Apps::robotFor(5, false))->toBeNull()
        ->and(Apps::robotFor(1, true))->toBe($email)
        ->and(Apps::robotKey($email, 5, false))->toBeNull()
        ->and(Apps::robotKey($email, 1, true))->toHaveKey('private_key')
        ->and(Apps::robotKey($email, 1, true))->not->toHaveKey('extra')
        ->and(json_encode(Apps::describe()))->not->toContain('SECRETKEY');
});

it('gives a manager their own service account before the common one, and nobody else', function () {
    Apps::saveRobot(ccRobotJson('all@p.iam.gserviceaccount.com'), 'all');
    Apps::saveRobot(ccRobotJson('five@p.iam.gserviceaccount.com'), 'user', 5);

    expect(Apps::robotFor(5, false))->toBe('five@p.iam.gserviceaccount.com')
        ->and(Apps::robotFor(6, false))->toBe('all@p.iam.gserviceaccount.com')
        ->and(Apps::robotKey('five@p.iam.gserviceaccount.com', 6, false))->toBeNull()
        ->and(Apps::robotKey('five@p.iam.gserviceaccount.com', 1, true))->toBeNull('an administrator is not let in either')
        ->and(Apps::forManager(5, false))->toMatchArray(['robot_shared' => false])
        ->and(Apps::forManager(6, false))->toMatchArray(['robot_shared' => true]);
});

it('refuses what is not a service account key', function (string $json) {
    expect(ccErrors(fn () => Apps::saveRobot($json, 'all')))->toHaveKey('json');
})->with(['', '{}', '{"type":"authorized_user","client_email":"a@b.example","private_key":"PRIVATE KEY"}', '/etc/passwd']);

it('connects a shared folder with a link alone, with the address the server chose', function () {
    Apps::saveRobot(ccRobotJson('five@p.iam.gserviceaccount.com'), 'user', 5);
    Apps::saveRobot(ccRobotJson('six@p.iam.gserviceaccount.com'), 'user', 6);
    $mounts = new Mounts(ccActor(5));
    ccNeeds('gdrive');

    expect(ccErrors(fn () => $mounts->create(['name' => 'D', 'driver' => 'gdrive', 'config' => ['auth' => 'robot']])))->toHaveKey('folder_link')
        ->and(ccErrors(fn () => $mounts->create(['name' => 'D', 'driver' => 'gdrive', 'config' => ['auth' => 'robot', 'folder_link' => 'my folder']])))->toHaveKey('folder_link');

    $mount = $mounts->create(['name' => 'D', 'driver' => 'gdrive', 'config' => ['auth' => 'robot', 'folder_link' => '1AbC_def-GHIjklMNO', 'robot' => 'six@p.iam.gserviceaccount.com']]);

    expect($mount->credentials()['robot'])->toBe('five@p.iam.gserviceaccount.com')
        ->and($mount->filesystem())->toBeInstanceOf(League\Flysystem\Filesystem::class);

    // Taken away from the manager: the mount stops, whatever it has stored.
    Apps::saveRobot(ccRobotJson('five@p.iam.gserviceaccount.com'), 'user', 6);
    expect(fn () => $mount->filesystem())->toThrow(RuntimeException::class, 'no longer available');
});

it('says that no service account is set up instead of asking for keys', function () {
    ccNeeds('gdrive');
    expect(ccErrors(fn () => (new Mounts(ccActor(5)))->create(['name' => 'D', 'driver' => 'gdrive', 'config' => ['auth' => 'robot', 'folder_link' => '1AbC_def-GHIjklMNO']])))->toHaveKey('auth');
});

// --- Leaving and coming back -----------------------------------------------------------------

it('asks each provider for one folder, and for the whole OneDrive only when told to', function () {
    $client = ['client_id' => 'id', 'client_secret' => 's', 'tenant' => 'common'];
    $query = static function (string $driver, string $access = '') use ($client): array {
        $url = OAuth::authorizeUrl($driver, $client, 'https://cms.example.com/amount/connect-return', 'st', 'ch', $access);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return $q + ['url' => strtok($url, '?')];
    };

    expect($query('gdrive'))->toMatchArray(['url' => 'https://accounts.google.com/o/oauth2/v2/auth', 'scope' => 'https://www.googleapis.com/auth/drive.file',
        'access_type' => 'offline', 'prompt' => 'consent', 'code_challenge' => 'ch', 'code_challenge_method' => 'S256', 'response_type' => 'code'])
        ->and($query('onedrive', 'app_folder')['scope'])->toBe('Files.ReadWrite.AppFolder offline_access')
        ->and($query('onedrive')['scope'])->toBe('Files.ReadWrite.AppFolder offline_access')
        ->and($query('onedrive', 'full')['scope'])->toBe('Files.ReadWrite.All offline_access')
        ->and($query('dropbox'))->toMatchArray(['url' => 'https://www.dropbox.com/oauth2/authorize', 'token_access_type' => 'offline'])
        ->and($query('dropbox'))->not->toHaveKey('scope');
});

it('comes back through one fixed address that forwards to this site only', function () {
    $state = OAuth::state('rnd', CC_MODULE . '/connect/callback');

    expect(OAuth::redirectUri('https://cms.example.com'))->toEndWith('/amount/connect-return')->not->toContain('?')
        ->and(OAuth::returnTarget(['code' => 'c', 'state' => $state, 'evil' => 'x']))->toBe(CC_MODULE . '/connect/callback?' . http_build_query(['code' => 'c', 'state' => $state]))
        ->and(ConnectReturn::page('/amount/connect-return?code=c', ['code' => 'c', 'state' => $state])[0])->toBe(200)
        ->and(ConnectReturn::page('/amount/connect-return', [])[0])->toBe(400);

    foreach (['https://evil.example/connect/callback', '//evil.example/connect/callback', '/manager/../x/connect/callback', '/manager/files', "/a/connect/callback\n"] as $bad) {
        expect(OAuth::returnTarget(['code' => 'c', 'state' => OAuth::state('rnd', $bad)]))->toBeNull();
    }
});

it('keeps what was allowed for the form, and gives it to the mount when that is saved', function () {
    ccNeeds('onedrive');
    Apps::saveClient('onedrive', 'app-1', 'app-secret');
    $mounts = new Mounts(ccActor(5));
    $form = ['name' => 'One', 'driver' => 'onedrive', 'config' => ['connection' => 'connect', 'access' => 'app_folder', 'granted_for' => 'app-1', 'granted_access' => 'app_folder']];

    expect(ccErrors(fn () => $mounts->create($form)))->toHaveKey('connection');

    $sent = [];
    $back = ccRoundTrip(['driver' => 'onedrive'], [['access_token' => 'a', 'refresh_token' => 'r1', 'scope' => 'https://graph.microsoft.com/Files.ReadWrite.AppFolder']], $sent);

    expect($back)->toContain('connect=ok')->toContain('driver=onedrive')->not->toContain('r1')
        ->and(ccForm($sent))->toMatchArray(['grant_type' => 'authorization_code', 'code' => 'c1', 'client_id' => 'app-1', 'client_secret' => 'app-secret', 'redirect_uri' => OAuth::redirectUri('https://cms.example.com')])
        ->and(Connect::challenge(ccForm($sent)['code_verifier']))->not->toBe('')
        ->and(Grants::pending(5))->toBe(['onedrive' => 'app_folder'])->and(Grants::pending(6))->toBe([])
        ->and((string) DB::table('amount_state')->where('key', 'grant_onedrive_5')->value('value'))->not->toContain('r1');

    // Allowed for the folder, so the whole drive has to be asked for anew.
    expect(ccErrors(fn () => $mounts->create(['config' => ['connection' => 'connect', 'access' => 'full']] + $form)))->toHaveKey('connection');

    $mount = $mounts->create($form);
    expect($mount->credentials())->toMatchArray(['refresh_token' => 'r1', 'granted_for' => 'app-1', 'granted_access' => 'app_folder'])
        ->and(Grants::pending(5))->toBe([])
        ->and($mounts->present($mount))->toMatchArray(['connected' => true])
        ->and(json_encode($mounts->present($mount)))->not->toContain('"r1"');

    // Another app was entered since: its client cannot use the old token.
    Apps::saveClient('onedrive', 'app-2', 'other');
    expect($mounts->present($mount)['connected'])->toBeFalse();
});

it('connects a new mount to the whole OneDrive when that was chosen and allowed', function () {
    ccNeeds('onedrive');
    Apps::saveClient('onedrive', 'app-1', 'app-secret');
    $mounts = new Mounts(ccActor(5));
    ccRoundTrip(['driver' => 'onedrive', 'access' => 'full'], [['access_token' => 'a', 'refresh_token' => 'r1', 'scope' => 'Files.ReadWrite.All']]);

    // The form opens with what was allowed, so that is what it sends.
    expect(json_decode((string) (new BootstrapController())->show()->getContent(), true)['cloud']['granted'])->toBe(['onedrive' => 'full']);
    $mount = $mounts->create(['name' => 'One', 'driver' => 'onedrive', 'config' => ['connection' => 'connect', 'access' => 'full']]);

    $sent = [];
    OAuthToken::$http = ccHttp([['access_token' => 'a']], $sent);
    $mount->filesystem();
    expect(ccForm($sent)['scope'])->toBe('Files.ReadWrite.All offline_access');
});

it('makes aMount\'s own folder on Google Drive, and finds it again when connecting anew', function () {
    ccNeeds('gdrive');
    Apps::saveClient('gdrive', 'g-app', 'g-secret');
    $mounts = new Mounts(ccActor(5));
    $token = ['access_token' => 'at', 'refresh_token' => 'gr1', 'scope' => 'https://www.googleapis.com/auth/drive.file'];
    $sent = [];
    ccRoundTrip(['driver' => 'gdrive'], [$token, ['id' => 'folder-1']], $sent);

    expect($sent[1]['request']->getHeaderLine('Authorization'))->toBe('Bearer at')
        ->and(json_decode((string) $sent[1]['request']->getBody(), true))->toBe(['name' => 'aMount', 'mimeType' => 'application/vnd.google-apps.folder']);

    // Pressed twice before saving: still one folder.
    ccRoundTrip(['driver' => 'gdrive'], [$token, ['id' => 'folder-1', 'trashed' => false]]);

    $mount = $mounts->create(['name' => 'G', 'driver' => 'gdrive', 'config' => ['auth' => 'connect']]);
    expect($mount->credentials())->toMatchArray(['folder_id' => 'folder-1', 'refresh_token' => 'gr1']);

    $sent = [];
    $back = ccRoundTrip(['driver' => 'gdrive', 'mount' => $mount->uuid], [['refresh_token' => 'gr2'] + $token, ['id' => 'folder-1', 'trashed' => false]], $sent);
    expect($back)->toContain('connect=ok')->and($sent)->toHaveCount(2)
        ->and($mount->fresh()->credentials())->toMatchArray(['folder_id' => 'folder-1', 'refresh_token' => 'gr2'])
        ->and(Grants::pending(5))->toBe([]);

    // In the bin, or another person's drive: a new one.
    ccRoundTrip(['driver' => 'gdrive', 'mount' => $mount->uuid], [$token, ['id' => 'folder-1', 'trashed' => true], ['id' => 'folder-2']]);
    expect($mount->fresh()->credentials()['folder_id'])->toBe('folder-2');
});

it('leaves a working connection alone when the new one is refused, forged or late', function () {
    ccNeeds('dropbox');
    Apps::saveClient('dropbox', 'key', 'secret');
    $mounts = new Mounts(ccActor(5));
    ccRoundTrip(['driver' => 'dropbox'], [['access_token' => 'a', 'refresh_token' => 'good']]);
    $mount = $mounts->create(['name' => 'Box', 'driver' => 'dropbox', 'config' => ['connection' => 'connect']]);
    $start = ['driver' => 'dropbox', 'mount' => $mount->uuid];
    $controller = new ConnectController();
    OAuth::$http = ccHttp([]); // any request would fail the test

    $controller->start(ccRequest('/connect/start', $start));
    $state = $_SESSION['amount_connect']['state'];
    expect($controller->callback(ccRequest('/connect/callback', ['error' => 'access_denied', 'state' => $state]))->getTargetUrl())->toContain('connect=failed');
    // The state worked once.
    expect($controller->callback(ccRequest('/connect/callback', ['code' => 'c', 'state' => $state]))->getTargetUrl())->toContain('connect=failed');

    $controller->start(ccRequest('/connect/start', $start));
    expect($controller->callback(ccRequest('/connect/callback', ['code' => 'c', 'state' => 'forged']))->getTargetUrl())->toContain('connect=failed');

    $controller->start(ccRequest('/connect/start', $start));
    $_SESSION['amount_connect']['at'] -= Connect::PENDING_TTL + 1;
    expect($controller->callback(ccRequest('/connect/callback', ['code' => 'c', 'state' => $_SESSION['amount_connect']['state']]))->getTargetUrl())->toContain('connect=failed');

    expect(ccRoundTrip($start, [new Response(400, [], '{"error":"invalid_grant"}')]))->toContain('connect=failed')
        ->and(ccRoundTrip($start, [['access_token' => 'a']]))->toContain('connect=failed')
        ->and($mount->fresh()->credentials()['refresh_token'])->toBe('good');
});

it('does not connect a mount of somebody else, or when a permission was unticked', function () {
    ccNeeds('gdrive');
    Apps::saveClient('gdrive', 'g-app', 'g-secret');
    ccActor(5);
    $mount = amountMount(5);
    $mount->forceFill(['driver' => 'gdrive'])->save();
    ccActor(6);

    expect((new ConnectController())->start(ccRequest('/connect/start', ['driver' => 'gdrive', 'mount' => $mount->uuid]))->getTargetUrl())->toContain('connect=failed')
        ->and($_SESSION)->toBe([])
        ->and(ccRoundTrip(['driver' => 'gdrive'], [['access_token' => 'a', 'refresh_token' => 'r', 'scope' => 'openid']]))->toContain('connect=failed')
        ->and(Grants::pending(6))->toBe([]);
});

it('forgets what a deleted manager allowed', function () {
    Grants::put(5, 'dropbox', ['refresh_token' => 'x']);
    amountUser(5);
    (new Cleanup())->deleteUser(5);

    expect(Grants::pending(5))->toBe([]);
});

// --- Renewed tokens --------------------------------------------------------------------------

it('keeps the newest refresh token Microsoft sends, and falls back to the given one', function () {
    $sent = [];
    OAuthToken::$http = ccHttp([
        ['access_token' => 'a1', 'refresh_token' => 'r2'], ['access_token' => 'a2', 'refresh_token' => 'r3'],
        ['error' => 'invalid_grant'], ['access_token' => 'a3'], ['error' => 'invalid_grant'], ['error' => 'invalid_grant', 'error_description' => 'expired'],
    ], $sent);
    $ask = static function (): string {
        OAuthToken::forget('id|r1', 'https://token.test');

        return OAuthToken::get('id|r1', 'https://token.test', ['grant_type' => 'refresh_token', 'refresh_token' => 'r1']);
    };

    expect($ask())->toBe('a1')
        ->and(OAuthToken::get('id|r1', 'https://token.test', ['refresh_token' => 'r1']))->toBe('a1')->and($sent)->toHaveCount(1)
        ->and($ask())->toBe('a2')
        ->and($ask())->toBe('a3')
        ->and(array_map(static fn (int $i) => ccForm($sent, $i)['refresh_token'], [0, 1, 2, 3]))->toBe(['r1', 'r2', 'r3', 'r1'])
        ->and((string) DB::table('amount_state')->where('key', 'like', 'renewed%')->value('value'))->not->toContain('r3')
        ->and($ask)->toThrow(RuntimeException::class, 'expired');

    DB::table('amount_state')->where('key', 'like', 'renewed%')->update(['updated_at' => date('Y-m-d H:i:s', time() - (OAuthToken::KEEP_DAYS + 1) * 86400)]);
    OAuthToken::purge();
    expect(Vault::all('renewed_'))->toBe([]);
});

// --- Mounts from before ----------------------------------------------------------------------

it('keeps settings saved before these choices existed exactly as they were', function () {
    $old = [
        'onedrive' => ['tenant' => 'common', 'client_id' => 'i', 'client_secret' => 's', 'refresh_token' => 'r'],
        'dropbox' => ['app_key' => 'i', 'app_secret' => 's', 'refresh_token' => 'r'],
        'gdrive' => ['client_id' => 'i', 'client_secret' => 's', 'refresh_token' => 'r', 'folder' => 'Backups'],
    ];

    foreach ($old as $id => $config) {
        $driver = Drivers::get($id);
        $config += $driver->defaults();
        expect($driver->validate($config))->toBe([])->and($driver->connects($config))->toBeFalse()->and($driver->testsByReading($config))->toBeFalse();
    }

    expect(Drivers::get('onedrive')->defaults())->toMatchArray(['connection' => 'manual', 'access' => 'full'])
        ->and(Drivers::get('onedrive')->describe()['defaults'])->toMatchArray(['connection' => 'connect', 'access' => 'app_folder'])
        ->and(Drivers::get('gdrive')->describe()['defaults'])->toMatchArray(['auth' => 'robot']);

    if (!Drivers::get('onedrive')->available()) {
        return;
    }

    $sent = [];
    OAuthToken::$http = ccHttp([['access_token' => 'a']], $sent);
    Drivers::get('onedrive')->filesystem($old['onedrive']);
    expect(ccForm($sent))->toMatchArray(['scope' => 'https://graph.microsoft.com/.default offline_access', 'refresh_token' => 'r', 'client_id' => 'i']);
});

// --- The administrator's set-up --------------------------------------------------------------

it('lets only an administrator set the apps up, and never shows a secret again', function () {
    $post = static fn (array $in) => ccRequest('/connect/apps/onedrive', $in, 'POST');
    AmountTestCore::$loginUserId = amountUser(4, ['amount', 'amount_manage']);
    expect((new ConnectController())->apps(ccRequest('/connect/apps'))->getStatusCode())->toBe(403)
        ->and((new ConnectController())->addRobot($post(['json' => ccRobotJson('x@p.iam.gserviceaccount.com'), 'access' => 'all']))->getStatusCode())->toBe(403)
        ->and(Apps::describe()['robots'])->toBe([]);

    AmountTestCore::$loginUserId = amountAdmin();
    $controller = new ConnectController();
    $saved = $controller->saveApp($post(['client_id' => 'cid', 'client_secret' => 'very-secret']), 'onedrive');
    $data = json_decode((string) $saved->getContent(), true);

    expect($saved->getStatusCode())->toBe(200)->and((string) $saved->getContent())->not->toContain('very-secret')
        ->and($data['clients']['onedrive'])->toMatchArray(['client_id' => 'cid', 'set' => true, 'tenant' => 'common'])
        ->and($data['redirect_uri'])->toBe(OAuth::redirectUri('https://cms.example.com'))
        ->and(array_column($data['users'], 'id'))->toContain(1, 4);

    // A blank secret keeps the stored one, but not for another client.
    expect($controller->saveApp($post(['client_id' => 'cid', 'tenant' => 'contoso.example']), 'onedrive')->getStatusCode())->toBe(200)
        ->and(Apps::client('onedrive'))->toBe(['client_id' => 'cid', 'client_secret' => 'very-secret', 'tenant' => 'contoso.example'])
        ->and($controller->saveApp($post(['client_id' => 'other']), 'onedrive')->getStatusCode())->toBe(422)
        ->and($controller->saveApp($post(['client_id' => '']), 'onedrive')->getStatusCode())->toBe(200)
        ->and(Apps::client('onedrive'))->toBeNull();
});

it('tells the page which ways in this manager has', function () {
    Apps::saveClient('dropbox', 'k', 's');
    Apps::saveRobot(ccRobotJson('all@p.iam.gserviceaccount.com'), 'all');
    ccActor(5);
    $page = json_decode((string) (new BootstrapController())->show()->getContent(), true);
    $drive = array_column(array_column($page['drivers'], null, 'id')['gdrive']['fields'], null, 'name');

    expect($drive['auth']['options']['robot'])->toStartWith('Share one folder')
        ->and($page['cloud'])->toBe(['connect' => ['dropbox'], 'robot' => 'all@p.iam.gserviceaccount.com', 'robot_shared' => true, 'granted' => []]);
});

it('takes the apps from the configuration first', function () {
    $before = AmountTestCore::config()->get('cms.settings.aMount.apps');
    AmountTestCore::config()->set('cms.settings.aMount.apps', ['gdrive' => ['client_id' => 'env-id', 'client_secret' => 'env-secret'],
        'google_accounts' => [['json' => ccRobotJson('env@p.iam.gserviceaccount.com'), 'access' => 'all']]]);
    Apps::saveClient('gdrive', 'page-id', 'page-secret');

    expect(Apps::client('gdrive')['client_id'])->toBe('env-id')
        ->and(Apps::robotFor(5, false))->toBe('env@p.iam.gserviceaccount.com')
        ->and(Apps::describe()['clients']['gdrive']['source'])->toBe('config');

    AmountTestCore::config()->set('cms.settings.aMount.apps', $before);
});
