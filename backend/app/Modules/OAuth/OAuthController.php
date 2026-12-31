<?php

namespace App\Modules\OAuth;

use App\Models\ApiClient;
use App\Models\ApiKey;
use App\Models\OauthApp;
use App\Models\OauthGrant;
use App\Modules\Platform\Access;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\PgArray;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OAuth 2 for apps of other companies: authorization code with PKCE (S256), and refresh tokens that change at every use.
 * An access token is a normal API key that lives for one hour, so the API checks it like every other key.
 */
final class OAuthController
{
    private const HOUR = 3600;

    // ---- Apps that this company offers

    private static function present(OauthApp $a, ?string $secret = null): array
    {
        return $a->only('id', 'name', 'website', 'environment', 'redirect_uris', 'scopes', 'status', 'created_at') + ['client_id' => $a->id] + ($secret ? ['client_secret' => $secret] : []);
    }

    public function apps(Request $r)
    {
        return Listing::page($r, OauthApp::query(), self::present(...));
    }

    public function saveApp(Request $r, ?string $id = null)
    {
        $d = $r->validate(['name' => 'required|string|max:80', 'website' => 'nullable|url:https|max:200', 'environment' => $id ? 'prohibited' : 'required|in:sandbox,live', 'status' => 'in:active,disabled', 'scopes' => 'required|array|min:1', 'scopes.*' => 'in:'.implode(',', self::scopes()),
            'redirect_uris' => 'required|array|min:1|max:10', 'redirect_uris.*' => ['string', 'max:300', function ($at, $v, $fail) {
                $p = parse_url($v);
                $local = ($p['scheme'] ?? '') === 'http' && in_array($p['host'] ?? '', ['localhost', '127.0.0.1'], true);
                if (empty($p['host']) || isset($p['fragment']) || isset($p['user']) || (($p['scheme'] ?? '') !== 'https' && ! $local)) {
                    $fail("\"$v\" must be a full https:// address.");
                }
            }]]);
        $a = $id ? OauthApp::findOrFail($id) : new OauthApp(['created_by' => Actor::current()->userId()]);
        $secret = null;
        if (! $id) {
            $secret = 'axs_'.Str::random(44);
            $a->secret_hash = hash('sha256', $secret, true);
        }
        $a->fill($d);
        Audit::save($id ? 'oauth_app.updated' : 'oauth_app.created', $a);

        return response()->json(self::present($a->refresh(), $secret), $id ? 200 : 201);
    }

    public function newSecret(string $id)
    {
        $a = OauthApp::findOrFail($id);
        $secret = 'axs_'.Str::random(44);
        $a->update(['secret_hash' => hash('sha256', $secret, true)]);
        Audit::log('oauth_app.secret_changed', $a);

        return response()->json(self::present($a, $secret));
    }

    /** An app may never manage the team, keys or saved credentials of another company. */
    private static function scopes(): array
    {
        return array_values(array_diff(array_keys(Access::SCOPES), ['admin:read', 'admin:write', 'integrations:write']));
    }

    // ---- The company that is asked

    private static function app(string $id): object
    {
        $row = Str::isUuid($id) ? DB::selectOne("select id, name, website, company, environment, redirect_uris, scopes, encode(secret_hash, 'hex') as hash from resolve_oauth_app(?)", [$id]) : null;
        $row ?? throw new Problem(404, 'unknown_app', 'This app is not known, or it is switched off.');
        $row->redirect_uris = PgArray::parse($row->redirect_uris);
        $row->scopes = PgArray::parse($row->scopes);

        return $row;
    }

    /** Checks the request before anything is shown. A wrong return address is never used, not even to report the error. */
    private static function ask(Request $r): array
    {
        $d = $r->validate(['client_id' => 'required|string', 'redirect_uri' => 'required|string', 'response_type' => 'required|in:code', 'scope' => 'required|string|max:1000', 'state' => 'nullable|string|max:500', 'code_challenge' => ['required', 'regex:/^[A-Za-z0-9_-]{43}$/'], 'code_challenge_method' => 'required|in:S256']);
        $app = self::app($d['client_id']);
        if (! in_array($d['redirect_uri'], $app->redirect_uris, true)) {
            throw Problem::invalid('redirect_uri', 'This app sent a return address that it did not register.');
        }
        $scopes = array_values(array_unique(array_filter(explode(' ', $d['scope']))));
        if (! $scopes || array_diff($scopes, $app->scopes, [])) {
            throw Problem::invalid('scope', 'This app asked for a right that it did not register.');
        }

        return [$app, $scopes, $d];
    }

