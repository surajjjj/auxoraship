<?php

namespace App\Modules\Connectors;

use App\Models\IntegrationAccount;
use App\Models\ProviderRequest;
use App\Support\SafeUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/** Every call to a store or courier goes through here: it is limited, paused when the provider is down, and logged without secrets. */
final class ProviderHttp
{
    private const SECRET = '/(pass(word)?|secret|token|api[_-]?key|authorization|licen[cs]e|client_id|consumer|signature|access|accountpin|authkey)/i';

    private const PERSONAL = '/^(name|.*_name|phone|mobile|contact.*|alternate_contact|email|add|address.*|.*address|address_line.*|addressLine\d|phoneNumber|line[12]|first_name|last_name|.*firstName|.*lastName|telephone|.*_address_\d|street.*|buyer.*|recipient.*|cellphone|mobiles?|to|nm|lglnm|trdnm|addr[12]|ph|em|emailaddress|gstin)$/i';

    private string $correlation;

    public function __construct(private readonly IntegrationAccount $account, private readonly int $perMinute = 120, private readonly bool $checkUrl = false)
    {
        $this->correlation = (string) (request()->attributes->get('request_id') ?? Str::uuid7());
    }

    /**
     * @param  array{query?: array, json?: mixed, form?: array, body?: string, type?: string, headers?: array, timeout?: int, basic?: array{string, string}, secret?: bool}  $o
     *                                                                                                                                                                           secret: the response holds a token, so it is never logged.
     */
    public function call(string $operation, string $method, string $url, array $o = []): ProviderResponse
    {
        $breaker = 'breaker:'.$this->account->id;
        if ((int) Cache::get($breaker, 0) >= 8 && $operation !== 'check') {
            return new ProviderResponse(null, '', [], null, 'This account is paused for a minute because the provider keeps failing. Nothing was sent.', false);
        }
        $limiter = 'provider:'.$this->account->id;
        if (! RateLimiter::attempt($limiter, $this->perMinute, fn () => true)) {
            return new ProviderResponse(null, '', [], null, 'Too many calls to this provider in one minute. Nothing was sent; try again shortly.', false);
        }
        $options = ['allow_redirects' => false];
        if ($this->checkUrl) {
            SafeUrl::check($url);
            $options['curl'] = SafeUrl::curlOptions($url);
        }
        $http = Http::withHeaders(($o['headers'] ?? []) + ['Accept' => 'application/json', 'User-Agent' => 'Auxoraship/1.0'])
            ->withOptions($options)->connectTimeout(8)->timeout($o['timeout'] ?? 30);
        if (isset($o['basic'])) {
            $http = $http->withBasicAuth(...$o['basic']);
        }
        if (! empty($o['query'])) {
            $http = $http->withQueryParameters($o['query']);
        }
        if (isset($o['form'])) {
            $http = $http->asForm();
            $send = ['form_params' => $o['form']];
        } elseif (isset($o['body'])) {
            $send = ['body' => $o['body']];
            $http = $http->contentType($o['type'] ?? 'application/json');
        } elseif (array_key_exists('json', $o)) {
            $send = ['json' => $o['json']];
        } else {
            $send = [];
        }

        $t = hrtime(true);
        $status = null;
        $body = '';
        $headers = [];
        $error = null;
        $sent = true;
        try {
            $r = $http->send($method, $url, $send);
            $status = $r->status();
            $body = $r->body();
            $headers = $r->headers();
        } catch (ConnectionException $e) {
            // cURL 5, 6, 7 and 35: no connection was made. Anything else may have reached the provider.
            $sent = ! preg_match('/cURL error (5|6|7|35|60):/', $e->getMessage());
            $error = $sent ? 'The provider did not answer in time.' : 'The provider could not be reached. Nothing was sent.';
        }
        $failed = $status === null || $status >= 500;
        $failed ? Cache::put($breaker, (int) Cache::get($breaker, 0) + 1, 60) : Cache::forget($breaker);

        $log = ProviderRequest::create([
            'integration_account_id' => $this->account->id, 'operation' => $operation, 'method' => strtoupper($method),
            'url' => self::cleanUrl($url, $o['query'] ?? []),
            'request_redacted' => self::redact($o['json'] ?? $o['form'] ?? (isset($o['body']) ? (json_decode($o['body'], true) ?? ['raw' => mb_substr($o['body'], 0, 200)]) : [])),
            'response_status' => $status,
            'response_redacted' => ! empty($o['secret']) ? ['hidden' => 'This answer holds a token.'] : self::redact(json_decode($body, true) ?? ['text' => $error ?? (str_contains(self::ct($headers), 'pdf') || str_contains(self::ct($headers), 'octet') ? '[file, '.strlen($body).' bytes]' : mb_substr(mb_scrub($body), 0, 500))]),
            'duration_ms' => (int) ((hrtime(true) - $t) / 1e6), 'correlation_id' => $this->correlation,
        ]);

        return new ProviderResponse($status, $body, $headers, $log->id, $error, $sent);
    }

    private static function ct(array $headers): string
    {
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'content-type') {
                return strtolower(is_array($v) ? $v[0] : $v);
            }
        }

        return '';
    }

    private static function cleanUrl(string $url, array $query): string
    {
        $url = preg_replace('#(/auth/token/)[^/?]+#', '$1[hidden]', $url);

        return $query ? $url.'?'.urldecode(http_build_query(self::redact($query))) : $url;
    }

    public static function redact(mixed $v, int $depth = 0): mixed
    {
        if (is_string($v)) {
            return strlen($v) > 600 ? mb_substr(mb_scrub($v), 0, 120).'… ['.strlen($v).' characters]' : mb_scrub($v);
        }
        if (! is_array($v) || $depth > 8) {
            return is_array($v) ? '[…]' : $v;
        }
        $out = [];
        foreach (array_is_list($v) ? array_slice($v, 0, 50) : $v as $k => $x) {
            $out[$k] = match (true) {
                $k === 'parameters' => '[personal]',
                is_string($k) && preg_match(self::SECRET, $k) && ! is_array($x) => '[hidden]',
                is_string($k) && preg_match(self::PERSONAL, $k) && is_scalar($x) => '[personal]',
                $k === 'data' && is_string($x) => self::redact(json_decode($x, true) ?? '[text]', $depth + 1),
                default => self::redact($x, $depth + 1),
            };
        }

        return $out;
    }
}
