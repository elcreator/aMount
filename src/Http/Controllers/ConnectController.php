<?php

namespace Elcreator\aMount\Http\Controllers;

use Elcreator\aMount\Cloud\Apps;
use Elcreator\aMount\Cloud\Grants;
use Elcreator\aMount\Cloud\OAuth;
use Elcreator\aMount\Computer\Connect;
use Elcreator\aMount\Services\AmountException;
use Elcreator\aMount\Services\Mounts;
use Elcreator\aMount\Support\Lang;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * "Connect" for Google Drive, OneDrive and Dropbox ({@see OAuth}), and what an administrator sets up
 * once for it ({@see Apps}). The set-up is for administrators proper, not for everybody holding
 * `amount_manage`: a service account kept "for administrators" must not be opened by anyone else.
 */
final class ConnectController extends Controller
{
    private const SESSION_KEY = 'amount_connect';

    // --- A manager's connection -----------------------------------------------------------------

    /** GET: off to the provider's consent page; the verifier stays in this session. */
    public function start(Request $request): RedirectResponse
    {
        $driver = (string) $request->query('driver', '');
        $uuid = (string) $request->query('mount', '');

        try {
            if (!$this->actor()->mayUse()) {
                throw AmountException::forbidden();
            }

            $client = Apps::client($driver) ?? throw AmountException::invalid('error_connect_no_app');

            if ($uuid !== '') {
                $this->editable($uuid, $driver);
            }
        } catch (AmountException $e) {
            return $this->backToPage($request, 'failed', $e->getMessage(), $driver, $uuid);
        }

        $pkce = OAuth::pkce();
        $pending = [
            'driver' => $driver,
            'mount' => $uuid,
            'access' => $driver !== 'onedrive' ? '' : ((string) $request->query('access', '') === 'full' ? 'full' : 'app_folder'),
            'client_id' => $client['client_id'],
            'redirect_uri' => $this->redirectUri($request),
            'state' => OAuth::state($pkce['state'], $this->moduleUrl($request) . '/connect/callback'),
            'verifier' => $pkce['verifier'],
            'user' => $this->actor()->userId(),
            'at' => time(),
        ];
        $_SESSION[self::SESSION_KEY] = $pending;

        return new RedirectResponse(OAuth::authorizeUrl($driver, $client, $pending['redirect_uri'], $pending['state'], $pkce['challenge'], $pending['access']));
    }

    /** GET, back from the provider with `?code&state` (or `?error`). What worked before stays unless this succeeds. */
    public function callback(Request $request): RedirectResponse
    {
        $pending = $_SESSION[self::SESSION_KEY] ?? null;
        unset($_SESSION[self::SESSION_KEY]);
        $state = $request->query('state');

        if (!is_array($pending) || !is_string($state) || !hash_equals($pending['state'], $state)
            || $pending['user'] !== $this->actor()->userId() || time() - $pending['at'] > Connect::PENDING_TTL) {
            return $this->backToPage($request, 'failed', Lang::get('aMount::global.error_connect_expired'));
        }

        ['driver' => $driver, 'mount' => $uuid, 'access' => $access] = $pending;
        $failed = fn (string $message) => $this->backToPage($request, 'failed', $message, $driver, $uuid);

        if ((string) $request->query('error', '') !== '') {
            return $failed(Lang::get('aMount::global.error_connect_denied'));
        }

        try {
            // The session outlives the click: everything is checked again now.
            if (!$this->actor()->mayUse()) {
                throw AmountException::forbidden();
            }

            $client = Apps::client($driver);

            if ($client === null || $client['client_id'] !== $pending['client_id']) {
                throw AmountException::invalid('error_connect_expired');
            }

            $mount = $uuid === '' ? null : $this->editable($uuid, $driver);
            $tokens = OAuth::exchange($driver, $client, $pending['redirect_uri'], (string) $request->query('code', ''), $pending['verifier'], $access);
            $grant = ['refresh_token' => $tokens['refresh_token'], 'granted_for' => $client['client_id']];

            if ($driver === 'gdrive') {
                $before = $mount?->credentials() ?? Grants::get($this->actor()->userId(), $driver);
                $grant['folder_id'] = OAuth::googleFolder($tokens['access_token'], (string) ($before['folder_id'] ?? ''));
            }

            if ($access !== '') {
                $grant['granted_access'] = $access;
            }

            if ($mount === null) {
                Grants::put($this->actor()->userId(), $driver, $grant);
            } else {
                (new Mounts($this->actor()))->connect($mount, $grant + ($access === '' ? [] : ['access' => $access]));
            }
        } catch (AmountException $e) {
            return $failed($e->getMessage());
        } catch (RuntimeException $e) {
            return $failed(Lang::get('aMount::global.error_connect', ['detail' => $e->getMessage()]));
        }

        return $this->backToPage($request, 'ok', Lang::get('aMount::global.' . ($mount === null ? 'ui_connect_done' : 'ui_connect_done_saved')), $driver, $uuid);
    }

