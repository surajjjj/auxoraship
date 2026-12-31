<?php

namespace App\Modules\Connectors\Custom;

use App\Models\CustomConnectorVersion;
use App\Models\IntegrationAccount;
use App\Modules\Connectors\LoginFailed;
use App\Modules\Connectors\ProviderHttp;
use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Vault;

/** Runs one operation of a connector made in the integration builder. */
final class CustomHttp
{
    public readonly array $definition;

    private array $secrets;

    public function __construct(private readonly IntegrationAccount $account, private readonly ProviderHttp $http, private readonly CustomConnectorVersion $version)
    {
        $this->definition = $version->definition;
        $this->secrets = Vault::get($account, 'api_key') ?: [];
    }

    public static function for(IntegrationAccount $account, ProviderHttp $http): self
    {
        return new self($account, $http, CustomConnectorVersion::findOrFail($account->custom_connector_version_id));
    }

    public function has(string $operation): bool
    {
        return ! empty($this->definition['operations'][$operation]['path']);
    }

    public function run(string $operation, array $data = []): ProviderResponse
    {
        $op = $this->definition['operations'][$operation] ?? throw new \InvalidArgumentException("This connector has no $operation step.");
        $data += ['settings' => $this->secrets];
        $path = preg_replace_callback('/\{\{\s*([\w.]+)\s*\}\}/', fn ($m) => rawurlencode((string) data_get($data, $m[1], '')), $op['path']);
        $o = ['headers' => array_map(fn ($h) => str_replace(["\r", "\n"], '', (string) $h), (array) Mapper::fill(($this->definition['headers'] ?? []) + ($op['headers'] ?? []), $data)), 'query' => array_filter((array) Mapper::fill($op['query'] ?? [], $data), fn ($v) => $v !== null && $v !== '')];
        $a = $this->definition['auth'] ?? [];
        switch ($this->version->auth_type) {
            case 'api_key':
                if (($a['in'] ?? 'header') === 'query') {
                    $o['query'][$a['name'] ?? 'api_key'] = $this->secrets['api_key'] ?? '';
                } else {
                    $o['headers'][$a['name'] ?? 'X-Api-Key'] = ($a['prefix'] ?? '').($this->secrets['api_key'] ?? '');
                }
                break;
            case 'bearer':
                $o['headers']['Authorization'] = 'Bearer '.($this->secrets['token'] ?? '');
                break;
            case 'basic':
                $o['basic'] = [$this->secrets['username'] ?? '', $this->secrets['password'] ?? ''];
                break;
            case 'oauth2':
                $o['headers']['Authorization'] = 'Bearer '.$this->oauth($a);
                break;
        }
        $method = strtoupper($op['method'] ?? 'GET');
        if (isset($op['graphql'])) {
            $o['json'] = ['query' => $op['graphql'], 'variables' => (object) Mapper::fill($op['variables'] ?? [], $data)];
        } elseif ($method !== 'GET' && array_key_exists('body', $op)) {
            $o[($op['format'] ?? 'json') === 'form' ? 'form' : 'json'] = Mapper::fill($op['body'], $data);
        }

        return $this->http->call($operation, $method, rtrim($this->version->base_url, '/').'/'.ltrim($path, '/'), $o);
    }

    private function oauth(array $a): string
    {
        $t = Vault::get($this->account, 'oauth_access');
        if (is_string($t)) {
            return $t;
        }
        $r = $this->http->call('login', 'POST', $a['token_url'] ?? '', ['secret' => true, 'form' => array_filter(['grant_type' => 'client_credentials', 'client_id' => $this->secrets['client_id'] ?? '', 'client_secret' => $this->secrets['client_secret'] ?? '', 'scope' => $a['scope'] ?? null])]);
        if (! $r->ok() || ! $r->json('access_token')) {
            throw new LoginFailed('The login address did not return a token.', in_array($r->status, [400, 401, 403], true));
        }
        Vault::put($this->account, 'oauth_access', $r->json('access_token'), now()->addSeconds(max(60, (int) $r->json('expires_in', 3600) - 120)));

        return $r->json('access_token');
    }

    public function graphqlErrors(string $operation, ProviderResponse $r): ?string
    {
        $e = isset($this->definition['operations'][$operation]['graphql']) ? $r->json('errors') : null;

        return $e ? mb_substr(implode(' ', array_filter(array_map(fn ($x) => is_array($x) ? ($x['message'] ?? null) : null, (array) $e), 'is_string')) ?: 'The GraphQL call failed.', 0, 500) : null;
    }

    /** Checks the "success" rule of an operation: a path that must have a value, or one exact value. */
    public function succeeded(string $operation, ProviderResponse $r): bool
    {
        $rule = $this->definition['operations'][$operation]['success'] ?? null;
        // GraphQL answers with status 200 also when it failed.
        if (! $r->ok() || $this->graphqlErrors($operation, $r) !== null) {
            return false;
        }
        if (! $rule) {
            return true;
        }
        $v = $r->json($rule['path']);

        return array_key_exists('equals', $rule) ? (string) json_encode($v) === (string) json_encode($rule['equals']) || (string) (is_scalar($v) ? $v : '') === (string) $rule['equals'] : ! empty($v);
    }
}
