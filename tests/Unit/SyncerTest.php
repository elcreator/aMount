<?php

use Elcreator\aMount\Models\FileEntry;
use Elcreator\aMount\Models\Rule;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Services\Runs;
use Elcreator\aMount\Services\Syncer;
use Elcreator\aMount\Support\Paths;
use Elcreator\aMount\Support\Principal;

beforeEach(fn () => amountReset());

function amountSyncerSetup(array $files = ['assets/files/a.txt' => 'alpha', 'assets/files/sub/b.txt' => 'bravo!'], array $rule = []): array
{
    $user = amountAdmin();
    $mount = amountMount();
    amountSite($files);
    $r = amountRule($mount, $user, 'assets/files', $rule);

    return [$user, $mount, $r];
}

it('scans, uploads and verifies', function () {
    [, $mount, $rule] = amountSyncerSetup();

    $run = amountSync($rule);

    expect($run->status)->toBe(Run::DONE)
        ->and($run->files_total)->toBe(2)
        ->and($run->files_done)->toBe(2)
        ->and($run->bytes_done)->toBe(11)
        ->and(amountRemoteFiles($mount))->toBe(['a.txt', 'sub/b.txt']);

    $entry = amountEntry($rule, 'assets/files/a.txt');
    expect($entry->status)->toBe(FileEntry::UPLOADED)->and($entry->remote_path)->toBe('a.txt');
    expect($rule->fresh()->last_run_at)->not->toBeNull();
});

it('does not upload unchanged files again, but uploads changed ones', function () {
    [, $mount, $rule] = amountSyncerSetup();
    amountSync($rule);

    $remote = amountRemoteRoot($mount) . '/a.txt';
    file_put_contents($remote, 'tampered-marker');

    $second = amountSync($rule);
    expect($second->files_total)->toBe(0)->and(file_get_contents($remote))->toBe('tampered-marker');

    amountSite(['assets/files/a.txt' => ['alpha-changed', time() - 1800]]);
    $third = amountSync($rule);

    expect($third->files_done)->toBe(1)->and(file_get_contents($remote))->toBe('alpha-changed');
});

it('honours min_age, size limits and include/exclude', function () {
    [, $mount, $rule] = amountSyncerSetup([
        'assets/files/old.sql' => 'xxxx',
        'assets/files/fresh.sql' => ['yyyy', time()],
        'assets/files/skip.tmp' => 'zzzz',
        'assets/files/big.sql' => str_repeat('b', 100),
        'assets/files/note.txt' => 'n',
    ], ['min_age' => 60, 'include_json' => ['*.sql', '*.tmp'], 'exclude_json' => ['*.tmp'], 'max_size' => 50]);

    amountSync($rule);

    expect(amountRemoteFiles($mount))->toBe(['old.sql']);
});

it('keeps the local file in copy mode and removes it after verification in move mode', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/a.txt' => 'alpha'], ['mode' => Rule::MODE_MOVE]);

    amountSync($rule);

    expect(file_exists(amountSitePath('assets/files/a.txt')))->toBeFalse()
        ->and(amountRemoteFiles($mount))->toBe(['a.txt'])
        ->and(amountEntry($rule, 'assets/files/a.txt')->local_removed)->toBeTrue();
});

it('never deletes a local file that changed while it was uploading', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/a.txt' => str_repeat('a', 4096)], ['mode' => Rule::MODE_MOVE]);

    // The report callback fires after the file is read but is also the only
    // hook that runs during the upload: touch the file there.
    $touched = false;
    amountSync($rule, null, null, function () use (&$touched) {
        if (!$touched && is_file(amountSitePath('assets/files/a.txt'))) {
            $touched = true;
            touch(amountSitePath('assets/files/a.txt'), time() + 5);
        }
    });

    // Either the hook ran in time (file kept) or the upload had already finished (file removed);
    // what must never happen is a kept-changed file marked as removed.
    $entry = amountEntry($rule, 'assets/files/a.txt');
    expect($entry->local_removed)->toBe(!file_exists(amountSitePath('assets/files/a.txt')));
});

