<?php

use Elcreator\aMount\Computer\ComputerException;
use Elcreator\aMount\Computer\Gateway;
use Elcreator\aMount\Computer\Part;
use Elcreator\aMount\Computer\Seal;
use Elcreator\aMount\Computer\SiteIdentity;
use Elcreator\aMount\Computer\SourceRev;
use Elcreator\aMount\Computer\X25519;
use Elcreator\aMount\Console\SyncHandler;
use Elcreator\aMount\Drivers\ComputerDriver;
use Elcreator\aMount\Http\Controllers\RunController;
use Elcreator\aMount\Models\FileEntry;
use Elcreator\aMount\Models\Mount;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Services\Actor;
use Elcreator\aMount\Services\Delivery;
use Elcreator\aMount\Services\Mounts;
use Elcreator\aMount\Services\Patience;
use Elcreator\aMount\Queue\SystemQueue;
use Elcreator\aMount\Services\Runs;
use Elcreator\aMount\Services\Syncer;
use Elcreator\aMount\Support\Disk;
use EvolutionCMS\Models\SystemCliTask;
use Illuminate\Support\Facades\DB;

const BLOCK = Seal::CHUNK;

/**
 * A computer that answers block by block and whose line breaks when told to: `old` is a program
 * from before resuming, which neither sees `resume` nor says `offset`.
 */
final class BreakingComputer extends Gateway
{
    public string $private;
    public bool $old = false;
    public bool $offline = false;
    /** @var int[] blocks each next session carries before its line breaks; none left = it holds */
    public array $breaks = [];
    /** @var (callable(int $block): void)|null when a block has passed */
    public $onBlock = null;
    /** Salt of the file marks; another value = another version of every file. */
    public string $version = 'v1';
    public bool $changing = false;
    public array $parts = [];
    /** @var array<int, array> what was asked, with the blocks that passed */
    public array $sessions = [];

    public function __construct(public string $root)
    {
        $this->private = str_repeat("\x07", 32);
    }

    public function computers(): array
    {
        if ($this->offline) {
            throw new ComputerException('gateway_unreachable', 'LendSpare could not be reached.');
        }

        return [['id' => 7, 'name' => 'mypc', 'own' => true, 'online' => true, 'files' => true, 'publicKey' => Seal::b64url(X25519::publicFrom($this->private)),
            'shares' => [['name' => 'box', 'writable' => true, 'quota' => 1 << 40, 'used' => 0]], 'direct' => [], 'advertised' => []]];
    }

    public function open(int $computerId, string $mode, string $envelope, int $wait = 10): array
    {
        [$keys, $plain] = Seal::openAsComputer($this->private, $envelope);
        $req = json_decode($plain, true);
        $moves = in_array($req['op'], ['read', 'write'], true);
        $id = (string) count($this->sessions);
        $this->sessions[] = ['keys' => $keys, 'req' => $req, 'op' => $req['op'], 'answers' => 0, 'last' => '', 'first' => 0, 'blocks' => [],
            'break' => $moves && $this->breaks !== [] ? array_shift($this->breaks) : null];
        $path = $this->root . '/' . ($req['path'] ?? '');
        $resume = $this->old ? null : ($req['resume'] ?? null);

        if ($req['op'] === 'read') {
            $size = filesize($path);
            $rev = $this->mark($path);
            $offset = (int) ($resume['offset'] ?? 0);
            $first = $resume !== null && $resume['rev'] === $rev && $offset % BLOCK === 0 && $offset <= self::lastBlock($size) ? intdiv($offset, BLOCK) : 0;
            $this->sessions[$id]['first'] = $first;
            $this->sessions[$id]['head'] = ['ok' => true, 'size' => $size, 'mtime' => filemtime($path), 'chunks' => intdiv(self::lastBlock($size), BLOCK) + 1 - $first]
                + ($resume === null ? [] : ['offset' => $first * BLOCK, 'rev' => $rev]);
            $this->answer($id, $this->sessions[$id]['head']);
        } elseif ($req['op'] === 'write') {
            if (is_file($path) && filesize($path) === $req['size'] && filemtime($path) === $req['mtime']) {
                $this->answer($id, ['ok' => true, 'unchanged' => true, 'size' => $req['size']]);
            } else {
                $part = $this->parts[$req['path']] ?? null;
                $first = $resume !== null && $resume['rev'] !== '' && $part !== null && $part['rev'] === $resume['rev']
                    ? intdiv(min(strlen($part['bytes']), self::lastBlock($req['size'])), BLOCK) : 0;
                $this->parts[$req['path']] = ['rev' => $resume['rev'] ?? '', 'bytes' => $first > 0 ? substr($part['bytes'], 0, $first * BLOCK) : ''];
                $this->sessions[$id]['first'] = $first;
                $this->answer($id, ['ok' => true, 'status' => 'ready'] + ($resume === null ? [] : ['offset' => $first * BLOCK]));
            }
        } elseif ($req['op'] === 'stat') {
            $this->answer($id, is_file($path) ? ['ok' => true, 'entry' => ['path' => $req['path'], 'size' => filesize($path), 'mtime' => filemtime($path)]]
                : ['ok' => false, 'error' => 'not_found', 'message' => 'no such file']);
        } elseif ($req['op'] === 'list') {
            $entries = array_map(fn ($n) => ['path' => $n, 'dir' => false, 'size' => filesize("$this->root/$n"), 'mtime' => filemtime("$this->root/$n")],
                array_values(array_diff(scandir($this->root), ['.', '..'])));
            $this->answer($id, ['ok' => true, 'entries' => $entries, 'truncated' => false]);
        } else {
            $this->answer($id, ['ok' => true, 'shares' => [['name' => 'box', 'access' => 'write', 'writable' => true]]]);
        }

        return $this->state($id);
    }

    public static function lastBlock(int $size): int
    {
        return intdiv(max($size - 1, 0), BLOCK) * BLOCK;
    }

    private function mark(string $path): string
    {
        clearstatcache();

        return md5($this->version . filesize($path) . filemtime($path) . fileinode($path));
    }

    private function answer(string $id, array $a): void
    {
        $s = &$this->sessions[$id];
        $s['last'] = $s['keys']->sealResponseAsComputer($s['answers']++, $a);
    }

    private function passed(string $id, int $n): void
    {
        $s = &$this->sessions[$id];

        if ($s['break'] !== null && count($s['blocks']) >= $s['break']) {
            throw new ComputerException('session_closed', 'The line broke.');
        }

        $s['blocks'][] = $s['first'] + $n;

        if ($this->onBlock !== null) {
            ($this->onBlock)($s['first'] + $n);
        }
    }

