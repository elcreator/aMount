<?php

use Elcreator\aMount\Mcp\Operations;
use Elcreator\aMount\Models\FileEntry;
use Elcreator\aMount\Models\Run;
use Elcreator\aMount\Services\Actor;
use Elcreator\aMount\Services\AmountException;
use Elcreator\aMount\Services\Delivery;
use Elcreator\aMount\Services\Runs;
use Elcreator\aMount\Services\Transfer;
use Illuminate\Container\Container;

/** eMCP's CallPermissions as far as aMount asks it; the real one is not installed here. */
final class FakeCallGate
{
    public static bool $destructive = false;

    public static bool $write = true;

    public static function destructiveAllowed(): bool
    {
        return self::$destructive;
    }

    public static function writeAllowed(): bool
    {
        return self::$write;
    }
}

/** An eMCP too old to say whether a call may write. */
final class FakeOldCallGate
{
    public static function destructiveAllowed(): bool
    {
        return true;
    }
}

/** A newer eMCP that answers for code itself. */
final class FakeNewCallGate
{
    public static function codeAllowed(): bool
    {
        return true;
    }
}

final class FakeScopePolicy
{
    public function requestHasScope(object $request, string $scope): bool
    {
        return in_array($scope, $request->scopes, true);
    }
}

/** An MCP call by a token with these scopes (none = a manager session). */
function amountGateToken(array $scopes, bool $codeTools = true): void
{
    Operations::$callGate = FakeCallGate::class;
    Operations::$scopePolicy = FakeScopePolicy::class;
    AmountTestCore::config()->set('cms.settings.eMCP.security.enable_code_tools', $codeTools);
    Container::getInstance()->instance('request', (object) ['scopes' => $scopes]);
}

function amountGateAgent(string $operation, array $args): array
{
    AmountTestCore::$loginUserId = 1;

    return Operations::$operation(Delivery::for(Actor::current()->userId()), $args);
}

function amountGateRefusal(callable $call): ?AmountException
{
    try {
        $call();
    } catch (AmountException $e) {
        return $e;
    }

    return null;
}

function amountGateDrive(string $uuid): Run
{
    $run = Run::query()->where('uuid', $uuid)->first();
    amountDrive($run);

    return $run->refresh();
}

beforeEach(function () {
    amountReset();
    FakeCallGate::$destructive = false;
    FakeCallGate::$write = true;
    // An administrator: may edit code, so only the call's own permission stands in the way.
    amountAdmin();
});

afterEach(function () {
    Operations::$callGate = '\\EvolutionCMS\\eMCP\\Support\\CallPermissions';
    Operations::$scopePolicy = '\\EvolutionCMS\\eMCP\\Services\\ScopePolicy';
    Container::getInstance()->forgetInstance('request');
});

it('allows code only when eMCP would allow a code tool for this call, and otherwise says no', function () {
    // No eMCP at all.
    Operations::$callGate = 'No\\Such\\Gate';
    expect(Operations::codeAllowed())->toBeFalse();

    amountGateToken(['mcp:write', 'mcp:code'], false);
    expect(Operations::codeAllowed())->toBeFalse();

    amountGateToken(['mcp:call', 'mcp:write']);
    expect(Operations::codeAllowed())->toBeFalse();

    amountGateToken(['mcp:write', 'mcp:code']);
    expect(Operations::codeAllowed())->toBeTrue();

    // A manager session has no token scopes; eMCP already allowed it to write.
    amountGateToken([]);
    expect(Operations::codeAllowed())->toBeTrue();

    FakeCallGate::$write = false;
    expect(Operations::codeAllowed())->toBeFalse();
    FakeCallGate::$write = true;

    amountGateToken(['mcp:write']);
    AmountTestCore::config()->set('cms.settings.eMCP.auth.require_scopes', false);
    expect(Operations::codeAllowed())->toBeTrue();
    AmountTestCore::config()->set('cms.settings.eMCP.auth.require_scopes', true);

    AmountTestCore::config()->set('cms.settings.eMCP.auth.code_scope', 'site:code');
    expect(Operations::codeAllowed())->toBeFalse();

    // No request to read scopes from, or no scope reader: closed.
    amountGateToken([]);
    Container::getInstance()->forgetInstance('request');
    expect(Operations::codeAllowed())->toBeFalse();
    amountGateToken([]);
    Operations::$scopePolicy = 'No\\Such\\Policy';
    expect(Operations::codeAllowed())->toBeFalse();

    Operations::$callGate = FakeOldCallGate::class;
    expect(Operations::codeAllowed())->toBeFalse();
    Operations::$callGate = FakeNewCallGate::class;
    expect(Operations::codeAllowed())->toBeTrue();
});

it('does not let amount.fetch write code for a token without the code scope', function () {
    $mount = amountMount(1);
    file_put_contents(amountRemoteRoot($mount) . '/evil.php', '<?php');
    $args = ['mount' => $mount->uuid, 'remote' => 'evil.php', 'to' => 'assets/files/game'];

    amountGateToken(['mcp:call', 'mcp:write']);
    $refused = amountGateRefusal(fn () => amountGateAgent('fetch', $args));

    expect($refused?->error)->toBe('run_refused')
        ->and($refused->getMessage())->toContain('mcp:code')
        ->and(is_dir(amountSitePath('assets/files/game')))->toBeFalse()
        ->and(Run::query()->count())->toBe(0)
        ->and(FileEntry::query()->count())->toBe(0);

    amountGateToken(['mcp:call', 'mcp:write', 'mcp:code']);
    $run = amountGateDrive(amountGateAgent('fetch', $args)['run']);

    expect($run->status)->toBe(Run::DONE)
        ->and($run->payload_json['allow_code'])->toBeTrue()
        ->and(is_file(amountSitePath('assets/files/game/evil.php')))->toBeTrue();
});