it('keeps a move rule file when it is not allowed to be modified', function () {
    $user = amountUser(5, ['amount']); // may use the module, but has no file_manager
    $mount = amountMount();
    amountSite(['assets/files/a.txt' => 'alpha']);
    $rule = amountRule($mount, $user, 'assets/files', ['mode' => Rule::MODE_MOVE]);

    $run = amountSync($rule);

    // Without file_manager the folder is not visible at all: the run fails.
    expect($run->status)->toBe(Run::FAILED)->and(file_exists(amountSitePath('assets/files/a.txt')))->toBeTrue();
});

it('expires remote copies past their retention', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/a.txt' => 'alpha'], ['retention_days' => 7]);
    amountSync($rule);

    FileEntry::query()->update(['uploaded_at' => now()->subDays(8)]);
    amountSync($rule);

    expect(amountRemoteFiles($mount))->toBe([])
        ->and(amountEntry($rule, 'assets/files/a.txt')->status)->toBe(FileEntry::EXPIRED);

    // An expired, unchanged file is not uploaded again on the next scan.
    amountSync($rule);
    expect(amountRemoteFiles($mount))->toBe([]);
});

it('mirrors local deletions to the store when asked', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/a.txt' => 'alpha', 'assets/files/b.txt' => 'bravo'], ['mirror_deletes' => true]);
    amountSync($rule);

    unlink(amountSitePath('assets/files/a.txt'));
    amountSync($rule);

    expect(amountRemoteFiles($mount))->toBe(['b.txt'])
        ->and(amountEntry($rule, 'assets/files/a.txt')->status)->toBe(FileEntry::EXPIRED);
});

it('does not mirror deletions when the option is off', function () {
    [, $mount, $rule] = amountSyncerSetup();
    amountSync($rule);

    unlink(amountSitePath('assets/files/a.txt'));
    amountSync($rule);

    expect(amountRemoteFiles($mount))->toContain('a.txt');
});

it('stops when cancelled mid-run and uploads nothing more', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/a.txt' => 'a', 'assets/files/b.txt' => 'b', 'assets/files/c.txt' => 'c']);

    $run = amountRun($rule);
    $cancelled = false;

    amountDrive($run, null, function () use (&$cancelled, $run) {
        if (!$cancelled && $run->files_done >= 1) {
            $cancelled = true;
            (new Runs())->cancel(Run::query()->find($run->getKey()));
        }
    });

    $run->refresh();
    expect($run->status)->toBe(Run::CANCELLED)
        ->and(count(amountRemoteFiles($mount)))->toBeLessThan(3)
        ->and(count(amountRemoteFiles($mount)))->toBeGreaterThanOrEqual(1);
});

it('aborts a file that is streaming when the run is cancelled and leaves no remote file behind', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/big.bin' => str_repeat('x', 300000)]);

    $run = amountRun($rule);
    $report = function (string $step, int $percent, string $message) use ($run) {
        if (str_starts_with($message, 'Uploading')) {
            (new Runs())->cancel(Run::query()->find($run->getKey()));
        }
    };
    amountDrive($run, null, $report);

    expect($run->refresh()->status)->toBe(Run::CANCELLED)
        ->and(amountRemoteFiles($mount))->toBe([])
        ->and(amountEntry($rule, 'assets/files/big.bin')->status)->toBe(FileEntry::PENDING);
});

it('returns false when the budget is spent and resumes in the next slice', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/a.txt' => 'a', 'assets/files/b.txt' => 'b', 'assets/files/c.txt' => 'c']);

    $run = amountRun($rule);

    expect(amountDrive($run, 0.0))->toBeFalse();
    expect(count(amountRemoteFiles($mount)))->toBe(1);

    while (!amountDrive($run, 0.0)) {
        // keep slicing
    }

    expect($run->refresh()->status)->toBe(Run::DONE)->and(amountRemoteFiles($mount))->toBe(['a.txt', 'b.txt', 'c.txt']);
});

it('fails the run when the owner has lost access', function () {
    [$user, $mount, $rule] = amountSyncerSetup();
    $other = amountUser(7);
    $rule->update(['owner_id' => $other]);
    amountRevoke($other, 'amount');

    $run = amountSync($rule);

    expect($run->status)->toBe(Run::FAILED)
        ->and($run->message)->toContain('permission')
        ->and(amountRemoteFiles($mount))->toBe([]);
});