    /** @throws AmountException */
    private function editable(string $uuid, string $driver): \Elcreator\aMount\Models\Mount
    {
        $mounts = new Mounts($this->actor());
        $mount = $mounts->find($uuid);

        if ($mount->driver !== $driver || !$mounts->canEdit($mount)) {
            throw AmountException::forbidden();
        }

        return $mount;
    }

    // --- What an administrator sets up ----------------------------------------------------------

    public function apps(Request $request): JsonResponse
    {
        return $this->administrator(fn () => $this->overview($request));
    }

    /** An empty client id forgets the app. */
    public function saveApp(Request $request, string $driver): JsonResponse
    {
        return $this->administrator(function () use ($request, $driver): array {
            $id = $this->text($request, 'client_id');

            if ($id === '') {
                Apps::forgetClient($driver);
            } else {
                Apps::saveClient($driver, $id, $this->text($request, 'client_secret'), $this->text($request, 'tenant'));
            }

            return $this->overview($request);
        });
    }

    public function addRobot(Request $request): JsonResponse
    {
        return $this->administrator(function () use ($request): array {
            Apps::saveRobot($this->text($request, 'json'), $this->text($request, 'access'), (int) $this->text($request, 'user_id'));

            return $this->overview($request);
        });
    }

    public function allowRobot(Request $request, string $id): JsonResponse
    {
        return $this->administrator(function () use ($request, $id): array {
            Apps::allowRobot($id, $this->text($request, 'access'), (int) $this->text($request, 'user_id'));

            return $this->overview($request);
        });
    }

    public function removeRobot(Request $request, string $id): JsonResponse
    {
        return $this->administrator(function () use ($request, $id): array {
            Apps::forgetRobot($id);

            return $this->overview($request);
        });
    }

    private function administrator(callable $call): JsonResponse
    {
        return $this->respond(function () use ($call): array {
            if (!$this->actor()->principal()->isAdministrator()) {
                throw AmountException::forbidden();
            }

            return $call();
        });
    }

    /** @return array<string, mixed> */
    private function overview(Request $request): array
    {
        return Apps::describe() + ['redirect_uri' => $this->redirectUri($request), 'users' => $this->managers()];
    }

    /** Those who may use aMount, to give one a service account. @return array<int, array{id: int, name: string}> */
    private function managers(): array
    {
        $roles = DB::table('role_permissions')->where('permission', 'amount')->pluck('role_id')->push(1)->all();

        return DB::table('users')->join('user_attributes', 'user_attributes.internalKey', '=', 'users.id')
            ->whereIn('user_attributes.role', $roles)->orderBy('users.username')->limit(500)->get(['users.id', 'users.username'])
            ->map(static fn ($u) => ['id' => (int) $u->id, 'name' => (string) $u->username])->all();
    }

    // --- Addresses ------------------------------------------------------------------------------

    private function redirectUri(Request $request): string
    {
        return OAuth::redirectUri(Connect::siteOrigin($request->getSchemeAndHttpHost()));
    }

    /** The module's base route, from this request's own path (the prefix is a hash, never spelled out). */
    private function moduleUrl(Request $request): string
    {
        return (string) preg_replace('#/connect/(?:start|callback)/?$#', '', $request->getBaseUrl() . $request->getPathInfo());
    }

    private function backToPage(Request $request, string $flag, string $message, string $driver = '', string $mount = ''): RedirectResponse
    {
        $page = $request->getSchemeAndHttpHost() . $this->moduleUrl($request) . '/?' . http_build_query(
            array_filter(['connect' => $flag, 'driver' => $driver, 'mount' => $mount, 'message' => $message])
        );

        return new RedirectResponse(Connect::framedUrl($page, defined('EVO_MANAGER_URL') ? (string) EVO_MANAGER_URL : ''));
    }
}
