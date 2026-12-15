<?php

use Elcreator\aMount\Drivers\Adapters\CosFiles;
use Elcreator\aMount\Drivers\Adapters\GoogleDriveBatch;
use Elcreator\aMount\Drivers\Adapters\GoogleDriveFiles;
use Elcreator\aMount\Drivers\Adapters\GoogleDriveService;
use Elcreator\aMount\Drivers\Adapters\OneDriveFiles;
use Elcreator\aMount\Drivers\Adapters\QiniuFiles;
use Elcreator\aMount\Drivers\Adapters\SftpFiles;
use Elcreator\aMount\Drivers\GoogleDriveDriver;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\PhpseclibV3\ConnectionProvider;
use League\Flysystem\UnableToListContents;
use Psr\Http\Message\RequestInterface;

/**
 * What our adapters make of each store's answers. The stores are faked at the HTTP client or the
 * SDK; a driver whose package is not installed is skipped (packages are optional).
 */
function amountAdapter(string $class, string $package): void
{
    class_exists($class) || test()->markTestSkipped($package . ' is not installed.');
}

/** @return string[] "path" or "path/" for a folder, sorted */
function amountListed(FilesystemAdapter $adapter, string $path, bool $deep = true): array
{
    $found = [];

    foreach ($adapter->listContents($path, $deep) as $item) {
        $found[] = $item->path() . ($item->isDir() ? '/' : '');
    }

    sort($found);

    return $found;
}

// --- OneDrive -----------------------------------------------------------------------------

/** Microsoft Graph with these items, parent paths percent-encoded as Graph documents them. */
function amountOneDrive(array $tree, ?string $refused = null, int $download = 200): OneDriveFiles
{
    $answer = function (RequestInterface $request) use ($tree, $refused, $download) {
        $json = static fn (int $status, array $body) => Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));
        $path = rawurldecode($request->getUri()->getPath());

        if ($request->getUri()->getHost() === 'files.test' && $download === 0) {
            return Create::rejectionFor(new GuzzleHttp\Exception\ConnectException('cURL error 28: timed out for ' . $request->getUri(), $request));
        }

        if ($request->getUri()->getHost() === 'files.test') {
            return Create::promiseFor(new Response($download, [], $tree[substr($path, 1)] ?? ''));
        }

        $item = static function (string $p) use ($tree): array {
            $parent = dirname($p) === '.' ? '' : '/' . implode('/', array_map('rawurlencode', explode('/', dirname($p))));
            $one = ['id' => md5($p), 'name' => basename($p), 'size' => strlen((string) $tree[$p]), 'lastModifiedDateTime' => '2025-01-02T03:04:05Z', 'parentReference' => ['path' => '/drive/root:' . $parent]];

            return $one + ($tree[$p] === null ? ['folder' => ['childCount' => 1]]
                : ['file' => ['mimeType' => 'text/plain'], '@microsoft.graph.downloadUrl' => 'https://files.test/' . implode('/', array_map('rawurlencode', explode('/', $p))) . '?tempauth=secret']);
        };

        preg_match('~/me/drive/root(?::/(.*?))?(:?/children)?$~', $path, $m);
        $at = $m[1] ?? '';
        $children = !empty($m[2]);

        if ($at === $refused && $children) {
            return $json(403, ['error' => ['code' => 'accessDenied', 'message' => 'Access denied']]);
        }

        if ($at !== '' && !array_key_exists($at, $tree)) {
            return $json(404, ['error' => ['code' => 'itemNotFound', 'message' => 'Not here']]);
        }

        return $children
            ? $json(200, ['value' => array_map($item, array_values(array_filter(array_keys($tree), static fn ($p) => (dirname($p) === '.' ? '' : dirname($p)) === $at)))])
            : $json(200, $item($at));
    };

    $http = new Client(['handler' => HandlerStack::create($answer), 'base_uri' => 'https://graph.test/']);

    $graph = new class ($http) extends Microsoft\Graph\Graph {
        public function __construct(private Client $http)
        {
            parent::__construct();
            $this->setAccessToken('token');
        }

        public function createRequest($requestType, $endpoint)
        {
            return new class ($this->http, $requestType, $endpoint) extends Microsoft\Graph\Http\GraphRequest {
                public function __construct(private Client $http, string $type, string $endpoint)
                {
                    parent::__construct($type, $endpoint, 'token', 'https://graph.test/', 'v1.0');
                }

                protected function createGuzzleClient()
                {
                    return $this->http;
                }
            };
        }

        public function createCollectionRequest($requestType, $endpoint)
        {
            return new class ($this->http, $requestType, $endpoint) extends Microsoft\Graph\Http\GraphCollectionRequest {
                public function __construct(private Client $http, string $type, string $endpoint)
                {
                    parent::__construct($type, $endpoint, 'token', 'https://graph.test/', 'v1.0');
                }

                protected function createGuzzleClient()
                {
                    return $this->http;
                }
            };
        }
    };

    return new OneDriveFiles($graph, 'drive', ['directory_type' => 'me', 'http' => $http]);
}