it('fails the run when the owner account is blocked', function () {
    [, $mount, $rule] = amountSyncerSetup();
    $other = amountUser(7);
    $rule->update(['owner_id' => $other]);
    Illuminate\Database\Capsule\Manager::table('user_attributes')->where('internalKey', $other)->update(['blocked' => 1]);

    expect(amountSync($rule)->status)->toBe(Run::FAILED)->and(amountRemoteFiles($mount))->toBe([]);
});

it('never uploads files the owner cannot see', function () {
    $user = amountUser(7, ['amount', 'file_manager']);
    $mount = amountMount();
    amountSite([
        'assets/files/open.txt' => 'open',
        'assets/files/secret/hidden.txt' => 'hidden',
        'assets/files/secret/deeper/more.txt' => 'more',
        'assets/files/restricted.txt' => 'res',
    ]);
    amountRestrict('assets/files/secret', 9);
    amountRestrict('assets/files/restricted.txt', 9);
    $rule = amountRule($mount, $user);

    amountSync($rule);

    expect(amountRemoteFiles($mount))->toBe(['u7/open.txt']);
});

it('refuses a rule folder the owner cannot see', function () {
    $user = amountUser(7, ['amount', 'file_manager']);
    $mount = amountMount();
    amountSite(['assets/files/secret/hidden.txt' => 'hidden']);
    amountRestrict('assets/files/secret', 9);
    $rule = amountRule($mount, $user, 'assets/files/secret');

    $run = amountSync($rule);

    expect($run->status)->toBe(Run::FAILED)->and(amountRemoteFiles($mount))->toBe([]);
});

it('re-checks visibility per file when a restriction appears after the scan', function () {
    $user = amountUser(7, ['amount', 'file_manager']);
    $mount = amountMount();
    amountSite(['assets/files/a.txt' => 'a', 'assets/files/b.txt' => 'b']);
    $rule = amountRule($mount, $user);

    $run = amountRun($rule);
    amountDrive($run, 0.0); // scan + first file

    amountRestrict('assets/files/b.txt', 9);
    while (!amountDrive($run, 0.0)) {
    }

    expect(amountRemoteFiles($mount))->toBe(['u7/a.txt'])
        ->and(amountEntry($rule, 'assets/files/b.txt')->status)->toBe(FileEntry::FAILED);
});

it('uploads a single-file rule', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/dump.sql' => 'dump', 'assets/files/other.txt' => 'o'], []);
    $rule->update(['local_path' => 'assets/files/dump.sql']);

    amountSync($rule->fresh());

    expect(amountRemoteFiles($mount))->toBe(['dump.sql']);
});

it('builds remote prefixes with mount root, jail and rule prefix', function () {
    $mount = amountMount(null, ['root' => 'backups']);
    $manager = Principal::forUser(amountAdmin());
    $editor = Principal::forUser(amountUser(7));
    $rule = amountRule($mount, 7, 'assets/files', ['remote_prefix' => 'site/db']);

    expect(Syncer::remotePrefix($rule, $mount, $manager))->toBe('backups/site/db')
        ->and(Syncer::remotePrefix($rule, $mount, $editor))->toBe('backups/u7/site/db');

    $personal = amountMount(7);
    expect(Syncer::remotePrefix($rule, $personal, $editor))->toBe('site/db');

    $rule->remote_prefix = 'a/../b';
    expect(fn () => Syncer::remotePrefix($rule, $mount, $manager))->toThrow(RuntimeException::class);
});

it('puts a non-manager under the jail on a site mount', function () {
    $user = amountUser(7);
    $mount = amountMount();
    amountSite(['assets/files/a.txt' => 'a']);
    $rule = amountRule($mount, $user);

    amountSync($rule);

    expect(amountRemoteFiles($mount))->toBe(['u7/a.txt']);
});

it('records failures per file and fails the run only when nothing succeeded', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/a.txt' => 'a']);
    // A folder where the object should go makes that one write fail.
    mkdir(amountRemoteRoot($mount) . '/a.txt');

    // The local adapter lets PHP's own warning through; the failure is what is asserted.
    set_error_handler(static fn () => true);
    $run = amountSync($rule);
    restore_error_handler();

    expect($run->status)->toBe(Run::FAILED)
        ->and($run->files_failed)->toBe(1)
        ->and(amountEntry($rule, 'assets/files/a.txt')->status)->toBe(FileEntry::FAILED)
        ->and(amountEntry($rule, 'assets/files/a.txt')->attempts)->toBe(1);
});