    public function takeDown(string $id, int $n, int $wait = 10): ?array
    {
        $this->passed($id, $n);
        $s = &$this->sessions[$id];
        $path = $this->root . '/' . $s['req']['path'];
        $block = $s['first'] + $n;
        $last = $n === $s['head']['chunks'] - 1;

        if ($last) {
            $this->answer($id, $this->changing ? ['ok' => false, 'error' => 'source_changed', 'message' => 'It changed.'] : $s['head'] + ['complete' => true]);
        }

        return [$s['keys']->sealDownAsComputer($block, $last, (string) file_get_contents($path, false, null, $block * BLOCK, BLOCK)), $last];
    }

    public function putUp(string $id, int $n, string $bytes, bool $last): bool
    {
        $this->passed($id, $n);
        $s = &$this->sessions[$id];
        $name = $s['req']['path'];
        $this->parts[$name]['bytes'] .= $s['keys']->openUpAsComputer($s['first'] + $n, $last, $bytes);

        if ($last) {
            file_put_contents($this->root . '/' . $name, $this->parts[$name]['bytes']);
            touch($this->root . '/' . $name, (int) $s['req']['mtime']);
            unset($this->parts[$name]);
            $this->answer($id, ['ok' => true, 'written' => true, 'size' => filesize($this->root . '/' . $name)]);
        }

        return true;
    }

    public function state(string $id, string $since = '', int $wait = 0): array
    {
        return ['session' => $id, 'state' => 'ACTIVE', 'rev' => (string) $this->sessions[$id]['answers'], 'response' => base64_encode($this->sessions[$id]['last'])];
    }

    public function close(string $session): void
    {
    }

    /** @return array<int, int[]> the blocks each transfer session carried */
    public function carried(): array
    {
        return array_values(array_map(static fn ($s) => $s['blocks'], array_filter($this->sessions, static fn ($s) => in_array($s['op'], ['read', 'write'], true))));
    }
}

function blocks(int $size, string $seed = 'a'): string
{
    return substr(str_repeat(hash('sha256', $seed), intdiv($size, 64) + 1), 0, $size);
}

function breakingComputer(array $files = []): BreakingComputer
{
    $root = AMOUNT_TEST_REMOTE . '/breaking-' . bin2hex(random_bytes(4));
    amountEnsureDir($root);

    foreach ($files as $name => $bytes) {
        file_put_contents($root . '/' . $name, $bytes);
        touch($root . '/' . $name, 1_700_000_000);
    }

    $computer = new BreakingComputer($root);
    ComputerDriver::$gatewayFactory = static fn () => $computer;
    SiteIdentity::flush();
    putenv('AMOUNT_GATEWAY_KEY=test-key');

    return $computer;
}

function computerMount(array $config = []): Mount
{
    return (new Mounts(Actor::for(2)))->create(['name' => 'mypc', 'driver' => 'ai-computer',
        'config' => $config + ['computer' => 'mypc', 'share' => 'box', 'direct' => false, 'site_mailbox' => false]]);
}

function fetchRun(Mount $mount, string $file = 'a.bin', array $options = []): Run
{
    $result = Delivery::for(2)->fetch($mount->uuid, $file, 'assets/files/in', $options + ['on_conflict' => 'newer']);

    return Run::query()->where('uuid', $result['run'])->firstOrFail();
}

/** Run on; the CMS task queue is absent in the tests, so a wake is played by hand. */
function wake(Run $run): Run
{
    Run::query()->whereKey($run->getKey())->update(['status' => Run::UPLOADING, 'bytes_done' => (int) ($run->payload_json['retry']['base'] ?? 0)]);
    amountDrive($run->refresh());

    return $run->refresh();
}

function partFiles(): array
{
    return array_values(preg_grep('/\.part$/', @scandir(Part::root()) ?: []));
}

beforeEach(function () {
    amountReset();
    amountUser(2);
    amountSite(['assets/files/keep.txt' => 'x']);
    foreach (partFiles() as $name) {
        unlink(Part::root() . '/' . $name);
    }
    $this->slept = [];
    Patience::$sleep = function (int $s) { $this->slept[] = $s; };
    SourceRev::$quiet = 0;
});

afterEach(function () {
    ComputerDriver::$gatewayFactory = null;
    Patience::$sleep = null;
    SourceRev::$quiet = 2;
    SourceRev::$hostOs = PHP_OS_FAMILY;
    Part::$link = null;
    Disk::$space = null;
    putenv('AMOUNT_GATEWAY_KEY');
});

// ------------------------------------------------------------------ old and new programs

it('fetches from an old computer as before, and keeps nothing when its line breaks', function () {
    $data = blocks(2 * BLOCK + 9);
    $c = breakingComputer(['a.bin' => $data]);
    $c->old = true;
    $mount = computerMount();
    $c->breaks = [1];
    $run = fetchRun($mount);
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::FAILED)->and($run->message)->toContain('line broke')
        ->and($c->carried())->toBe([[0]])->and(partFiles())->toBe([]);

    $run = fetchRun($mount);
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE)->and($c->carried()[1])->toBe([0, 1, 2])
        ->and(file_get_contents(amountSitePath('assets/files/in/a.bin')) === $data)->toBeTrue();
});

it('sends to an old computer as before, from the start every time', function () {
    $data = blocks(2 * BLOCK + 9);
    $c = breakingComputer();
    $c->old = true;
    amountSite(['assets/files/up/a.bin' => $data]);
    $rule = amountRule(computerMount(), 2, 'assets/files/up');
    $c->breaks = [1];
    expect(amountSync($rule)->status)->toBe(Run::FAILED);
    expect(amountSync($rule)->status)->toBe(Run::DONE)->and($c->carried())->toBe([[0], [0, 1, 2]])
        ->and(file_get_contents($c->root . '/a.bin') === $data)->toBeTrue();
});

it('is served as before by a new computer when it does not ask to go on (an old site)', function () {
    $data = blocks(BLOCK + 9);
    $c = breakingComputer(['a.bin' => $data]);
    $fs = computerMount()->filesystem();
    expect(stream_get_contents($fs->readStream('a.bin')) === $data)->toBeTrue();
    $in = fopen($c->root . '/a.bin', 'rb');
    $fs->writeStream('b.bin', $in);
    expect(file_get_contents($c->root . '/b.bin') === $data)->toBeTrue()
        ->and(filemtime($c->root . '/b.bin'))->toBe(1_700_000_000) // the file's own date, not now
        ->and(array_filter($c->sessions, fn ($s) => isset($s['req']['resume'])))->toBe([]);
});

