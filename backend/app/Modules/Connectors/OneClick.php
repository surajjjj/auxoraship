<?php

namespace App\Modules\Connectors;

use App\Models\Connector;
use App\Models\ConnectorVersion;
use App\Models\IntegrationAccount;
use App\Support\Actor;
use App\Support\Problem;
use App\Support\SafeUrl;
use App\Support\Tenancy;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Connecting by signing in at the provider. start() sends the browser there, and the provider sends it back to one page of the panel,
 * which calls finish(). An attempt belongs to one person in one company, works once and ends after 15 minutes.
 * Nothing counts as connected until the provider has given a login and a real test call with it has worked.
 */
final class OneClick
{
    private const MINUTES = 15;

    /** What the person has to type first, because the provider cannot be asked without it. */
    private const ASK = [
        'shopify' => ['key' => 'shop', 'label' => 'Store address', 'type' => 'text', 'required' => true, 'help' => 'For example your-store.myshopify.com'],
        'woocommerce' => ['key' => 'url', 'label' => 'Store address', 'type' => 'text', 'required' => true, 'help' => 'For example https://your-store.com'],
    ];

    /** @return array{ready: bool, ask: ?array}|null null when the provider has no such way */
    public static function info(string $code): ?array
    {
        if ($code === 'woocommerce') {
            // The store sends the key to our server, so our address must be public and encrypted.
            return ['ready' => str_starts_with((string) config('auxoraship.public_url'), 'https://'), 'ask' => self::ASK[$code]];
        }

        return isset(PlatformApps::all()[$code]) ? ['ready' => PlatformApps::get($code) !== null, 'ask' => self::ASK[$code] ?? null] : null;
    }

    public static function returnUrl(): string
    {
        return rtrim(config('auxoraship.panel_url'), '/').'/connect/callback';
    }

    /** @return string the address at the provider */
    public static function start(string $code, array $d): string
    {
        if (! (self::info($code)['ready'] ?? false)) {
            throw Problem::conflict('one_click_off', 'One-click connect is not set up for this provider yet. Use the keys instead.');
        }
        $old = empty($d['integration_id']) ? null : IntegrationAccount::where('status', '!=', 'revoked')->findOrFail($d['integration_id']);
        if ($old && Registry::code($old) !== $code) {
            throw Problem::conflict('other_provider', 'This account belongs to another provider.');
        }
        $app = PlatformApps::get($code) ?? [];
        $state = Str::random(48);
        $try = ['code' => $code, 'tenant' => Tenancy::require(), 'user' => Actor::current()->userId(), 'account' => $old?->id];
        $back = self::returnUrl();
        $url = match ($code) {
            'woocommerce' => ($try['url'] = self::store((string) ($d['url'] ?? ''))).'/wc-auth/v1/authorize?'.self::query(['app_name' => 'Auxoraship', 'scope' => 'read_write', 'user_id' => $state, 'return_url' => "$back?state=$state",
                'callback_url' => rtrim(config('auxoraship.public_url'), '/').'/public/connect/woocommerce']),
            'shopify' => 'https://'.($try['shop'] = self::shop((string) ($d['shop'] ?? ''))).'/admin/oauth/authorize?'.self::query(['client_id' => $app['client_id'], 'scope' => PlatformApps::SHOPIFY_SCOPES, 'redirect_uri' => $back, 'state' => $state]),
            'amazon_seller' => 'https://sellercentral.amazon.in/apps/authorize/consent?'.self::query(['application_id' => $app['application_id'], 'state' => $state, 'redirect_uri' => $back] + ($app['stage'] === 'draft' ? ['version' => 'beta'] : [])),
            'amazon_shipping' => $app['authorize_url'].'?'.self::query(['state' => $state, 'redirect_uri' => $back] + ($app['stage'] === 'draft' ? ['version' => 'beta'] : [])),
            'flipkart' => 'https://api.flipkart.net/oauth-service/oauth/authorize?'.self::query(['client_id' => $app['app_id'], 'redirect_uri' => $back, 'response_type' => 'code', 'scope' => 'Seller_Api', 'state' => $state]),
            'wix' => 'https://www.wix.com/app-installer?'.self::query(array_filter(['appId' => $app['app_id'], 'postInstallationUrl' => "$back?state=$state", 'shareUrlId' => $app['share_id'] ?? ''])),
            'bigcommerce' => 'https://login.bigcommerce.com/app/'.rawurlencode($app['client_id']).'/install',
        };
        Cache::put(self::key($state), $try, now()->addMinutes(self::MINUTES));
        if ($code === 'bigcommerce') {
            // BigCommerce gives no state back, so the answer is matched to the last attempt of the same signed-in person.
            Cache::put(self::own(), $state, now()->addMinutes(self::MINUTES));
        }

        return $url;
    }

