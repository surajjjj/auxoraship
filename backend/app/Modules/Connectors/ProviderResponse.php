<?php

namespace App\Modules\Connectors;

final class ProviderResponse
{
    public function __construct(
        public readonly ?int $status,
        public readonly string $body,
        public readonly array $headers,
        public readonly ?string $requestId,
        public readonly ?string $error = null,
        /** False when the request certainly never reached the provider. */
        public readonly bool $sent = true,
    ) {}

    public function ok(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    public function json(?string $path = null, mixed $default = null): mixed
    {
        $j = json_decode($this->body, true);

        return $path === null ? $j : data_get($j, $path, $default);
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $k => $v) {
            if (strcasecmp($k, $name) === 0) {
                return is_array($v) ? ($v[0] ?? null) : $v;
            }
        }

        return null;
    }

    /** Turns a failed response into the right kind of answer for calls that change something at the provider. */
    public function failure(string $message = ''): Result
    {
        if (! $this->sent) {
            return Result::refused('not_sent', $this->error ?? 'The provider could not be reached. Nothing was sent.', $this->requestId);
        }
        if ($this->status === null || $this->status >= 500 || $this->status === 408) {
            return Result::unknown($this->error ?? "The provider answered with error {$this->status}.", $this->requestId);
        }
        $text = $message ?: self::text($this->json()) ?: "The provider answered with error {$this->status}.";

        return Result::refused($this->status === 401 || $this->status === 403 ? 'login_failed' : ($this->status === 429 ? 'provider_rate_limit' : 'provider_refused'), $text, $this->requestId);
    }

    public static function text(mixed $json): string
    {
        if (is_string($json)) {
            return $json;
        }
        foreach (['message', 'error_description', 'description', 'detail', 'error', 'rmk', 'remark', 'responseMsg', 'errors', 'code'] as $k) {
            $v = is_array($json) ? ($json[$k] ?? null) : null;
            if (is_string($v) && $v !== '') {
                return $v;
            }
            if (is_array($v) && $v) {
                return mb_substr(json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 500);
            }
        }

        return '';
    }
}