// ------------------------------------------------------------------ going on

it('goes on with a fetch from the last whole block, over keys of its own', function () {
    $data = blocks(3 * BLOCK + 9);
    $c = breakingComputer(['a.bin' => $data]);
    $c->breaks = [2, 1];
    $run = fetchRun(computerMount());
    $modes = [];
    $c->onBlock = function () use (&$modes) {
        foreach (partFiles() as $name) {
            $modes[] = [fileperms(Part::root() . '/' . $name) & 0777, (bool) preg_match('/^[a-f0-9]{32}\.part$/', $name)];
        }
    };
    amountDrive($run);
    $target = amountSitePath('assets/files/in/a.bin');

    expect($run->refresh()->status)->toBe(Run::DONE)->and($c->carried())->toBe([[0, 1], [2], [3]])
        ->and(file_get_contents($target) === $data)->toBeTrue()->and(filemtime($target))->toBe(1_700_000_000)
        ->and(partFiles())->toBe([])->and(DB::table('amount_state')->where('key', 'like', 'part_%')->count())->toBe(0)
        ->and(array_sum($this->slept))->toBe(10) // each break got further, so each waits the first pause
        ->and($run->payload_json)->not->toHaveKey('retry')
        ->and(array_unique($modes, SORT_REGULAR))->toBe([[0600, true]]);
});

it('goes on with an upload from the last whole block', function () {
    $data = blocks(3 * BLOCK + 9);
    $c = breakingComputer();
    amountSite(['assets/files/up/a.bin' => $data]);
    $c->breaks = [2, 1];
    $run = amountSync(amountRule(computerMount(), 2, 'assets/files/up'));

    expect($run->status)->toBe(Run::DONE)->and($c->carried())->toBe([[0, 1], [2], [3]])
        ->and(file_get_contents($c->root . '/a.bin') === $data)->toBeTrue()
        ->and((int) $run->bytes_done)->toBe(strlen($data));
});

it('carries empty files and files of whole blocks both ways, the last block always', function (int $size, array $first, array $second) {
    $data = blocks($size);
    $c = breakingComputer(['a.bin' => $data]);
    $mount = computerMount();
    amountSite(['assets/files/up/b.bin' => $data]);
    $c->breaks = [count($first), 9, count($first)];
    $run = fetchRun($mount);
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE)
        ->and(filesize(amountSitePath('assets/files/in/a.bin')))->toBe($size);
    expect(amountSync(amountRule($mount, 2, 'assets/files/up'))->status)->toBe(Run::DONE)
        ->and(file_get_contents($c->root . '/b.bin') === $data)->toBeTrue()
        ->and($c->carried())->toBe([$first, $second, $first, $second]);
})->with(['empty' => [0, [], [0]], 'one block' => [BLOCK, [], [0]], 'two blocks' => [2 * BLOCK, [0], [1]]]);

it('takes a part that holds the whole file, and still asks for its last block', function () {
    $data = blocks(2 * BLOCK);
    $c = breakingComputer(['a.bin' => $data]);
    $mount = computerMount();
    $run = fetchRun($mount);
    $key = Part::key((int) $mount->getKey(), 'a.bin', amountSitePath('assets/files/in'));
    $part = Part::open($key, (int) $mount->getKey(), 'assets/files/in', $run->uuid);
    $mark = (new ReflectionMethod($c, 'mark'))->invoke($c, $c->root . '/a.bin');
    $part->begin($mark, 2 * BLOCK, 0);
    $part->write(substr($data, 0, BLOCK));
    $part->write(substr($data, BLOCK));
    $part->pause();
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE)->and($c->carried())->toBe([[1]])
        ->and(file_get_contents(amountSitePath('assets/files/in/a.bin')) === $data)->toBeTrue();
});

// ------------------------------------------------------------------ the source

it('starts over when the file on the computer became another one of the same size and date', function () {
    $c = breakingComputer(['a.bin' => blocks(3 * BLOCK, 'old')]);
    $new = blocks(3 * BLOCK, 'new');
    $c->breaks = [2];
    Patience::$sleep = function () use ($c, $new) {
        file_put_contents($c->root . '/a.bin', $new);
        touch($c->root . '/a.bin', 1_700_000_000);
        $c->version = 'v2';
    };
    $run = fetchRun(computerMount());
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE)->and($c->carried())->toBe([[0, 1], [0, 1, 2]])
        ->and(file_get_contents(amountSitePath('assets/files/in/a.bin')) === $new)->toBeTrue();
});

it('starts an upload over when the site file was edited, even with its size and date put back', function () {
    $c = breakingComputer();
    amountSite(['assets/files/up/a.bin' => blocks(3 * BLOCK, 'old')]);
    $path = amountSitePath('assets/files/up/a.bin');
    touch($path, 1_700_000_000);
    $new = blocks(3 * BLOCK, 'new');
    $c->breaks = [2];
    $edited = false;
    Patience::$sleep = function () use (&$edited, $path, $new) {
        if (!$edited) {
            $edited = true;
            sleep(1); // the change time is all that tells them apart, and it has seconds only
            file_put_contents($path, $new);
            touch($path, 1_700_000_000);
        }
    };
    expect(amountSync(amountRule(computerMount(), 2, 'assets/files/up'))->status)->toBe(Run::DONE)
        ->and($c->carried())->toBe([[0, 1], [0, 1, 2]])->and(file_get_contents($c->root . '/a.bin') === $new)->toBeTrue();
})->skipOnWindows();

it('tells an edit with size and date put back by the contents where the disk has no change time (Windows)', function () {
    SourceRev::$hostOs = 'Windows';
    $c = breakingComputer();
    amountSite(['assets/files/up/a.bin' => blocks(3 * BLOCK, 'old')]);
    $path = amountSitePath('assets/files/up/a.bin');
    touch($path, 1_700_000_000);
    $new = blocks(3 * BLOCK, 'new');
    $write = function (string $data) use ($path) {
        file_put_contents($path, $data);
        touch($path, 1_700_000_000);
        clearstatcache();
    };
    $rule = amountRule(computerMount(), 2, 'assets/files/up');

    // Between two tries.
    $c->breaks = [2];
    Patience::$sleep = function () use ($write, $new) { $write($new); };
    expect(amountSync($rule)->status)->toBe(Run::DONE)->and($c->carried())->toBe([[0, 1], [0, 1, 2]])
        ->and(file_get_contents($c->root . '/a.bin') === $new)->toBeTrue();

    // While it is being sent: never a mix, and the next try brings the new one.
    Patience::$sleep = fn () => null;
    unlink($c->root . '/a.bin');
    FileEntry::query()->update(['status' => FileEntry::PENDING]);
    $last = blocks(3 * BLOCK, 'last');
    $c->onBlock = function (int $block) use (&$edited, $write, $last) {
        if ($block === 0 && !$edited) {
            $edited = true;
            $write($last);
        }
    };
    expect(amountSync($rule)->status)->toBe(Run::DONE)->and(file_get_contents($c->root . '/a.bin') === $last)->toBeTrue();
});

