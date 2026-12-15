<?php

use Elcreator\aMount\Console\SyncHandler;
use Elcreator\aMount\Drivers\Driver;
use Elcreator\aMount\Drivers\Drivers;
use Elcreator\aMount\Models\Mount;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Queue\SystemQueue;
use Elcreator\aMount\Services\AmountException;
use Elcreator\aMount\Services\Delivery;
use Elcreator\aMount\Services\RemoteTree;
use Elcreator\aMount\Support\Disk;
use Elcreator\aMount\Support\EventLog;
use Elcreator\aMount\Support\Reason;
use EvolutionCMS\Models\SystemCliTask;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;

/**
 * A folder tree on a store must appear on the site as it is: files, empty folders beside them,
 * and later whatever was added. How each store lists its folders is AdapterListingTest's matter.
 */
final class AmountTreeDriver extends Driver
{
    public static bool $whole = true;

    /** @var array<string, string> */
    public static array $exports = [];

    /** @var string[] */
    public static array $markers = [];

    public static ?Closure $adapter = null;

    public function id(): string
    {
        return 'test-tree';
    }

    public function label(): string
    {
        return 'Tree';
    }

    public function group(): string
    {
        return self::GROUP_CLOUD;
    }

    public function packages(): array
    {
        return [];
    }

    public function fields(): array
    {
        return [];
    }

    public function listsWholeTree(): bool
    {
        return self::$whole;
    }

    public function exports(): array
    {
        return self::$exports;
    }

    public function isFolderMarker(array $config, string $path): bool
    {
        return in_array($path, self::$markers, true);
    }

    protected function probeClass(): string
    {
        return stdClass::class;
    }

    protected function adapter(array $config, array $options): FilesystemAdapter
    {
        return (self::$adapter)($config['root']);
    }
}

/** Every path below a site folder, folders with a trailing slash. @return string[] */
function amountTreeAt(string $site): array
{
    $root = amountSitePath($site);
    $found = [];

    if (!is_dir($root)) {
        return [];
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
        $found[] = str_replace('\\', '/', substr($item->getPathname(), strlen($root) + 1)) . ($item->isDir() ? '/' : '');
    }

    sort($found);

    return $found;
}

/** @param array<string, ?string> $tree path => contents, null = a folder */
function amountPut(Mount $mount, array $tree): void
{
    foreach ($tree as $path => $contents) {
        $absolute = amountRemoteRoot($mount) . '/' . $path;
        amountEnsureDir($contents === null ? $absolute : dirname($absolute));
        $contents === null || file_put_contents($absolute, $contents);
    }
}

function amountFetchTree(Mount $mount, string $remote = 'Site', array $options = []): Run
{
    $result = Delivery::for(2)->fetch($mount->uuid, $remote, 'assets/files/cloud', $options + ['recursive' => true, 'on_conflict' => 'skip']);
    $run = Run::query()->where('uuid', $result['run'])->firstOrFail();
    amountDrive($run);

    return $run->refresh();
}

/** A mount whose adapter is the local one changed by $adapter(root). */
function amountTreeMount(Closure $adapter): Mount
{
    AmountTreeDriver::$adapter = $adapter;
    Drivers::register(new AmountTreeDriver());
    $mount = amountMount(2);
    $mount->driver = 'test-tree';
    $mount->save();

    return $mount;
}

const AMOUNT_TREE = ['Site/a.txt' => 'a', 'Site/Empty' => null, 'Site/Full/f.txt' => 'f', 'Site/Deep/EmptyInside' => null, 'Site/Мои фото 2025/кот 1.txt' => 'photo'];
const AMOUNT_TREE_HERE = ['Deep/', 'Deep/EmptyInside/', 'Empty/', 'Full/', 'Full/f.txt', 'a.txt', 'Мои фото 2025/', 'Мои фото 2025/кот 1.txt'];

beforeEach(function () {
    amountReset();
    amountUser(2);
    AmountTreeDriver::$whole = true;
    AmountTreeDriver::$exports = [];
    AmountTreeDriver::$markers = [];
    $this->log = new ArrayObject();
    EventLog::$writer = fn (int $type, string $html) => $this->log->append([$type, $html]);
});