it('moves next_run_at forward by the interval when a run ends', function () {
    [, , $rule] = amountSyncerSetup(['assets/files/a.txt' => 'a'], ['interval_minutes' => 30]);

    amountSync($rule);

    $next = $rule->fresh()->next_run_at;
    expect($next)->not->toBeNull()->and($next->diffInMinutes(now(), true))->toBeGreaterThan(28);
});

it('says which files it left out for their Windows device names, and why', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Windows cannot hold such names.');
    }

    [, $mount, $rule] = amountSyncerSetup([
        'assets/files/a.txt' => 'a',
        'assets/files/CON.txt' => 'device',
        'assets/files/sub/com1' => 'device',
        'assets/files/nul/inside.txt' => 'inside',
        'assets/files/aux.tmp' => 'excluded',
    ], ['exclude_json' => ['*.tmp']]);

    $run = amountSync($rule);

    expect(amountRemoteFiles($mount))->toBe(['a.txt'])
        ->and($run->status)->toBe(Run::DONE)
        ->and($run->message)->toContain('Not transferred (Windows device name): 3 - ')->toContain('assets/files/CON.txt')
        ->and($run->payload_json['not_transferred']['count'])->toBe(3);

    $paths = array_column($run->payload_json['not_transferred']['files'], 'path');
    sort($paths);

    expect($paths)->toBe(['assets/files/CON.txt', 'assets/files/nul/', 'assets/files/sub/com1'])
        ->and($run->payload_json['not_transferred']['files'][0]['reason'])->toContain('device name');

    // Said again on the next run, also when there is nothing else to upload.
    expect(amountSync($rule)->message)->toStartWith('Nothing to upload.')->toContain('Not transferred');
});

it('does not name a left-out file the owner cannot see', function () {
    if (PHP_OS_FAMILY === 'Windows') {
        $this->markTestSkipped('Windows cannot hold such names.');
    }

    $user = amountUser(7, ['amount', 'file_manager']);
    $mount = amountMount();
    amountSite(['assets/files/a.txt' => 'a', 'assets/files/CON.txt' => 'device']);
    amountRestrict('assets/files/CON.txt', 9);

    $run = amountSync(amountRule($mount, $user));

    expect($run->message)->not->toContain('CON')->and($run->payload_json)->toBeNull();
});

it('counts a file once when the worker was killed in the middle of it', function () {
    [$user, , $rule] = amountSyncerSetup(['assets/files/a.txt' => 'alpha', 'assets/files/b.txt' => str_repeat('b', 4000)]);
    $run = amountRun($rule);
    amountDrive($run, 0.0); // one file

    expect($run->refresh()->status)->toBe(Run::UPLOADING)->and($run->bytes_done)->toBe(5);

    // What the killed worker's last heartbeat left; the scheduler then queues the run again.
    Run::query()->whereKey($run->getKey())->update(['bytes_done' => 5 + 3000]);
    amountEntry($rule, 'assets/files/b.txt')->forceFill(['status' => FileEntry::UPLOADING])->save();
    amountDrive($run->refresh());

    expect($run->refresh()->status)->toBe(Run::DONE)->and($run->bytes_done)->toBe(4005)->and($run->bytes_total)->toBe(4005)
        ->and($run->message)->toBe('Uploaded 2 file(s), ' . Paths::bytes(4005) . '.');

    $ids = FileEntry::query()->orderBy('id')->pluck('id')->all();
    $down = (new Runs())->recall($ids, $user, ['to' => 'assets/files/back']);
    amountDrive($down, 0.0);
    expect($down->refresh()->bytes_done)->toBe(5);
    Run::query()->whereKey($down->getKey())->update(['bytes_done' => 5 + 3000]);
    amountDrive($down->refresh());

    expect($down->refresh()->status)->toBe(Run::DONE)->and($down->bytes_done)->toBe(4005);
});

it('does not say that the bytes of failed files were uploaded', function () {
    [, $mount, $rule] = amountSyncerSetup(['assets/files/a.txt' => 'alpha', 'assets/files/b.txt' => str_repeat('b', 4000)]);
    @mkdir(amountRemoteRoot($mount) . '/b.txt'); // a folder has the name

    $run = amountSync($rule);

    expect($run->files_failed)->toBe(1)->and($run->message)->toBe('Uploaded 1 file(s), ' . Paths::bytes(5) . '; 1 failed.');
});