it('goes on with an unchanged upload where the contents are the mark (Windows)', function () {
    SourceRev::$hostOs = 'Windows';
    $data = blocks(3 * BLOCK + 9);
    $c = breakingComputer();
    amountSite(['assets/files/up/a.bin' => $data, 'assets/files/up/empty.txt' => '']);
    $c->breaks = [2, 1];
    expect(amountSync(amountRule(computerMount(), 2, 'assets/files/up'))->status)->toBe(Run::DONE)
        ->and(array_slice($c->carried(), 0, 3))->toBe([[0, 1], [2], [3]])
        ->and(file_get_contents($c->root . '/a.bin') === $data)->toBeTrue()->and(filesize($c->root . '/empty.txt'))->toBe(0);
});

it('stops with source_changed when the file is another one at every try', function () {
    $c = breakingComputer(['a.bin' => blocks(2 * BLOCK)]);
    $c->changing = true;
    $run = fetchRun(computerMount());
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::FAILED)->and($run->message)->toContain('source_changed')
        ->and($c->carried())->toHaveCount(3)->and(partFiles())->toBe([]);

    // Each try gets further than the last, but of another version: no progress either.
    $c->changing = false;
    $c->breaks = [1, 1, 1, 1, 1, 1];
    $n = 0;
    $c->onBlock = function () use ($c, &$n) { $c->version = 'x' . ++$n; };
    $before = count($c->carried());
    $run = fetchRun(computerMount(['share' => 'box']));
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::FAILED)->and($run->message)->toContain('source_changed')
        ->and(count($c->carried()) - $before)->toBeLessThan(6)->and(partFiles())->toBe([]);
});

it('does not finish an upload whose file changed while it was sent', function () {
    $c = breakingComputer();
    amountSite(['assets/files/up/a.bin' => blocks(2 * BLOCK + 9)]);
    $path = amountSitePath('assets/files/up/a.bin');
    $n = 0;
    $c->onBlock = function (int $block) use ($path, &$n) {
        if ($block === 0) {
            touch($path, 1_600_000_000 + ++$n);
            clearstatcache();
        }
    };
    $run = amountSync(amountRule(computerMount(), 2, 'assets/files/up'));
    expect($run->status)->toBe(Run::FAILED)->and(file_exists($c->root . '/a.bin'))->toBeFalse()->and($n)->toBe(3)
        ->and(FileEntry::query()->first()->error)->toContain('source_changed');
});

it('gives no mark to a file just written, one without a date, and what is no file', function () {
    amountSite(['assets/files/a.txt' => 'x']);
    $path = amountSitePath('assets/files/a.txt');
    SourceRev::$quiet = 2;
    expect(SourceRev::of(fopen($path, 'rb')))->toBeNull();
    SourceRev::$quiet = 0;
    expect(SourceRev::of(fopen($path, 'rb')))->toMatch('/^[a-f0-9]{32}$/')->and(SourceRev::of(fopen('php://temp', 'w+b')))->toBeNull();
    touch($path, 0);
    clearstatcache();
    expect(SourceRev::of(fopen($path, 'rb')))->toBeNull();
});

// ------------------------------------------------------------------ the part

it('does not trust a part that was damaged on the disk', function (callable $damage, array $then) {
    $data = blocks(3 * BLOCK + 9);
    $c = breakingComputer(['a.bin' => $data]);
    $c->breaks = [2];
    Patience::$sleep = function () use ($damage) { $damage(Part::root() . '/' . partFiles()[0]); };
    $run = fetchRun(computerMount());
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE)->and($c->carried()[1])->toBe($then)
        ->and(file_get_contents(amountSitePath('assets/files/in/a.bin')) === $data)->toBeTrue();
})->with([
    'shorter' => [function ($p) { ftruncate(fopen($p, 'r+b'), BLOCK); }, [0, 1, 2, 3]],
    'longer' => [function ($p) { file_put_contents($p, 'never confirmed', FILE_APPEND); }, [2, 3]],
    'other bytes' => [function ($p) { $f = fopen($p, 'r+b'); fseek($f, BLOCK + 7); fwrite($f, '?'); }, [0, 1, 2, 3]],
    'gone' => [function ($p) { unlink($p); }, [0, 1, 2, 3]],
    'a link' => [function ($p) { rename($p, $p . 'x'); symlink($p . 'x', $p); }, [0, 1, 2, 3]],
]);

it('copies the file beside its target when storage is on another disk, if there is room', function () {
    $data = blocks(BLOCK + 9);
    breakingComputer(['a.bin' => $data]);
    Part::$link = fn () => false;
    $mount = computerMount();
    $run = fetchRun($mount);
    amountDrive($run);
    $folder = amountSitePath('assets/files/in');
    expect($run->refresh()->status)->toBe(Run::DONE)->and(file_get_contents($folder . '/a.bin') === $data)->toBeTrue()
        ->and(array_values(array_diff(scandir($folder), ['.', '..'])))->toBe(['a.bin'])->and(partFiles())->toBe([]);

    unlink($folder . '/a.bin');
    Disk::$space = fn () => 2 * BLOCK; // enough for the file, not for two of it
    $run = fetchRun($mount);
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::FAILED)->and($run->message)->toContain('free disk space')
        ->and(file_exists($folder . '/a.bin'))->toBeFalse()->and(partFiles())->toBe([]);
});