    public function consent(Request $r)
    {
        [$app, $scopes] = self::ask($r);

        return response()->json(['app' => ['name' => $app->name, 'website' => $app->website, 'company' => $app->company, 'environment' => $app->environment, 'returns_to' => parse_url($r->query('redirect_uri'), PHP_URL_HOST)],
            'scopes' => array_map(fn ($s) => ['code' => $s, 'text' => Access::SCOPES[$s], 'you_have_it' => Actor::current()->can($s)], $scopes)]);
    }

    public function decide(Request $r)
    {
        [$app, $scopes, $d] = self::ask($r);
        $back = fn (array $q) => response()->json(['redirect_to' => $d['redirect_uri'].(str_contains($d['redirect_uri'], '?') ? '&' : '?').http_build_query($q + array_filter(['state' => $d['state'] ?? null]))]);
        if (! $r->boolean('allow')) {
            return $back(['error' => 'access_denied']);
        }
        foreach ($scopes as $s) {
            if (! Actor::current()->can($s)) {
                throw Problem::invalid('scope', 'You cannot allow "'.Access::SCOPES[$s].'", because you do not have this right yourself.');
            }
        }
        $code = Str::random(48);
        DB::transaction(function () use ($app, $scopes, $d, $code) {
            $g = OauthGrant::where('oauth_app_id', $app->id)->whereNull('revoked_at')->lockForUpdate()->first();
            $client = $g ? ApiClient::findOrFail($g->api_client_id) : ApiClient::create(['name' => mb_substr("App: {$app->name}", 0, 120), 'environment' => $app->environment, 'created_by' => Auth::id()]);
            $g ??= new OauthGrant(['oauth_app_id' => $app->id, 'api_client_id' => $client->id]);
            $g->fill(['user_id' => Auth::id(), 'scopes' => $scopes, 'code_hash' => hash('sha256', $code, true), 'code_challenge' => $d['code_challenge'], 'redirect_uri' => $d['redirect_uri'], 'code_expires_at' => now()->addMinutes(5)]);
            Audit::save('oauth_grant.allowed', $g);
        });

        return $back(['code' => $code]);
    }

    /** Apps that may use this company's data. */
    public function grants()
    {
        return response()->json(['data' => OauthGrant::whereNull('revoked_at')->orderByDesc('created_at')->get()->map(function ($g) {
            $a = DB::selectOne('select name, website, company from resolve_oauth_app(?)', [$g->oauth_app_id]);

            return $g->only('id', 'scopes', 'created_at') + ['name' => $a->name ?? 'An app that is switched off', 'company' => $a->company ?? null, 'website' => $a->website ?? null, 'last_used_at' => ApiKey::where('api_client_id', $g->api_client_id)->max('last_used_at')];
        })]);
    }

    public function revokeGrant(string $id)
    {
        self::end(OauthGrant::whereNull('revoked_at')->findOrFail($id), 'oauth_grant.revoked');

        return response()->noContent();
    }