const AMOUNT_ONEDRIVE = ['Site' => null, 'Site/a.txt' => 'AAA', 'Site/My Photos #1' => null, 'Site/My Photos #1/100% б.txt' => 'BBBB', 'Site/My Photos #1/2025' => null, 'Site/Empty' => null];

it('tells OneDrive folders from files and lists them under their real names', function () {
    amountAdapter(Justus\FlysystemOneDrive\OneDriveAdapter::class, 'justus/flysystem-onedrive');
    $drive = amountOneDrive(AMOUNT_ONEDRIVE);

    expect($drive->fileExists('Site'))->toBeFalse()->and($drive->directoryExists('Site'))->toBeTrue()
        ->and($drive->fileExists('Site/a.txt'))->toBeTrue()->and($drive->directoryExists('Site/a.txt'))->toBeFalse()
        ->and($drive->fileExists('nowhere'))->toBeFalse()->and($drive->directoryExists('nowhere'))->toBeFalse()
        ->and(amountListed($drive, 'Site'))->toBe(['Site/Empty/', 'Site/My Photos #1/', 'Site/My Photos #1/100% б.txt', 'Site/My Photos #1/2025/', 'Site/a.txt'])
        ->and(amountListed($drive, '', false))->toBe(['Site/'])
        ->and(stream_get_contents($drive->readStream('Site/My Photos #1/100% б.txt')))->toBe('BBBB');
});

it('fails when OneDrive refuses to list a folder', function () {
    amountAdapter(Justus\FlysystemOneDrive\OneDriveAdapter::class, 'justus/flysystem-onedrive');

    expect(fn () => amountListed(amountOneDrive(AMOUNT_ONEDRIVE, 'Site/My Photos #1'), 'Site'))->toThrow(UnableToListContents::class);
});

it('does not repeat the download address, a key by itself, when OneDrive fails', function (int $status, string $reason) {
    amountAdapter(Justus\FlysystemOneDrive\OneDriveAdapter::class, 'justus/flysystem-onedrive');

    try {
        amountOneDrive(AMOUNT_ONEDRIVE, null, $status)->readStream('Site/a.txt');
        $this->fail('The download was refused.');
    } catch (League\Flysystem\UnableToReadFile $e) {
        expect($e->getMessage())->toContain($reason)->not->toContain('tempauth')->and($e->getPrevious())->toBeNull();
    }
})->with([[503, '503'], [0, 'connection']]);

it('names files with spaces and signs rightly in an OneDrive upload', function () {
    amountAdapter(Justus\FlysystemOneDrive\OneDriveAdapter::class, 'justus/flysystem-onedrive');
    $drive = amountOneDrive(AMOUNT_ONEDRIVE);

    expect($drive->getUrlToPath('My Photos #1/100% б.txt'))->toBe('/me/drive/root:/My%20Photos%20%231/100%25%20%D0%B1.txt')
        ->and($drive->getUrlToPath(''))->toBe('/me/drive/root')->and($drive->getUrlToPath('.'))->toBe('/me/drive/root');
});

// --- Google Drive -------------------------------------------------------------------------

/**
 * Google Drive with these files: id => [name, parent id, MIME type, contents].
 *
 * @param Closure(string $query): ?array $refuse the error for a request, or null to answer it
 */