it('gives the finished file a name beside its target that nobody can guess or already has', function () {
    $c = breakingComputer(['a.bin' => blocks(BLOCK)]);
    amountSite(['assets/files/in/a.bin.amount-part' => 'the site\'s own']);
    $names = [];
    Part::$link = function (string $from, string $to) use (&$names): bool {
        $names[] = basename($to);

        return false;
    };
    $run = fetchRun(computerMount());
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE)->and(file_get_contents(amountSitePath('assets/files/in/a.bin.amount-part')))->toBe('the site\'s own')
        ->and(array_pop($names))->toBe('a.bin')->and(end($names))->toMatch('/^\.[a-f0-9]{32}\.amount-part$/');

    // A worker killed before the rename: its copy goes with the part.
    $left = amountSitePath('assets/files/in/.' . str_repeat('b', 32) . '.amount-part');
    file_put_contents($left, 'x');
    $part = Part::open('part_k', 1, 'f', 'killed');
    $part->begin('r', 3 * BLOCK, 0);
    $part->write(blocks(BLOCK));
    $part->pause();
    $row = DB::table('amount_state')->where('key', 'part_k');
    $row->update(['value' => json_encode(['beside' => $left] + json_decode($row->value('value'), true))]);
    Part::dropOfRun('killed');
    expect(file_exists($left))->toBeFalse()->and(partFiles())->toBe([]);
});

it('counts the parts of others toward the folder quota, and removes abandoned ones before refusing', function () {
    $c = breakingComputer(['a.bin' => blocks(2 * BLOCK), 'b.bin' => blocks(2 * BLOCK)]);
    $mount = computerMount(['site_quota_mb' => 12]);
    $id = (int) $mount->getKey();
    $part = function (string $name) use ($id) {
        $p = Part::open(Part::key($id, $name, '/x'), $id, 'assets/files/in', 'other');
        $p->begin('r', 3 * BLOCK, 0);
        $p->write(blocks(BLOCK));
        $p->write(blocks(BLOCK));

        return $p;
    };
    $held = $part('held'); // somebody writes it: 8 of 12 MB
    $run = fetchRun($mount);
    amountDrive($run);
    expect($run->refresh()->files_done)->toBe(0)->and($run->payload_json['results'])->not->toBe([])
        ->and(json_encode($run->payload_json))->toContain('quota_exceeded');
    $held->pause();
    $run = fetchRun($mount);
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE)->and(partFiles())->toBe([]);
});

it('lets one worker at a time have a part', function () {
    breakingComputer();
    $one = Part::open('part_x', 1, 'f', 'r');
    expect(fn () => Part::open('part_x', 1, 'f', 'r'))->toThrow(ComputerException::class, 'Another worker');
    $one->drop();
    Part::open('part_x', 1, 'f', 'r')->drop();
    expect(partFiles())->toBe([]);
});

it('cleans parts after a week, with their mount, and files nobody knows', function () {
    $make = function (string $key, int $mount): void {
        $p = Part::open($key, $mount, 'f', 'r');
        $p->begin('r', 3 * BLOCK, 0);
        $p->write(blocks(BLOCK));
        $p->pause();
    };
    $make('part_a', 1);
    $make('part_b', 2);
    file_put_contents(Part::root() . '/' . str_repeat('a', 32) . '.part', 'x');
    touch(Part::root() . '/' . str_repeat('a', 32) . '.part', time() - 90000);
    (new Runs())->tick();
    expect(partFiles())->toHaveCount(2);

    Part::dropOfMount(1);
    expect(partFiles())->toHaveCount(1);
    $row = DB::table('amount_state')->where('key', 'part_b');
    $row->update(['value' => json_encode(['touched' => time() - Part::TTL - 1] + json_decode($row->value('value'), true))]);
    (new Runs())->tick();
    expect(partFiles())->toBe([]);
});

// ------------------------------------------------------------------ rights and waiting

it('asks for the rights again at every try', function () {
    $c = breakingComputer(['a.bin' => blocks(3 * BLOCK)]);
    $c->breaks = [1];
    $run = fetchRun(computerMount());
    Patience::$sleep = fn () => DB::table('user_attributes')->where('internalKey', 2)->update(['blocked' => 1]);
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::FAILED)->and($run->message)->toContain('blocked')
        ->and($c->carried())->toBe([[0]])->and(partFiles())->toBe([])
        ->and(file_exists(amountSitePath('assets/files/in/a.bin')))->toBeFalse();
});

it('ends the run when the mount was pointed at another store meanwhile, and deletes nothing there', function () {
    $c = breakingComputer(['a.bin' => blocks(2 * BLOCK)]);
    $mount = computerMount();
    $run = fetchRun($mount);
    $run->update(['payload_json' => ['delete_remote' => true] + $run->payload_json]);
    $c->onBlock = function (int $n) use ($mount) {
        if ($n === 1) {
            $mount->setCredentials(['computer' => 'mypc', 'share' => 'other'] + $mount->credentials());
            $mount->save();
        }
    };
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::FAILED)->and($run->message)->toContain('was changed')
        ->and(array_column($c->sessions, 'op'))->not->toContain('delete')->and(partFiles())->toBe([]);
});

it('sends nothing to another store when the mount was changed between two tries', function () {
    $c = breakingComputer();
    amountSite(['assets/files/up/a.bin' => blocks(2 * BLOCK)]);
    $mount = computerMount();
    $c->breaks = [1];
    Patience::$sleep = function () use ($mount) {
        $mount->setCredentials(['share' => 'other'] + $mount->credentials());
        $mount->save();
    };
    $run = amountSync(amountRule($mount, 2, 'assets/files/up', ['mode' => 'move']));
    expect($run->status)->toBe(Run::FAILED)->and($run->message)->toContain('was changed')->and($c->carried())->toBe([[0]])
        ->and(file_exists(amountSitePath('assets/files/up/a.bin')))->toBeTrue();
});

it('lets a file just written settle before it is sent', function () {
    breakingComputer();
    amountSite(['assets/files/a.txt' => 'x']);
    $stream = fopen(amountSitePath('assets/files/a.txt'), 'rb');
    SourceRev::$quiet = 2;
    SourceRev::settle($stream);
    expect(SourceRev::of($stream))->not->toBeNull();
    $before = microtime(true);
    SourceRev::settle($stream);
    expect(microtime(true) - $before)->toBeLessThan(0.5);
});

it('asks the quota with the size the file has now, and again before it takes its name', function () {
    $c = breakingComputer(['a.bin' => blocks(3 * BLOCK)]);
    $mount = computerMount(['site_quota_mb' => 13]);
    $run = fetchRun($mount);
    FileEntry::query()->update(['size' => 50 * BLOCK]); // it was larger when it was listed
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE);

    unlink(amountSitePath('assets/files/in/a.bin'));
    $run = fetchRun($mount);
    $c->onBlock = fn (int $n) => $n === 1 && amountSite(['assets/files/in/other.bin' => blocks(BLOCK)]);
    $c->breaks = [2, 0, 0, 0]; // the run waits, and measures anew when it comes back
    amountDrive($run);
    $c->breaks = [];
    expect($run->refresh()->status)->toBe(Run::WAITING);
    $run = wake($run);
    expect($run->files_done)->toBe(0)->and(json_encode($run->payload_json))->toContain('quota_exceeded')->and(partFiles())->toBe([]);
});