afterEach(function () {
    EventLog::$writer = null;
    Drivers::reset();
});

it('reproduces the tree, empty folders included', function () {
    $mount = amountMount(2);
    amountPut($mount, AMOUNT_TREE);

    $result = Delivery::for(2)->fetch($mount->uuid, 'Site', 'assets/files/cloud', ['recursive' => true]);
    $run = Run::query()->where('uuid', $result['run'])->firstOrFail();
    amountDrive($run);

    expect($result['files'])->toBe(3)->and($result['folders'])->toBe(5)
        ->and($run->refresh()->status)->toBe(Run::DONE)
        ->and(amountTreeAt('assets/files/cloud'))->toBe(AMOUNT_TREE_HERE)
        ->and($this->log)->toHaveCount(0);
});

it('puts a file added later into the folder made for it, and is no failure when nothing is new', function () {
    $mount = amountMount(2);
    amountPut($mount, AMOUNT_TREE);
    amountFetchTree($mount);

    amountPut($mount, ['Site/Empty/new.txt' => 'new', 'Site/Deep/EmptyInside/deep.txt' => 'deep']);
    $second = amountFetchTree($mount);
    $third = amountFetchTree($mount);

    expect($second->status)->toBe(Run::DONE)->and($second->files_done)->toBe(2)
        ->and(file_get_contents(amountSitePath('assets/files/cloud/Empty/new.txt')))->toBe('new')
        ->and(file_get_contents(amountSitePath('assets/files/cloud/Deep/EmptyInside/deep.txt')))->toBe('deep')
        // Everything is here already: asked for, not a failure, not worth a log entry.
        ->and($third->status)->toBe(Run::DONE)->and($third->files_done)->toBe(0)->and($third->files_failed)->toBe(0)
        ->and(array_column(Delivery::for(2)->status($third->uuid)['not_written'], 'kept'))->toBe([true, true, true, true, true])
        ->and($this->log)->toHaveCount(0);
});

it('gives new folders and files the permissions of the CMS settings whatever the umask', function (array $settings, int $parent, int $folder, int $file) {
    AmountTestCore::$config = $settings + AmountTestCore::$config;
    amountEnsureDir(amountSitePath('assets/files'));
    chmod(amountSitePath('assets/files'), $parent);
    $mount = amountMount(2);
    amountPut($mount, AMOUNT_TREE);
    $umask = umask(0077);

    try {
        amountFetchTree($mount);
    } finally {
        umask($umask);
    }

    clearstatcache();

    foreach (['', '/Empty', '/Deep', '/Deep/EmptyInside'] as $path) {
        expect(decoct(fileperms(amountSitePath('assets/files/cloud' . $path)) & 07777))->toBe(decoct($folder), 'folder "' . $path . '"');
    }

    expect(decoct(fileperms(amountSitePath('assets/files/cloud/Full/f.txt')) & 0777))->toBe(decoct($file));
    chmod(amountSitePath('assets/files'), 0775);
})->with([
    'the CMS defaults' => [['new_folder_permissions' => '0755', 'new_file_permissions' => '0644'], 0755, 0755, 0644],
    'opened by the administrator' => [['new_folder_permissions' => '0777', 'new_file_permissions' => '0666'], 0755, 0777, 0666],
    'a parent the group may write to' => [['new_folder_permissions' => '0755', 'new_file_permissions' => '0664'], 0775, 0775, 0664],
    'a setting that would lock PHP out' => [['new_folder_permissions' => '0055', 'new_file_permissions' => 'abc'], 0755, 0775, 0600],
])->skip(PHP_OS_FAMILY === 'Windows', 'Windows has no such permissions.');

it('makes the folders of a tree without a single file, and an empty folder asked for by name', function (string $remote, array $here) {
    $mount = amountMount(2);
    amountPut($mount, ['Site/One' => null, 'Site/Two/Three' => null]);

    $run = amountFetchTree($mount, $remote);

    expect($run->status)->toBe(Run::DONE)
        ->and(is_dir(amountSitePath('assets/files/cloud')))->toBeTrue()
        ->and(amountTreeAt('assets/files/cloud'))->toBe($here);
})->with([['Site', ['One/', 'Two/', 'Two/Three/']], ['Site/One', []]]);

