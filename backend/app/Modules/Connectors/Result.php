<?php

namespace App\Modules\Connectors;

/**
 * The only answers an adapter may give.
 * ok: the provider confirmed. refused: the provider said no, or was never reached. unavailable: the provider has no
 * documented way to do this. unknown: the request was sent and no clear answer came back.
 */
final class Result
{
    private function __construct(
        public readonly string $status,
        public readonly array $data = [],
        public readonly ?string $code = null,
        public readonly ?string $message = null,
        public readonly ?string $requestId = null,
    ) {}

    public static function ok(array $data = [], ?string $requestId = null): self
    {
        return new self('ok', $data, requestId: $requestId);
    }

    public static function refused(string $code, string $message, ?string $requestId = null, array $data = []): self
    {
        return new self('refused', $data, $code, mb_substr($message, 0, 1000), $requestId);
    }

    public static function unavailable(string $message): self
    {
        return new self('unavailable', [], 'not_available', $message);
    }

    public static function unknown(string $message, ?string $requestId = null, array $data = []): self
    {
        return new self('unknown', $data, 'no_clear_answer', mb_substr($message, 0, 1000), $requestId);
    }

    public function isOk(): bool
    {
        return $this->status === 'ok';
    }
}