function amountGoogleDrive(array $files, ?Closure $refuse = null): GoogleDriveFiles
{
    $folder = 'application/vnd.google-apps.folder';
    $file = static function (string $id) use ($files, $folder): array {
        [$name, $parent, $mime, $bytes] = ($files + ['root' => ['My Drive', '', $folder, null]])[$id] + [3 => null];
        $native = str_starts_with($mime, 'application/vnd.google-apps.');

        return ['id' => $id, 'name' => $name, 'mimeType' => $mime, 'parents' => [$parent], 'modifiedTime' => '2025-01-02T03:04:05Z'] + ($native ? [] : ['size' => (string) strlen((string) $bytes)]);
    };
    $answer = static function (string $uri) use ($files, $file, $refuse): array {
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $q = (string) ($query['q'] ?? '');

        if ($refuse !== null && ($error = $refuse($q)) !== null) {
            return [$error['code'], json_encode(['error' => $error])];
        }

        if (preg_match('~/files/([^/?]+)/export~', $uri, $m)) {
            return [200, 'exported as ' . $query['mimeType']];
        }

        if (preg_match('~/files/([^/?]+)~', $uri, $m)) {
            return isset($files[$m[1]]) || $m[1] === 'root' ? [200, json_encode($file($m[1]))] : [404, json_encode(['error' => ['code' => 404, 'message' => 'File not found']])];
        }

        $hits = array_filter(array_map($file, array_map('strval', array_keys($files))), static function (array $f) use ($q): bool {
            return !(preg_match_all('~["\']([^"\']+)["\'] in parents~', $q, $m) && !in_array($f['parents'][0], $m[1], true))
                && !(preg_match_all('~name ?= ?["\']([^"\']+)["\']~', $q, $m) && !in_array($f['name'], $m[1], true))
                && !(preg_match('~mimeType ?= ?["\']([^"\']+)["\']~', $q, $m) && !str_contains($q, ' or ') && $f['mimeType'] !== $m[1]);
        });

        return [200, json_encode(['files' => array_values($hits)])];
    };

    $client = new Google\Client();
    $client->setAccessToken(['access_token' => 'token', 'expires_in' => 3000, 'created' => time()]);
    $client->setHttpClient(new Client(['http_errors' => false, 'handler' => HandlerStack::create(static function (RequestInterface $request) use ($answer) {
        if (!str_contains((string) $request->getUri(), '/batch')) {
            [$status, $body] = $answer((string) $request->getUri());

            return Create::promiseFor(new Response($status, ['Content-Type' => 'application/json'], $body));
        }

        $out = '';

        foreach (preg_split('~--\S+\r?\n~', (string) $request->getBody()) as $part) {
            if (preg_match('~Content-ID: *<?([^\s>]+)>?~i', $part, $id) && preg_match('~^(?:GET|POST) (\S+) HTTP~m', $part, $uri)) {
                [$status, $body] = $answer($uri[1]);
                $out .= "--part\r\nContent-Type: application/http\r\nContent-ID: response-{$id[1]}\r\n\r\nHTTP/1.1 $status X\r\nContent-Type: application/json\r\n\r\n$body\r\n";
            }
        }

        return Create::promiseFor(new Response(200, ['Content-Type' => 'multipart/mixed; boundary=part'], $out . '--part--'));
    })]));

    return new GoogleDriveFiles(new GoogleDriveService($client));
}

function amountGoogleTree(): array
{
    $folder = 'application/vnd.google-apps.folder';

    return [
        'site' => ['Site', 'root', $folder], 'a' => ['a.txt', 'site', 'text/plain', 'AAA'], 'photos' => ['My Photos', 'site', $folder],
        'b' => ['b.txt', 'photos', 'text/plain', 'BBBB'], 'empty' => ['Empty', 'site', $folder],
        'plan' => ['Plan', 'photos', 'application/vnd.google-apps.document'], 'form' => ['Form', 'photos', 'application/vnd.google-apps.form'],
    ];
}

it('lists a Google Drive tree with its empty folders, and tells a missing one', function () {
    amountAdapter(Masbug\Flysystem\GoogleDriveAdapter::class, 'masbug/flysystem-google-drive-ext');
    $drive = amountGoogleDrive(amountGoogleTree());

    expect(amountListed($drive, 'Site'))->toBe(['Site/Empty/', 'Site/My Photos/', 'Site/My Photos/Form', 'Site/My Photos/Plan', 'Site/My Photos/b.txt', 'Site/a.txt'])
        ->and($drive->fileExists('Site'))->toBeFalse()->and($drive->fileExists('Site/a.txt'))->toBeTrue()
        ->and($drive->fileExists('Site/nowhere.txt'))->toBeFalse();
});

it('fails when Google Drive refuses a part of a listing instead of leaving it out', function () {
    amountAdapter(Masbug\Flysystem\GoogleDriveAdapter::class, 'masbug/flysystem-google-drive-ext');
    $error = ['code' => 403, 'message' => 'The user does not have access.', 'errors' => [['reason' => 'forbidden', 'message' => 'The user does not have access.']]];
    $part = amountGoogleDrive(amountGoogleTree(), static fn (string $q) => str_contains($q, '"photos" in parents') || str_contains($q, "'photos' in parents") ? $error : null);

    expect(fn () => amountListed($part, 'Site'))->toThrow(UnableToListContents::class, 'does not have access');
});