    private static function end(OauthGrant $g, string $why): void
    {
        DB::transaction(function () use ($g, $why) {
            $g->update(['revoked_at' => now(), 'code_hash' => null, 'refresh_hash' => null, 'previous_refresh_hash' => null]);
            ApiKey::where('api_client_id', $g->api_client_id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            ApiClient::where('id', $g->api_client_id)->update(['status' => 'disabled']);
            Audit::log($why, $g);
        });
    }

    // ---- The app's server

    /** Errors here follow the OAuth standard, because standard libraries read them. */
    private static function no(string $error, string $text, int $status = 400)
    {
        return response()->json(['error' => $error, 'error_description' => $text], $status, ['Cache-Control' => 'no-store']);
    }

    private static function client(Request $r): ?object
    {
        [$id, $secret] = [$r->getUser() ?? $r->input('client_id'), $r->getPassword() ?? $r->input('client_secret')];
        try {
            $app = self::app((string) $id);
        } catch (Problem) {
            return null;
        }

        return hash_equals($app->hash, hash('sha256', (string) $secret)) ? $app : null;
    }

    public function token(Request $r)
    {
        $app = self::client($r);
        if (! $app) {
            return self::no('invalid_client', 'The client ID or secret is wrong.', 401);
        }
        $type = $r->input('grant_type');
        $given = (string) $r->input($type === 'refresh_token' ? 'refresh_token' : 'code');
        if (! in_array($type, ['authorization_code', 'refresh_token'], true)) {
            return self::no('unsupported_grant_type', 'Use authorization_code or refresh_token.');
        }
        $hash = hash('sha256', $given, true);
        $row = $given === '' ? null : DB::selectOne("select * from resolve_oauth_grant(decode(?, 'hex'))", [bin2hex($hash)]);
        if (! $row) {
            return self::no('invalid_grant', 'This code or refresh token is wrong or was used already.');
        }

        return Tenancy::run($row->tenant_id, fn () => DB::transaction(function () use ($r, $app, $type, $hash, $row) {
            $g = OauthGrant::where('id', $row->grant_id)->whereNull('revoked_at')->lockForUpdate()->first();
            if (! $g || $g->oauth_app_id !== $app->id) {
                return self::no('invalid_grant', 'This code or refresh token is wrong or was used already.');
            }
            if ($type === 'authorization_code') {
                $proof = rtrim(strtr(base64_encode(hash('sha256', (string) $r->input('code_verifier'), true)), '+/', '-_'), '=');
                if ($g->code_hash !== $hash || $g->code_expires_at->isPast() || $g->redirect_uri !== $r->input('redirect_uri') || ! hash_equals($g->code_challenge, $proof)) {
                    return self::no('invalid_grant', 'The code is too old, or redirect_uri or code_verifier does not match.');
                }
            } elseif ($g->previous_refresh_hash === $hash) {
                // An old refresh token came back, so somebody has a copy. Everything of this grant ends.
                self::end($g, 'oauth_grant.reuse_detected');

                return self::no('invalid_grant', 'This refresh token was used before. The access was ended; ask for permission again.');
            } elseif ($g->refresh_hash !== $hash || $g->refresh_expires_at->isPast()) {
                return self::no('invalid_grant', 'This refresh token is wrong or too old.');
            }

            return $this->issue($g, $app);
        }));
    }

    private function issue(OauthGrant $g, object $app)
    {
        $refresh = 'axr_'.Str::random(48);
        $secret = Str::random(40);
        $prefix = 'ax_'.($app->environment === 'live' ? 'live' : 'test').'_'.strtolower(Str::random(12));
        // The person who allowed the app may have lost a right since then. The app then loses it too.
        $rights = Access::forUser($g->user_id)['scopes'] ?? [];
        $scopes = array_values(array_intersect($g->scopes, in_array('*', $rights, true) ? $g->scopes : $rights));
        if (! $scopes) {
            return self::no('invalid_grant', 'The person who allowed this app no longer has access.');
        }
        ApiKey::where('api_client_id', $g->api_client_id)->whereNull('revoked_at')->where('expires_at', '>', now()->addMinute())->update(['expires_at' => now()->addMinute()]);
        ApiKey::where('api_client_id', $g->api_client_id)->where('expires_at', '<', now()->subDays(7))->delete();
        ApiKey::create(['api_client_id' => $g->api_client_id, 'prefix' => $prefix, 'key_hash' => hash('sha256', $secret, true), 'scopes' => $scopes, 'expires_at' => now()->addSeconds(self::HOUR)]);
        $g->update(['code_hash' => null, 'code_challenge' => null, 'previous_refresh_hash' => $g->refresh_hash, 'refresh_hash' => hash('sha256', $refresh, true), 'refresh_expires_at' => now()->addDays(90)]);

        return response()->json(['access_token' => "{$prefix}_$secret", 'token_type' => 'Bearer', 'expires_in' => self::HOUR, 'refresh_token' => $refresh, 'scope' => implode(' ', $scopes)], 200, ['Cache-Control' => 'no-store']);
    }

    /** The app gives its access back. The answer is the same for an unknown token, as the standard asks. */
    public function revoke(Request $r)
    {
        $app = self::client($r);
        if (! $app) {
            return self::no('invalid_client', 'The client ID or secret is wrong.', 401);
        }
        $row = DB::selectOne("select * from resolve_oauth_grant(decode(?, 'hex'))", [hash('sha256', (string) $r->input('token'))]);
        if ($row) {
            Tenancy::run($row->tenant_id, function () use ($row, $app) {
                $g = OauthGrant::where('id', $row->grant_id)->where('oauth_app_id', $app->id)->whereNull('revoked_at')->first();
                $g && self::end($g, 'oauth_grant.given_back');
            });
        }

        return response()->json((object) []);
    }
}