    /** WooCommerce sends the new key straight to our server, before the browser comes back. */
    public static function wooKeys(array $d): bool
    {
        $state = is_string($d['user_id'] ?? null) ? $d['user_id'] : '';
        $try = Cache::get(self::key($state));
        if (($try['code'] ?? '') !== 'woocommerce' || ! is_string($d['consumer_key'] ?? null) || ! is_string($d['consumer_secret'] ?? null) || strlen($d['consumer_key'].$d['consumer_secret']) > 400 || ($d['key_permissions'] ?? '') !== 'read_write') {
            return false;
        }

        // Only the first key counts.
        return Cache::add(self::key($state).':keys', Vault::sealForPlatform('woo|'.hash('sha256', $state), json_encode([$d['consumer_key'], $d['consumer_secret']])), now()->addMinutes(self::MINUTES));
    }

    /** @param  array<string, string>  $q  everything the provider put in the address */
    public static function finish(array $q): IntegrationAccount
    {
        $state = $q['state'] ?? (isset($q['context'], $q['code']) ? (string) Cache::pull(self::own()) : '');
        $key = self::key($state);
        $try = $state === '' ? null : Cache::get($key);
        if (! $try || $try['tenant'] !== Tenancy::require() || $try['user'] !== Actor::current()->userId() || ! Cache::pull($key)) {
            throw Problem::conflict('attempt_ended', 'This attempt has ended or belongs to someone else. Start again from Settings.');
        }
        $code = $try['code'];
        if (isset($q['error']) || ($q['success'] ?? '') === '0') {
            throw Problem::conflict('not_allowed', 'You did not allow the access, so nothing was connected.');
        }
        $app = PlatformApps::get($code) ?? [];
        $granted = match ($code) {
            'woocommerce' => self::woo($try, $state, $key), 'shopify' => self::shopify($try, $q, $app), 'amazon_seller', 'amazon_shipping' => self::amazon($q, $app),
            'flipkart' => self::flipkart($q, $app, $state), 'wix' => self::wix($q, $app), 'bigcommerce' => self::bigcommerce($q, $app),
        };

        return self::save($code, $granted, $try['account']);
    }

    /** @param  array{credentials: array, external: ?string, label?: string, access?: array{string, int}, refresh?: array{string, int}}  $g */
    private static function save(string $code, array $g, ?string $id): IntegrationAccount
    {
        $connector = Connector::where('code', $code)->firstOrFail();
        $a = $id ? IntegrationAccount::where('status', '!=', 'revoked')->findOrFail($id) : null;
        $versions = ConnectorVersion::where('connector_id', $connector->id)->pluck('id');
        $same = $g['external'] ? IntegrationAccount::whereIn('connector_version_id', $versions)->where('environment', 'live')->where('external_account_id', $g['external'])->first() : null;
        if ($a && $g['external'] && $a->external_account_id && $a->external_account_id !== $g['external']) {
            throw Problem::conflict('other_account', "You signed in to {$g['external']}, but this connection is for {$a->external_account_id}. Nothing was changed.");
        }
        // The same store connected a second time gets its login renewed, not a second copy of every order.
        $a ??= $same;
        if ($a) {
            Accounts::renew($a, $g);

            return $a->refresh();
        }

        return Accounts::create(['connector_code' => $code, 'label' => mb_substr($g['label'] ?? $connector->name, 0, 120), 'environment' => 'live'], $g);
    }

    private static function woo(array $try, string $state, string $key): array
    {
        $sealed = Cache::pull("$key:keys") ?? throw Problem::conflict('no_key', 'Your store did not send its key to Auxoraship. A security plugin or firewall may have stopped it. Try again, or use the keys instead.');
        [$k, $s] = json_decode(Vault::openForPlatform('woo|'.hash('sha256', $state), $sealed), true);
        $host = parse_url($try['url'], PHP_URL_HOST);

        // This key belongs to the company itself, so it is stored like one that was pasted.
        return ['credentials' => ['url' => $try['url'], 'consumer_key' => $k, 'consumer_secret' => $s], 'external' => $host, 'label' => $host];
    }

    private static function shopify(array $try, array $q, array $app): array
    {
        $signed = array_diff_key($q, ['hmac' => 1, 'signature' => 1]);
        ksort($signed);
        $text = implode('&', array_map(fn ($k, $v) => "$k=$v", array_keys($signed), $signed));
        if (! hash_equals(hash_hmac('sha256', $text, $app['client_secret']), $q['hmac'] ?? '') || ($q['shop'] ?? '') !== $try['shop']) {
            throw Problem::conflict('bad_signature', 'This answer did not come from your Shopify store. Nothing was connected.');
        }
        $t = self::ask('Shopify', fn ($h) => $h->asForm()->post("https://{$try['shop']}/admin/oauth/access_token", ['client_id' => $app['client_id'], 'client_secret' => $app['client_secret'], 'code' => $q['code'] ?? '', 'expiring' => 1]));

        return ['credentials' => ['via' => 'app', 'shop' => $try['shop']], 'external' => $try['shop'], 'label' => 'Shopify '.Str::before($try['shop'], '.')] + self::tokens($t, 'refresh_token_expires_in', 7776000);
    }