it('measures the folder anew before a file takes its name, however recent the last figure is', function () {
    $c = breakingComputer(['a.bin' => blocks(3 * BLOCK)]);
    $run = fetchRun(computerMount(['site_quota_mb' => 13]));
    $c->onBlock = fn (int $n) => $n === 1 && amountSite(['assets/files/in/other.bin' => blocks(BLOCK)]);
    amountDrive($run);
    expect($run->refresh()->files_done)->toBe(0)->and(json_encode($run->payload_json))->toContain('quota_exceeded')
        ->and(file_exists(amountSitePath('assets/files/in/a.bin')))->toBeFalse()->and(partFiles())->toBe([]);
});

it('takes a mount saved again with nothing changed for the same store', function () {
    $mount = computerMount();
    $again = $mount->fresh();
    $again->setCredentials(array_reverse($mount->credentials(), true));
    expect($again->storeMark('s'))->toBe($mount->storeMark('s'));
    $again->setCredentials(['share' => 'other'] + $mount->credentials());
    expect($again->storeMark('s'))->not->toBe($mount->storeMark('s'));
});

it('does not go on after a wait when the rule or the mount leads elsewhere by then', function (string $what) {
    $c = breakingComputer();
    amountSite(['assets/files/up/a.bin' => blocks(2 * BLOCK)]);
    $mount = computerMount();
    $rule = amountRule($mount, 2, 'assets/files/up', ['mode' => 'move']);
    $c->breaks = [1, 0, 0, 0, 0];
    $run = amountSync($rule);
    expect($run->refresh()->status)->toBe(Run::WAITING);
    $c->breaks = [];
    $sessions = count($c->sessions);

    if ($what === 'rule') {
        $rule->update(['remote_prefix' => 'elsewhere']);
    } elseif ($what === 'folder') {
        $rule->update(['local_path' => 'assets/files/other']);
    } elseif ($what === 'store') {
        $rule->update(['mount_id' => amountMount()->getKey()]); // not a computer at all
    } else {
        $mount->setCredentials(['share' => 'other'] + $mount->credentials());
        $mount->save();
    }

    $run = wake($run);
    expect($run->status)->toBe(Run::FAILED)->and($run->message)->toContain('was changed')->and($c->sessions)->toHaveCount($sessions)
        ->and(file_exists(amountSitePath('assets/files/up/a.bin')))->toBeTrue();
})->with(['rule', 'folder', 'store', 'mount']);

it('replaces nothing when the file appears just after the name was decided', function () {
    breakingComputer();
    amountSite(['assets/files/in/other.txt' => 'x']);
    $target = amountSitePath('assets/files/in/a.bin');
    $part = Part::open('part_k', 1, 'assets/files/in', 'run');
    $part->begin('r', 3, 0);
    $part->write('new');
    $asked = 0;
    $decide = function () use ($target, &$asked): string {
        if ($asked++ > 0) {
            throw new RuntimeException('kept');
        }
        file_put_contents($target, 'mine'); // between the decision and the look at the folder

        return $target;
    };
    expect(fn () => $part->moveTo($target, fn () => null, $decide))->toThrow(RuntimeException::class, 'kept')
        ->and(file_get_contents($target))->toBe('mine')->and(partFiles())->toBe([]);
});

it('counts a file of the site that is only named like a finished one', function () {
    $name = '.' . str_repeat('c', 32) . '.amount-part';
    amountSite(['assets/files/in/' . $name => 'xyz']);
    expect(Elcreator\aMount\Services\Transfer::folderBytes(amountSitePath('assets/files/in')))->toBe(3);
});

it('lets nobody read the finished file until it has its own name', function (bool $links) {
    breakingComputer(['a.bin' => blocks(BLOCK + 9)]);
    $modes = [];
    Part::$link = function (string $from, string $to) use (&$modes, $links): bool {
        if (str_ends_with($to, '/a.bin')) {
            clearstatcache();
            $modes[] = fileperms($from) & 0777;
        }

        return $links && @link($from, $to);
    };
    $run = fetchRun(computerMount());
    amountDrive($run);
    clearstatcache();
    expect($run->refresh()->status)->toBe(Run::DONE)->and($modes)->toBe([0600])
        ->and(fileperms(amountSitePath('assets/files/in/a.bin')) & 0777)->not->toBe(0600);
})->with(['links' => true, 'no links' => false]);

it('keeps a file that appeared while the finished one was copied from another disk', function () {
    breakingComputer(['a.bin' => blocks(BLOCK + 9)]);
    $finished = false;
    Part::$link = function (string $from, string $to) use (&$finished) {
        if (str_ends_with($from, '.part')) { // the copy begins
            $finished = true;
            amountSite(['assets/files/in/a.bin' => 'mine']);
        }

        return false;
    };
    $run = fetchRun(computerMount(), 'a.bin', ['on_conflict' => 'skip']);
    amountDrive($run);
    $folder = amountSitePath('assets/files/in');
    expect($finished)->toBeTrue()->and($run->refresh()->files_done)->toBe(0)->and(file_get_contents($folder . '/a.bin'))->toBe('mine')
        ->and(array_values(array_diff(scandir($folder), ['.', '..'])))->toBe(['a.bin'])->and(partFiles())->toBe([]);
});

it('never replaces a file that appears in the very moment a free name is taken', function (bool $links) {
    breakingComputer(['a.bin' => blocks(BLOCK + 9)]);
    Part::$link = function (string $from, string $to) use ($links): bool {
        if (str_ends_with($to, '/a.bin')) {
            amountSite(['assets/files/in/a.bin' => 'mine']);
        }

        return $links && @link($from, $to);
    };
    $run = fetchRun(computerMount(), 'a.bin', ['on_conflict' => 'skip']);
    amountDrive($run);
    expect($run->refresh()->files_done)->toBe(0)->and(file_get_contents(amountSitePath('assets/files/in/a.bin')))->toBe('mine')->and(partFiles())->toBe([]);
})->with(['links' => true, 'no links' => false]);

it('does not replace a file that took the name while the rest was coming', function () {
    $c = breakingComputer(['a.bin' => blocks(2 * BLOCK)]);
    $run = fetchRun(computerMount(), 'a.bin', ['on_conflict' => 'skip']);
    $c->onBlock = fn (int $n) => $n === 1 && amountSite(['assets/files/in/a.bin' => 'mine']);
    amountDrive($run);
    expect($run->refresh()->files_done)->toBe(0)->and(file_get_contents(amountSitePath('assets/files/in/a.bin')))->toBe('mine')
        ->and(partFiles())->toBe([]);
});