it('does not let amount.recall write code either, while the manager page still can', function () {
    $mount = amountMount(1);
    amountSite(['assets/files/shell.php' => '<?php']);
    $rule = amountRule($mount, 1);
    amountSync($rule);
    $id = amountEntry($rule, 'assets/files/shell.php')->getKey();

    amountGateToken(['mcp:call', 'mcp:write']);
    foreach ([['files' => [$id], 'to' => 'assets/files/copy'], ['files' => [$id]]] as $args) {
        expect(amountGateRefusal(fn () => amountGateAgent('recall', $args))?->getMessage())->toContain('mcp:code');
    }
    expect(is_file(amountSitePath('assets/files/copy/shell.php')))->toBeFalse();

    $run = (new Runs())->recall([$id], 1, ['to' => 'assets/files/copy']);
    amountDrive($run);
    expect(is_file(amountSitePath('assets/files/copy/shell.php')))->toBeTrue();
});

it('keeps the decision with the run, so the worker refuses too', function () {
    $mount = amountMount(1);
    amountSite(['assets/files/.htaccess' => 'Deny from all']);
    $rule = amountRule($mount, 1);
    amountSync($rule);
    $id = amountEntry($rule, 'assets/files/.htaccess')->getKey();

    $run = (new Runs())->recall([$id], 1, ['to' => 'assets/files/copy']);
    $run->forceFill(['payload_json' => ['allow_code' => false] + $run->payload_json])->save();
    amountDrive($run);

    expect($run->refresh()->status)->toBe(Run::FAILED)
        ->and($run->message)->toContain('may not write code')
        ->and(is_file(amountSitePath('assets/files/copy/.htaccess')))->toBeFalse();
});

it('keeps code and server configuration on the site when a move is not allowed to touch code', function () {
    $mount = amountMount(1);
    amountSite(['assets/files/up/.htaccess' => 'Deny from all', 'assets/files/up/a.txt' => 'a']);
    FakeCallGate::$destructive = true;

    amountGateToken(['mcp:call', 'mcp:write', 'mcp:destructive']);
    $run = amountGateDrive(amountGateAgent('deliver', ['path' => 'assets/files/up', 'mount' => $mount->uuid, 'move' => true])['run']);

    expect($run->files_done)->toBe(2)
        ->and($run->message)->toContain('kept on the site')
        ->and(is_file(amountSitePath('assets/files/up/.htaccess')))->toBeTrue()
        ->and(is_file(amountSitePath('assets/files/up/a.txt')))->toBeFalse();
});

it('refuses move, overwrite and delete_remote without the destructive permission', function () {
    amountGateToken(['mcp:call', 'mcp:write', 'mcp:code']);

    foreach ([
        ['deliver', ['path' => 'assets/files', 'move' => true]],
        ['recall', ['files' => [1], 'overwrite' => true]],
        ['recall', ['files' => [1], 'delete_remote' => true]],
        ['fetch', ['mount' => 'x', 'remote' => 'a', 'to' => 'assets/files', 'delete_remote' => true]],
    ] as [$operation, $args]) {
        expect(amountGateRefusal(fn () => amountGateAgent($operation, $args))?->error)->toBe('destructive_denied', $operation);
    }
});

it('deletes a remote file only with the destructive permission, confirmed or not', function () {
    $mount = amountMount(1);
    amountSite(['assets/files/a.txt' => 'a']);
    $rule = amountRule($mount, 1);
    amountSync($rule);
    $entry = amountEntry($rule, 'assets/files/a.txt');
    $remote = amountRemoteRoot($mount) . '/' . $entry->remote_path;
    $args = ['file' => $entry->getKey(), 'confirm' => true];
    expect(is_file($remote))->toBeTrue();

    amountGateToken(['mcp:call', 'mcp:write']);
    expect(amountGateRefusal(fn () => amountGateAgent('deleteRemote', $args))?->error)->toBe('destructive_denied');

    // No eMCP to ask: closed.
    Operations::$callGate = 'No\\Such\\Gate';
    expect(amountGateRefusal(fn () => amountGateAgent('deleteRemote', $args))?->error)->toBe('destructive_denied')
        ->and(is_file($remote))->toBeTrue()
        ->and(FileEntry::query()->count())->toBe(1);

    amountGateToken(['mcp:call', 'mcp:write', 'mcp:destructive']);
    FakeCallGate::$destructive = true;
    amountGateAgent('deleteRemote', $args);

    expect(is_file($remote))->toBeFalse()->and(FileEntry::query()->count())->toBe(0);
});

it('refuses an invalid recall destination instead of restoring in place', function () {
    expect(amountGateRefusal(fn () => Delivery::for(1)->recall([1], '../outside'))?->error)->toBeIn(['not_found', 'invalid']);
});

it('refuses a stored path that climbs out of the destination folder', function () {
    $entry = new FileEntry(['local_path' => 'assets/files/../../x.txt']);

    expect(fn () => Transfer::destination(Actor::for(1)->scope(), $entry, 'assets/files', false))
        ->toThrow(RuntimeException::class, 'not a valid path');
});
