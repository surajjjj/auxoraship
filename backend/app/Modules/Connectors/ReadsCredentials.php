<?php

namespace App\Modules\Connectors;

use Illuminate\Support\Facades\Cache;

/** What the store, courier and service adapters share: reading the stored login. */
trait ReadsCredentials
{
    protected function credential(string $key): string
    {
        $c = Vault::get($this->account, 'api_key') ?: [];
        if (($c['via'] ?? '') === 'app') {
            $c += PlatformApps::get(static::code()) ?? [];
        }

        return (string) ($c[$key] ?? '');
    }

    /** True when the account was connected with one click, through the app that Auxoraship registered. */
    protected function viaApp(): bool
    {
        return $this->credential('via') === 'app';
    }

    /**
     * A new access token from the stored refresh token. The provider replaces the refresh token too, so only one process may ask at a time.
     *
     * @param  \Closure(string): array{access: array{string, int}, refresh: ?array{string, int}}  $ask
     */
    protected function renewed(string $provider, \Closure $ask): string
    {
        return Cache::lock('renew:'.$this->account->id, 45)->block(40, function () use ($provider, $ask) {
            $t = Vault::get($this->account, 'oauth_access');
            if (is_string($t)) {
                return $t;
            }
            $old = Vault::get($this->account, 'oauth_refresh');
            if (! is_string($old)) {
                throw new LoginFailed("The permission from $provider has ended. Connect it again.", true);
            }
            $new = $ask($old);
            if ($new['refresh']) {
                Vault::put($this->account, 'oauth_refresh', $new['refresh'][0], now()->addSeconds($new['refresh'][1]));
            }
            Vault::put($this->account, 'oauth_access', $new['access'][0], now()->addSeconds(max(60, $new['access'][1] - 300)));

            return $new['access'][0];
        });
    }
}