    private static function amazon(array $q, array $app): array
    {
        $t = self::ask('Amazon', fn ($h) => $h->asForm()->post('https://api.amazon.com/auth/o2/token', ['grant_type' => 'authorization_code', 'code' => $q['spapi_oauth_code'] ?? '', 'redirect_uri' => self::returnUrl(), 'client_id' => $app['client_id'], 'client_secret' => $app['client_secret']]));
        if (! is_string($t['refresh_token'] ?? null)) {
            throw Problem::conflict('no_token', 'Amazon did not give a lasting permission. Try again.');
        }
        $seller = (string) ($q['selling_partner_id'] ?? '');

        return ['credentials' => ['via' => 'app', 'refresh_token' => $t['refresh_token'], 'selling_partner_id' => $seller], 'external' => $seller ?: null, 'access' => [$t['access_token'], (int) ($t['expires_in'] ?? 3600)]];
    }

    private static function flipkart(array $q, array $app, string $state): array
    {
        $t = self::ask('Flipkart', fn ($h) => $h->withBasicAuth($app['app_id'], $app['app_secret'])->get('https://api.flipkart.net/oauth-service/oauth/token', ['redirect_uri' => self::returnUrl(), 'grant_type' => 'authorization_code', 'state' => $state, 'code' => $q['code'] ?? '']));

        return ['credentials' => ['via' => 'app'], 'external' => null] + self::tokens($t, 'refresh_token_expires_in', 180 * 86400);
    }

    private static function wix(array $q, array $app): array
    {
        [$sign, $data] = array_pad(explode('.', $q['signedInstance'] ?? '', 2), 2, '');
        $plain = fn (string $s) => (string) base64_decode(strtr($s, '-_', '+/'));
        $site = hash_equals(hash_hmac('sha256', $data, $app['app_secret'], true), $plain($sign)) ? (json_decode($plain($data), true)['instanceId'] ?? null) : null;
        if (! is_string($site) || (isset($q['instanceId']) && $q['instanceId'] !== $site)) {
            throw Problem::conflict('bad_signature', 'This answer did not come from Wix. Nothing was connected.');
        }

        return ['credentials' => ['via' => 'app', 'instance_id' => $site], 'external' => $site];
    }

    private static function bigcommerce(array $q, array $app): array
    {
        $t = self::ask('BigCommerce', fn ($h) => $h->asJson()->post('https://login.bigcommerce.com/oauth2/token', ['client_id' => $app['client_id'], 'client_secret' => $app['client_secret'], 'code' => $q['code'] ?? '', 'context' => $q['context'], 'scope' => $q['scope'] ?? '', 'grant_type' => 'authorization_code', 'redirect_uri' => self::returnUrl()]));
        if (! preg_match('#^stores/([a-z0-9]+)$#', (string) ($t['context'] ?? ''), $m)) {
            throw Problem::conflict('no_store', 'BigCommerce did not say which store this is. Try again.');
        }

        // The token does not expire, so it is stored with the login. It ends when the app is removed from the store.
        return ['credentials' => ['via' => 'app', 'store_hash' => $m[1], 'token' => $t['access_token']], 'external' => $m[1], 'label' => "BigCommerce {$m[1]}"];
    }

    private static function tokens(array $t, string $life, int $usual): array
    {
        return ['access' => [$t['access_token'], (int) ($t['expires_in'] ?? 3600)]] + (is_string($t['refresh_token'] ?? null) ? ['refresh' => [$t['refresh_token'], (int) ($t[$life] ?? $usual)]] : []);
    }

    /** The answer holds a token, so nothing of it is logged or shown. */
    private static function ask(string $provider, \Closure $call): array
    {
        try {
            /** @var Response $r */
            $r = $call(self::http());
        } catch (ConnectionException) {
            throw Problem::conflict('no_answer', "$provider did not answer. Nothing was connected. Try again.");
        }
        if (! $r->successful() || ! is_string($r->json('access_token'))) {
            throw Problem::conflict('refused', "$provider did not finish the sign-in (answer {$r->status()}). Nothing was connected. Try again.");
        }

        return $r->json();
    }

    private static function http(): PendingRequest
    {
        return Http::acceptJson()->withHeaders(['User-Agent' => 'Auxoraship/1.0'])->withOptions(['allow_redirects' => false])->connectTimeout(8)->timeout(25);
    }

    private static function shop(string $s): string
    {
        $s = strtolower(preg_replace('#^https?://|/.*$#', '', trim($s)));
        $s = str_contains($s, '.') ? $s : "$s.myshopify.com";

        return preg_match('/^[a-z0-9][a-z0-9-]*\.myshopify\.com$/', $s) ? $s : throw Problem::invalid('shop', 'The store address must look like your-store.myshopify.com.');
    }

    private static function store(string $s): string
    {
        $s = trim($s);
        $s = rtrim(preg_match('#^https?://#i', $s) ? $s : "https://$s", '/');
        if (str_contains($s, '?') || str_contains($s, '#')) {
            throw Problem::invalid('url', 'Write only the address of the store, for example https://your-store.com.');
        }

        return SafeUrl::check($s);
    }

    private static function query(array $q): string
    {
        return http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    private static function key(string $state): string
    {
        return 'connect:'.hash('sha256', $state);
    }

    private static function own(): string
    {
        return 'connect-last:'.Tenancy::require().':'.Actor::current()->userId();
    }
}