it('makes no empty folder the manager may not add files to, and says which', function () {
    $mount = amountMount(2);
    amountPut($mount, ['Site/a.txt' => 'a', 'Site/secret' => null]);
    amountEnsureDir(amountSitePath('assets/files/cloud'));
    amountRestrict('assets/files/cloud/secret', 9);

    $result = Delivery::for(2)->fetch($mount->uuid, 'Site', 'assets/files/cloud', ['recursive' => true]);
    amountDrive(Run::query()->where('uuid', $result['run'])->first());

    expect($result['skipped'][0]['path'])->toBe('assets/files/cloud/secret')->and($result['skipped_total'])->toBe(1)
        ->and(amountTreeAt('assets/files/cloud'))->toBe(['a.txt']);
});

it('reports a folder that cannot be made because a file is in its place, and fetches the rest', function () {
    $mount = amountMount(2);
    amountPut($mount, ['Site/a.txt' => 'a', 'Site/Empty' => null]);
    amountSite(['assets/files/cloud/Empty' => 'a file']);

    $run = amountFetchTree($mount);
    $status = Delivery::for(2)->status($run->uuid);

    expect($run->status)->toBe(Run::DONE)->and($run->files_done)->toBe(1)
        ->and($status['not_written'][0]['path'])->toBe('assets/files/cloud/Empty')->and($status['not_written'][0]['kept'])->toBeFalse()
        ->and(file_get_contents(amountSitePath('assets/files/cloud/Empty')))->toBe('a file')
        ->and($this->log[0][0])->toBe(EventLog::WARNING)->and($this->log[0][1])->toContain('assets/files/cloud/Empty');
});

it('rebuilds the paths itself for a store whose listed paths cannot be used again', function () {
    // Like WebDAV behind /remote.php/dav: the server's own path comes back in front, and deep listing is unusable.
    $mount = amountTreeMount(static fn (string $root) => new class ($root) extends LocalFilesystemAdapter {
        public function listContents(string $path, bool $deep): iterable
        {
            if ($deep) {
                throw new RuntimeException('not this way');
            }

            foreach (parent::listContents($path, false) as $item) {
                yield $item->withPath('remote.php/dav/files/me/' . $item->path());
            }
        }
    });
    AmountTreeDriver::$whole = false;
    amountPut($mount, AMOUNT_TREE);

    expect(amountFetchTree($mount)->status)->toBe(Run::DONE)->and(amountTreeAt('assets/files/cloud'))->toBe(AMOUNT_TREE_HERE);
});

it('takes folder markers for folders and leaves the neighbours of the folder alone', function () {
    // What object stores return: the folder itself, markers with and without a slash, and by bare prefix `Site2` for `Site`.
    $mount = amountTreeMount(static fn (string $root) => new class ($root) extends LocalFilesystemAdapter {
        public function listContents(string $path, bool $deep): iterable
        {
            yield new FileAttributes('Site/', 0, null, 1);
            yield new FileAttributes('Site/Empty/', 0, null, 1);
            yield new FileAttributes('Site/Marked', 0, null, 1);
            yield new FileAttributes('Site/Both', 0, null, 1);
            yield new DirectoryAttributes('Site/Both');
            yield new FileAttributes('Site/zero.txt', 0, null, 1);
            yield new FileAttributes('Site2/other.txt', 1, null, 1);
            yield new FileAttributes('Sitemap.xml', 1, null, 1);
            yield new FileAttributes('Site/../../evil.txt', 1, null, 1);
        }
    });
    AmountTreeDriver::$markers = ['Site/Marked'];
    amountPut($mount, ['Site/zero.txt' => '']);

    $result = Delivery::for(2)->fetch($mount->uuid, 'Site', 'assets/files/cloud', ['recursive' => true]);
    amountDrive(Run::query()->where('uuid', $result['run'])->first());

    expect(amountTreeAt('assets/files/cloud'))->toBe(['Both/', 'Empty/', 'Marked/', 'zero.txt'])
        ->and($result['skipped_total'])->toBe(1);
});