it('waits for a computer that sleeps, without a worker, and goes on when it is back', function () {
    $data = blocks(3 * BLOCK);
    $c = breakingComputer(['a.bin' => $data]);
    $c->breaks = [2, 0, 0, 0, 0, 0, 0];
    $run = fetchRun(computerMount());
    expect(amountDrive($run))->toBeFalse();
    $run->refresh();

    expect($run->status)->toBe(Run::WAITING)->and($run->isActive())->toBeTrue()->and($run->files_failed)->toBe(0)
        ->and($run->message)->toContain('Waiting for the computer')->and($run->waitsUntil() - time())->toBeBetween(290, 300)
        ->and(array_sum($this->slept))->toBe(5 + 15 + 45)->and(partFiles())->toHaveCount(1);

    // An hour of silence is no reason to take it for a dead worker, or to try before its time.
    Run::query()->whereKey($run->getKey())->update(['heartbeat_at' => now()->subHours(2)]);
    expect((new Runs())->reapStale())->toBe(0)->and((new Runs())->wakeWaiting())->toBe(0);

    $waits = [];
    foreach ([1, 2, 3] as $i) {
        $run = wake($run);
        $waits[] = (int) round(($run->waitsUntil() - time()) / 60);
    }
    expect($waits)->toBe([15, 60, 60])->and($run->status)->toBe(Run::WAITING)->and((int) $run->bytes_done)->toBe(2 * BLOCK);

    $c->breaks = [];
    $run = wake($run);
    expect($run->status)->toBe(Run::DONE)->and(end($c->sessions)['blocks'])->toBe([2])
        ->and((int) $run->bytes_done)->toBe(3 * BLOCK)
        ->and(file_get_contents(amountSitePath('assets/files/in/a.bin')) === $data)->toBeTrue();
});

it('holds no task while it waits, and the scheduler queues it when its time has come', function () {
    config(['cms.settings.aMount.queue.driver' => 'system']);
    $c = breakingComputer(['a.bin' => blocks(2 * BLOCK)]);
    $run = fetchRun(computerMount());
    $task = SystemCliTask::query()->where('target', $run->uuid)->first() ?? SystemQueue::enqueue($run);
    $task->update(['status' => 'running']);
    $c->breaks = [1, 0, 0, 0, 0];
    $said = (new SyncHandler())->execute($task);
    $task->update(['status' => 'done']);
    $queued = fn () => SystemCliTask::query()->where('target', $run->uuid)->where('status', 'queued')->count();

    expect($said['result']['status'])->toBe(Run::WAITING)->and($said['message'])->toContain('Waiting for the computer')->and($queued())->toBe(0);

    $payload = $run->refresh()->payload_json;
    $payload['retry']['until'] = time() - 1;
    $run->update(['payload_json' => $payload]);
    expect((new Runs())->tick()['woken'])->toBe(1)->and($queued())->toBe(1)->and($run->refresh()->status)->toBe(Run::UPLOADING);
    expect((new Runs())->tick()['woken'])->toBe(0)->and($queued())->toBe(1);

    $c->breaks = [];
    (new SyncHandler())->execute(SystemCliTask::query()->where('target', $run->uuid)->where('status', 'queued')->first());
    expect($run->refresh()->status)->toBe(Run::DONE)->and(end($c->sessions)['blocks'])->toBe([1]);
});

it('waits with an upload too, when the computer is offline from the start', function () {
    $c = breakingComputer();
    amountSite(['assets/files/up/a.bin' => 'abc']);
    $rule = amountRule(computerMount(), 2, 'assets/files/up');
    $c->offline = true;
    $run = amountSync($rule);
    expect($run->status)->toBe(Run::WAITING)->and(FileEntry::query()->first()->attempts)->toBe(0)
        ->and(Runs::activeRunOf($rule)?->uuid)->toBe($run->uuid);
    $c->offline = false;
    expect(wake($run)->status)->toBe(Run::DONE)->and(file_get_contents($c->root . '/a.bin'))->toBe('abc');
});

it('tries at once when the manager asks, and starts with the short waits again', function () {
    config(['cms.settings.aMount.queue.driver' => 'system']);
    $c = breakingComputer(['a.bin' => blocks(3 * BLOCK)]);
    $c->breaks = [2, 0, 0, 0, 0, 0, 0, 0, 0, 0];
    $run = fetchRun(computerMount());
    amountDrive($run);
    $run = wake(wake($run->refresh()));
    expect((int) round(($run->waitsUntil() - time()) / 60))->toBe(60);
    SystemCliTask::query()->update(['status' => 'done']);
    $queued = fn () => SystemCliTask::query()->where('target', $run->uuid)->where('status', 'queued')->count();
    $retry = fn () => amountAnswer((new RunController())->retry($run->uuid));

    AmountTestCore::$loginUserId = 3;
    amountUser(3);
    expect($retry()[0])->toBe(404)->and($queued())->toBe(0);

    AmountTestCore::$loginUserId = 2;
    [$status, $body] = $retry();
    // What is here already stays on the page while the first block is on its way.
    expect($status)->toBe(200)->and($body['run']['status'])->toBe(Run::UPLOADING)->and($body['run']['bytes_done'])->toBe(2 * BLOCK)
        ->and($body['run']['waits_until'])->toBeNull()->and($queued())->toBe(1);
    expect($retry()[0])->toBe(200)->and($queued())->toBe(1);

    // Still asleep: the quick tries again, then five minutes and not an hour.
    $this->slept = [];
    amountDrive($run->refresh());
    expect($run->refresh()->status)->toBe(Run::WAITING)->and(array_sum($this->slept))->toBe(65)
        ->and($run->waitsUntil() - time())->toBeBetween(290, 300);

    $c->breaks = [];
    $retry();
    amountDrive($run->refresh());
    expect($run->refresh()->status)->toBe(Run::DONE)->and(end($c->sessions)['blocks'])->toBe([2]);

    // Nothing to try: a finished run is answered as it is.
    expect($retry()[1]['run']['status'])->toBe(Run::DONE);
});

