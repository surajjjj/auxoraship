<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** An expected failure, returned as RFC 9457 problem details. */
final class Problem extends \RuntimeException
{
    /** @param list<array{field?: string, code?: string, message: string}> $errors */
    public function __construct(public readonly int $status, public readonly string $problemCode, string $detail, public readonly array $errors = [], public readonly array $headers = [])
    {
        parent::__construct($detail);
    }

    public static function notFound(string $what = 'Record'): self
    {
        return new self(404, 'not_found', "$what was not found in your account.");
    }

    public static function invalid(string $field, string $message, string $code = 'invalid'): self
    {
        return new self(422, $code, $message, [['field' => $field, 'code' => $code, 'message' => $message]]);
    }

    public static function conflict(string $code, string $message): self
    {
        return new self(409, $code, $message);
    }

    public function report(): bool
    {
        return true; // expected: keep it out of the error log
    }

    public function render(): JsonResponse
    {
        return self::response($this->status, $this->problemCode, $this->getMessage(), $this->errors, $this->headers);
    }

    public static function response(int $status, string $code, string $detail, array $errors = [], array $headers = []): JsonResponse
    {
        return response()->json(array_filter([
            'type' => 'https://auxoraship.example/problems/'.$code,
            'title' => Response::$statusTexts[$status] ?? 'Error',
            'status' => $status,
            'code' => $code,
            'detail' => $detail,
            'errors' => $errors ?: null,
            'request_id' => request()->attributes->get('request_id') ?? (string) Str::uuid7(),
        ], fn ($v) => $v !== null), $status, ['Content-Type' => 'application/problem+json'] + $headers);
    }
}