it('asks Google Drive again when it is told to slow down', function (int $refusals, bool $listed) {
    amountAdapter(Masbug\Flysystem\GoogleDriveAdapter::class, 'masbug/flysystem-google-drive-ext');
    $waits = [];
    GoogleDriveBatch::$sleep = static function (int $seconds) use (&$waits) {
        $waits[] = $seconds;
    };
    $error = ['code' => 403, 'message' => 'Rate limit exceeded.', 'errors' => [['reason' => 'userRateLimitExceeded', 'message' => 'Rate limit exceeded.']]];
    $drive = amountGoogleDrive(amountGoogleTree(), static function (string $q) use (&$refusals, $error) {
        return str_contains($q, 'photos') && $refusals-- > 0 ? $error : null;
    });

    try {
        $listed ? expect(amountListed($drive, 'Site'))->toContain('Site/My Photos/b.txt')
            : expect(fn () => amountListed($drive, 'Site'))->toThrow(UnableToListContents::class, 'Rate limit exceeded.');
        expect($waits)->toBe([1, 2]);
    } finally {
        GoogleDriveBatch::$sleep = null;
    }
})->with([[2, true], [99, false]]);

it('exports a Google document, and says when there is nothing to export', function () {
    amountAdapter(Masbug\Flysystem\GoogleDriveAdapter::class, 'masbug/flysystem-google-drive-ext');
    $drive = amountGoogleDrive(amountGoogleTree());

    expect(stream_get_contents($drive->readStream('Site/My Photos/Plan')))->toBe('exported as ' . GoogleDriveDriver::EXPORTS['application/vnd.google-apps.document'][1])
        ->and(fn () => $drive->readStream('Site/My Photos/Form'))->toThrow(League\Flysystem\UnableToReadFile::class, 'no file form');
});

// --- The others ---------------------------------------------------------------------------

it('lists a COS folder to the end, below the mount prefix, with empty folders', function () {
    amountAdapter(Overtrue\Flysystem\Cos\CosAdapter::class, 'overtrue/flysystem-cos');
    $cos = new class (['prefix' => 'base']) extends CosFiles {
        public array $asked = [];

        protected function page(array $query): array
        {
            $this->asked[] = $query['marker'];
            $one = static fn (string $key, int $size) => ['Key' => $key, 'Size' => (string) $size, 'LastModified' => '2025-01-02T03:04:05.000Z'];

            return $query['marker'] === ''
                ? ['IsTruncated' => 'true', 'Contents' => [$one('base/Site/', 0), $one('base/Site/Empty/', 0)]]
                // One object comes as itself, not in a list.
                : ['IsTruncated' => 'false', 'Contents' => $one('base/Site/Full/f.txt', 1)];
        }
    };

    expect(amountListed($cos, 'Site'))->toBe(['Site/Empty/', 'Site/Full/f.txt'])->and($cos->asked)->toBe(['', 'base/Site/Empty/']);
});

it('lists a Qiniu folder to the end without its neighbours, and fails when refused', function () {
    amountAdapter(Overtrue\Flysystem\Qiniu\QiniuAdapter::class, 'overtrue/flysystem-qiniu');
    $qiniu = new class ('key', 'secret', 'bucket', 'files.test') extends QiniuFiles {
        public array $asked = [];

        public bool $refuse = false;

        protected function page(string $prefix, ?string $marker, ?string $delimiter): array
        {
            $this->asked[] = [$prefix, $marker];

            return $this->refuse ? [null, new Exception()] : [$marker === null
                ? ['marker' => 'next', 'items' => [['key' => 'Site/', 'fsize' => 0], ['key' => 'Site/Empty/', 'fsize' => 0]]]
                : ['items' => [['key' => 'Site/f.txt', 'fsize' => 1, 'putTime' => 17000000000000000]]], null];
        }
    };

    expect(amountListed($qiniu, 'Site'))->toBe(['Site/Empty/', 'Site/f.txt'])->and($qiniu->asked)->toBe([['Site/', null], ['Site/', 'next']]);

    $qiniu->refuse = true;
    expect(fn () => amountListed($qiniu, 'Site'))->toThrow(UnableToListContents::class);
});

it('does not take an SFTP folder that cannot be opened for an empty one', function (mixed $answer, bool $fails) {
    amountAdapter(League\Flysystem\PhpseclibV3\SftpAdapter::class, 'league/flysystem-sftp-v3');
    $sftp = new SftpFiles(new class ($answer) implements ConnectionProvider {
        public function __construct(private mixed $answer)
        {
        }

        public function provideConnection(): phpseclib3\Net\SFTP
        {
            return new class ($this->answer) extends phpseclib3\Net\SFTP {
                public function __construct(private mixed $answer)
                {
                }

                public function __destruct()
                {
                }

                public function rawlist($dir = '.', $recursive = false)
                {
                    return $this->answer;
                }

                public function is_dir($path)
                {
                    return true;
                }
            };
        }
    }, '/home');

    $fails
        ? expect(fn () => amountListed($sftp, 'closed'))->toThrow(UnableToListContents::class)
        : expect(amountListed($sftp, 'closed'))->toBe([]);
})->with(['refused' => [false, true], 'empty' => [[], false]]);