it('puts a long file down before the queue kills the task, and goes on in the next one', function (bool $up) {
    $size = 5 * BLOCK + 9;
    $c = breakingComputer($up ? [] : ['a.bin' => blocks($size)]);
    $mount = computerMount();
    amountSite($up ? ['assets/files/up/a.bin' => blocks($size)] : []);
    $run = $up ? amountRun(amountRule($mount, 2, 'assets/files/up')) : fetchRun($mount);

    for ($slices = 1; !(new Syncer($run->refresh()))->work(null, 0.0) && $slices < 9; $slices++) {
        expect($run->refresh()->status)->toBe(Run::UPLOADING)->and($run->payload_json['retry']['total'])->toBe(0);
    }

    expect($slices)->toBe(2)->and($run->refresh()->status)->toBe(Run::DONE)->and($run->bytes_done)->toBe($size)
        ->and(array_merge(...$c->carried()))->toBe(range(0, 5))->and($this->slept)->toBe([])->and(partFiles())->toBe([])
        ->and(sha1_file($up ? $c->root . '/a.bin' : amountSitePath('assets/files/in/a.bin')))->toBe(sha1(blocks($size)));
})->with(['from a computer' => false, 'to a computer' => true]);

it('does not put down a file that an old computer would send from the start again', function (bool $up) {
    $c = breakingComputer($up ? [] : ['a.bin' => blocks(5 * BLOCK)]);
    $c->old = true;
    $mount = computerMount();
    amountSite($up ? ['assets/files/up/a.bin' => blocks(5 * BLOCK)] : []);
    $run = $up ? amountRun(amountRule($mount, 2, 'assets/files/up')) : fetchRun($mount);

    expect((new Syncer($run))->work(null, 0.0))->toBeTrue()->and($run->refresh()->status)->toBe(Run::DONE);
})->with(['from a computer' => false, 'to a computer' => true]);

it('is queued even while the task that gave up on it has not ended yet', function () {
    config(['cms.settings.aMount.queue.driver' => 'system']);
    $c = breakingComputer(['a.bin' => blocks(2 * BLOCK)]);
    $c->breaks = [1, 0, 0, 0];
    $run = fetchRun(computerMount());
    $task = SystemCliTask::query()->where('target', $run->uuid)->first() ?? SystemQueue::enqueue($run);
    $task->update(['status' => 'running']);
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::WAITING)->and((new Runs())->retryNow($run))->toBeTrue()
        ->and(SystemCliTask::query()->where('target', $run->uuid)->where('status', 'queued')->count())->toBe(1);
});

it('waits no longer once the computer answered to something else on the same mount', function (string $what) {
    config(['cms.settings.aMount.queue.driver' => 'system']);
    $c = breakingComputer(['a.bin' => blocks(2 * BLOCK), 'b.bin' => 'b']);
    $mount = computerMount();
    $elsewhere = computerMount();
    $c->breaks = array_merge([1], array_fill(0, 12, 0));
    amountDrive($run = fetchRun($mount));
    amountDrive($foreign = fetchRun($elsewhere));
    expect($run->refresh()->status)->toBe(Run::WAITING)->and($foreign->refresh()->status)->toBe(Run::WAITING);

    // No answer, no wake.
    $c->offline = true;
    expect((new Mounts(Actor::for(2)))->test($mount)['ok'])->toBeFalse()->and($run->refresh()->status)->toBe(Run::WAITING);
    $c->offline = false;
    $c->breaks = [];

    match ($what) {
        'test' => (new Mounts(Actor::for(2)))->test($mount),
        'count' => amountDrive((new Runs())->measure($mount, 2)),
        'transfer' => amountDrive(fetchRun($mount, 'b.bin')),
    };
    expect($run->refresh()->status)->toBe(Run::UPLOADING)->and($foreign->refresh()->status)->toBe(Run::WAITING)
        ->and(SystemCliTask::query()->where('target', $run->uuid)->where('status', 'queued')->count())->toBeGreaterThan(0);
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::DONE);
})->with(['test', 'count', 'transfer']);

it('can be cancelled while it waits, which removes its part', function () {
    $c = breakingComputer(['a.bin' => blocks(2 * BLOCK)]);
    $c->breaks = [1, 0, 0, 0, 0];
    $run = fetchRun(computerMount());
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::WAITING)->and(partFiles())->toHaveCount(1);
    (new Runs())->cancel($run);
    expect($run->refresh()->status)->toBe(Run::CANCELLED)->and(partFiles())->toBe([])->and((new Runs())->wakeWaiting())->toBe(0);
});

it('removes the part of a run cancelled while it works', function () {
    $c = breakingComputer(['a.bin' => blocks(3 * BLOCK)]);
    $run = fetchRun(computerMount());
    $c->onBlock = fn (int $n) => $n === 1 && (new Runs())->cancel(Run::query()->find($run->getKey()));
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::CANCELLED)->and(partFiles())->toBe([])
        ->and(file_exists(amountSitePath('assets/files/in/a.bin')))->toBeFalse();
});

it('removes the part of a run cancelled just when its line breaks', function () {
    $c = breakingComputer(['a.bin' => blocks(3 * BLOCK)]);
    $c->breaks = [2];
    $run = fetchRun(computerMount());
    // Cancelled behind the worker's back while it holds the part.
    $c->onBlock = fn (int $n) => $n === 1 && Run::query()->whereKey($run->getKey())->update(['status' => Run::CANCELLED]);
    Patience::$sleep = fn () => null;
    $drive = new Elcreator\aMount\Services\Syncer($run);
    $drive->heartbeatEvery = 3600.0;
    $drive->work();
    expect($run->refresh()->status)->toBe(Run::CANCELLED)->and($c->carried())->toBe([[0, 1]])->and(partFiles())->toBe([]);
});

it('gives up after so many tries in all, however far each one gets', function () {
    config(['cms.settings.aMount.limits.computer_attempts' => 2]);
    $c = breakingComputer(['a.bin' => blocks(4 * BLOCK)]);
    $c->breaks = [1, 1, 1, 1];
    $run = fetchRun(computerMount());
    amountDrive($run);
    expect($run->refresh()->status)->toBe(Run::FAILED)->and($run->message)->toContain('Given up')->and($c->carried())->toHaveCount(2);
});

it('does not try again what the computer refused', function () {
    expect(Patience::transient(new RuntimeException('x', 0, new ComputerException('stalled', ''))))->toBeTrue()
        ->and(Patience::transient(new ComputerException('http_502', '')))->toBeTrue();

    foreach (['conflict', 'quota_exceeded', 'approval_pending', 'integrity', 'superseded', 'key_changed'] as $code) {
        expect(Patience::transient(new ComputerException($code, '')))->toBeFalse();
    }
    expect(Patience::transient(new RuntimeException('disk full')))->toBeFalse();
});
