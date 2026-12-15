<?php

namespace Elcreator\aMount\Drivers;

use Elcreator\aMount\Cloud\Apps;
use Elcreator\aMount\Cloud\Grants;
use Elcreator\aMount\Cloud\OAuth;

/**
 * "Connect" for a drive: the client is the site's app ({@see Apps}), the refresh token what the
 * manager allowed. `granted_for` remembers which app the token belongs to, since no other can use it.
 */
trait ConnectsWithApp
{
    /** The select that offers "Connect". */
    abstract protected function connectField(): string;

    public function connects(array $config): bool
    {
        return ($config[$this->connectField()] ?? '') === 'connect';
    }

    public function connectChoice(): array
    {
        return [$this->connectField() => 'connect'];
    }

    public function prepare(array $config, int $userId, bool $administrator): array
    {
        return $this->connects($config) && $this->connectErrors($config) !== []
            ? (Grants::get($userId, $this->id()) ?? []) + $config
            : $config;
    }

    /** @return array<string, string> */
    protected function connectErrors(array $config): array
    {
        $client = Apps::client($this->id());

        if ($client === null) {
            return [$this->connectField() => 'aMount::global.error_connect_no_app'];
        }

        $usable = trim((string) ($config['refresh_token'] ?? '')) !== '' && ($config['granted_for'] ?? '') === $client['client_id']
            // A token for the app's folder does not open the whole drive, and the other way round asks for a permission never given.
            && ($config['granted_access'] ?? '') === ($config['access'] ?? '');

        return $usable ? [] : [$this->connectField() => 'aMount::global.error_connect_first'];
    }

    /** @return array<string, string> */
    protected function missing(array $config, string ...$fields): array
    {
        return array_fill_keys(array_filter($fields, static fn (string $f) => trim((string) ($config[$f] ?? '')) === ''), 'aMount::global.error_field_required');
    }

    /**
     * The client and refresh token to use: the site's app, or the mount's own.
     *
     * @return array{refresh_token: string, client_id: string, client_secret: string, tenant: string}
     */
    protected function oauthClient(array $config, string $id = 'client_id', string $secret = 'client_secret'): array
    {
        return ['refresh_token' => trim((string) ($config['refresh_token'] ?? ''))] + ($this->connects($config) ? (array) Apps::client($this->id()) : [
            'client_id' => trim((string) ($config[$id] ?? '')),
            'client_secret' => trim((string) ($config[$secret] ?? '')),
            'tenant' => trim((string) ($config['tenant'] ?? '')) ?: 'common',
        ]);
    }

    /** @param array<string, string> $client of {@see oauthClient()} */
    protected function accessToken(array $client, string $scope = ''): string
    {
        return OAuthToken::get(
            // The scope too: an access token narrowed to one folder must not be reused for the whole drive.
            rtrim($client['client_id'] . '|' . $client['refresh_token'] . '|' . $scope, '|'),
            OAuth::tokenUrl($this->id(), $client['tenant']),
            [
                'grant_type' => 'refresh_token',
                'refresh_token' => $client['refresh_token'],
                'client_id' => $client['client_id'],
                'client_secret' => $client['client_secret'],
            ] + ($scope === '' ? [] : ['scope' => $scope])
        );
    }
}
