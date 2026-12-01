<?php

use Elcreator\aMount\Models\Mount;
use Elcreator\aMount\Models\Rule;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Services\AmountException;
use Elcreator\aMount\Services\Delivery;

beforeEach(fn () => amountReset());

function amountFetchMount(int $user, array $files = ['pack/a.txt' => 'a', 'pack/img/b.txt' => 'b']): Mount
{
    $mount = amountMount($user);

    foreach ($files as $path => $contents) {
        amountEnsureDir(dirname(amountRemoteRoot($mount) . '/' . $path));
        file_put_contents(amountRemoteRoot($mount) . '/' . $path, $contents);
    }

    return $mount;
}

function amountFetchError(int $user, Mount $mount, string $to, string $remote = 'pack'): ?AmountException
{
    try {
        Delivery::for($user)->fetch($mount->uuid, $remote, $to);
    } catch (AmountException $e) {
        return $e;
    }

    return null;
}

it('creates a missing destination folder for a fetch', function () {
    amountUser(2);
    $mount = amountFetchMount(2);

    $result = Delivery::for(2)->fetch($mount->uuid, 'pack', 'assets/games/new-game', ['recursive' => true]);
    $run = Run::query()->where('uuid', $result['run'])->first();
    amountDrive($run);

    expect($run->refresh()->status)->toBe(Run::DONE)
        ->and(file_get_contents(amountSitePath('assets/games/new-game/a.txt')))->toBe('a')
        ->and(file_get_contents(amountSitePath('assets/games/new-game/img/b.txt')))->toBe('b');
});

it('creates the folder only where the manager may', function (array $permissions, ?string $root, array $groups, string $to) {
    amountUser(2, $permissions, $groups, null, $root);
    $mount = amountFetchMount(2);
    amountEnsureDir(amountSitePath('assets/plugins'));

    $e = amountFetchError(2, $mount, $to);

    expect($e?->error)->toBeIn(['path_denied', 'modify_denied'])
        ->and(file_exists(amountSitePath($to)))->toBeFalse()
        ->and(Rule::query()->count())->toBe(0);
})->with([
    'a protected folder' => [['amount', 'file_manager'], null, [], 'assets/plugins/new/deeper'],
    'outside the root' => [['amount', 'file_manager'], 'assets/files', [], 'assets/elsewhere'],
    'no file manager' => [['amount'], null, [], 'assets/files/new'],
    'a top-level entry of a restricted root' => [['amount', 'file_manager'], 'assets', [5], 'assets/newtop'],
]);

it('leaves no folder behind when the fetch is refused', function () {
    amountUser(2);
    $mount = amountFetchMount(2, ['pack/x.php' => '<?php']);

    expect(amountFetchError(2, $mount, 'assets/new/one', 'nothing-there')?->error)->toBe('not_found')
        // The account may not edit code, so the run is refused after the folder was made.
        ->and(amountFetchError(2, $mount, 'assets/new/one')?->error)->toBe('run_refused')
        ->and(file_exists(amountSitePath('assets/new')))->toBeFalse()
        ->and(Rule::query()->count())->toBe(0);
});

it('does not create a folder through a file', function () {
    amountUser(2);
    $mount = amountFetchMount(2);
    amountSite(['assets/files/plain' => 'x']);

    expect(amountFetchError(2, $mount, 'assets/files/plain/sub')?->error)->toBe('folder_failed')
        ->and(file_get_contents(amountSitePath('assets/files/plain')))->toBe('x');
});