it('gives a path below a folder, or nothing for what is not below it', function (string $folder, string $path, ?string $rel) {
    expect(RemoteTree::below($folder, $path))->toBe($rel);
})->with([
    ['Site', 'Site/a/b.txt', 'a/b.txt'], ['Site', 'Site', null], ['Site', 'Site2/a.txt', null], ['Site', 'Sitemap.xml', null],
    ['', 'a.txt', 'a.txt'], ['Фото', 'фото/кот.txt', 'кот.txt'], ['site', 'Site/A.txt', 'A.txt'],
]);

it('downloads a document without a size of its own as the file it is exported to', function () {
    $mount = amountTreeMount(static fn (string $root) => new class ($root) extends LocalFilesystemAdapter {
        public function listContents(string $path, bool $deep): iterable
        {
            foreach (parent::listContents($path, $deep) as $item) {
                yield $item instanceof FileAttributes && basename($item->path()) === 'Plan'
                    ? new FileAttributes($item->path(), 0, null, 1, 'x/doc') : $item;
            }

            yield new FileAttributes($path . '/same.txt', 4, null, 1);
        }

        public function mimeType(string $path): FileAttributes
        {
            return new FileAttributes($path, null, null, null, basename($path) === 'Plan' ? 'x/doc' : 'text/plain');
        }

        public function fileSize(string $path): FileAttributes
        {
            return basename($path) === 'Plan' ? new FileAttributes($path, 0) : parent::fileSize($path);
        }
    });
    AmountTreeDriver::$exports = ['x/doc' => 'docx'];
    amountPut($mount, ['Site/Plan' => 'exported bytes', 'Site/same.txt' => 'same']);

    $result = Delivery::for(2)->fetch($mount->uuid, 'Site', 'assets/files/cloud', ['recursive' => true]);
    $run = Run::query()->where('uuid', $result['run'])->first();
    amountDrive($run);

    expect($run->refresh()->status)->toBe(Run::DONE)->and($run->files_failed)->toBe(0)
        ->and(amountTreeAt('assets/files/cloud'))->toBe(['Plan.docx', 'same.txt'])
        ->and(file_get_contents(amountSitePath('assets/files/cloud/Plan.docx')))->toBe('exported bytes')
        ->and($run->bytes_done)->toBe(strlen('exported bytes') + 4)
        // The second same.txt of the folder has no place to go.
        ->and($result['skipped_total'])->toBe(1);
});

/** A mount that breaks when one of its files is read, in the way the OneDrive adapter words it. */
function amountBrokenMount(): Mount
{
    $mount = amountTreeMount(static fn (string $root) => new class ($root) extends LocalFilesystemAdapter {
        public function readStream(string $path)
        {
            if (str_contains($path, 'bad')) {
                throw new Exception((string) new RuntimeException('the store said <b>no</b>'));
            }

            return parent::readStream($path);
        }
    });

    return $mount;
}

it('writes one escaped entry per run to the event log, with each file and its reason, and lists them in the status', function () {
    $mount = amountBrokenMount();
    amountPut($mount, ['Site/good.txt' => 'g', 'Site/bad1.txt' => 'x', 'Site/sub/bad2.txt' => 'x']);

    $run = amountFetchTree($mount);
    $status = Delivery::for(2)->status($run->uuid);

    expect($run->status)->toBe(Run::DONE)
        ->and($status['not_written_total'])->toBe(2)
        // The order is the store's own: a local folder is read as its file system keeps it.
        ->and($status['not_written'])->toContain(['path' => 'assets/files/cloud/bad1.txt', 'reason' => 'the store said <b>no</b>', 'kept' => false])
        ->and($run->message)->toMatch('~bad[12]\.txt": the store said~')
        ->and($this->log)->toHaveCount(1)
        ->and($this->log[0][0])->toBe(EventLog::WARNING)
        ->and($this->log[0][1])->toContain('assets/files/cloud/bad1.txt: the store said &lt;b&gt;no&lt;/b&gt;')
        ->and($this->log[0][1])->toContain('assets/files/cloud/sub/bad2.txt')->toContain($run->uuid)
        ->and($this->log[0][1])->not->toContain('Stack trace')->not->toContain('.php');
});

it('fails the CMS task of a failed run and logs an error', function () {
    $mount = amountBrokenMount();
    amountPut($mount, ['bad.txt' => 'x']);
    $result = Delivery::for(2)->fetch($mount->uuid, 'bad.txt', 'assets/files/cloud');
    $run = Run::query()->where('uuid', $result['run'])->first();
    $task = SystemCliTask::query()->where('target', $run->uuid)->first() ?? SystemQueue::enqueue($run);

    expect(fn () => (new SyncHandler())->execute($task))->toThrow(RuntimeException::class, 'the store said')
        ->and($run->refresh()->status)->toBe(Run::FAILED)
        ->and($this->log)->toHaveCount(1)->and($this->log[0][0])->toBe(EventLog::ERROR);
});

it('logs an upload that failed', function () {
    amountSite(['assets/files/a.txt' => 'a']);
    $mount = amountTreeMount(static fn (string $root) => new class ($root) extends LocalFilesystemAdapter {
        public function writeStream(string $path, $contents, League\Flysystem\Config $config): void
        {
            throw new RuntimeException('disk full over there');
        }
    });

    expect(amountSync(amountRule($mount, 2))->status)->toBe(Run::FAILED)
        ->and($this->log)->toHaveCount(1)->and($this->log[0][1])->toContain('assets/files/a.txt: ')->toContain('disk full over there');
});

it('logs a store that could not be listed, but not what the manager may not do', function () {
    $mount = amountTreeMount(static fn (string $root) => new class ($root) extends LocalFilesystemAdapter {
        public function listContents(string $path, bool $deep): iterable
        {
            throw new RuntimeException('rate limit');
            yield;
        }
    });

    expect(fn () => amountFetchTree($mount))->toThrow(AmountException::class, 'rate limit')
        ->and($this->log)->toHaveCount(1)->and($this->log[0][0])->toBe(EventLog::ERROR)->and($this->log[0][1])->toContain('rate limit');

    $plain = amountMount(2);
    amountPut($plain, ['Site/a.txt' => 'a']);
    expect(fn () => Delivery::for(2)->fetch($plain->uuid, 'Site', 'core/config', ['recursive' => true]))->toThrow(AmountException::class)
        ->and(fn () => Delivery::for(2)->fetch($plain->uuid, 'nowhere', 'assets/files/x', ['recursive' => true]))->toThrow(AmountException::class)
        ->and($this->log)->toHaveCount(1);
});

it('logs a folder the web server may not write to, but not a right the manager lacks or a name that is taken', function () {
    $mount = amountMount(2);
    amountPut($mount, ['Site/a.txt' => 'a']);
    amountSite(['assets/files/taken/a.txt' => 'here', 'assets/files/closed/b.txt' => 'b']);
    amountRestrict('assets/files/closed', 9);
    $fetch = fn (string $to) => fn () => Delivery::for(2)->fetch($mount->uuid, 'Site', $to, ['recursive' => true]);

    expect($fetch('assets/files/taken'))->toThrow(AmountException::class)
        ->and($fetch('assets/files/closed/new'))->toThrow(AmountException::class)
        ->and($this->log)->toHaveCount(0);

    Disk::$probe = static fn (string $path, string $mode): bool => $mode !== 'write';

    try {
        expect($fetch('assets/files/new'))->toThrow(AmountException::class)
            ->and($fetch('assets/files/empty'))->toThrow(AmountException::class)
            ->and($this->log)->toHaveCount(2);
        amountEnsureDir(amountSitePath('assets/files/there'));
        expect($fetch('assets/files/there'))->toThrow(AmountException::class)
            ->and($this->log)->toHaveCount(3)->and($this->log[2][1])->toContain('no write permission');
    } finally {
        Disk::$probe = null;
    }
});

it('keeps the reason of every level once and drops the trace', function () {
    $e = new Exception((string) new RuntimeException("refused\nby the store"), 0, new RuntimeException('HTTP 403'));

    expect(Reason::of($e))->toBe('refused by the store: HTTP 403')
        ->and(Reason::of(new RuntimeException('outer: inner', 0, new RuntimeException('inner'))))->toBe('outer: inner');
});
