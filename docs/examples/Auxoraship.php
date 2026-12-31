<?php

/** Small client for the Auxoraship API. Needs PHP 8.1 with curl. For Laravel see laravel.md. */
final class AuxorashipError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly array $problem)
    {
        parent::__construct("$status ".($problem['code'] ?? '').': '.($problem['detail'] ?? 'No answer'));
    }
}

final class Auxoraship
{
    public function __construct(private readonly string $base, private readonly string $key) {}

    /** The same idempotency key is used for every try, so a repeated POST never happens twice. */
    public function call(string $method, string $path, ?array $body = null, ?string $idempotencyKey = null): ?array
    {
        $headers = ["Authorization: Bearer $this->key", 'Accept: application/json', 'Content-Type: application/json'];
        if ($method === 'POST') {
            $headers[] = 'Idempotency-Key: '.($idempotencyKey ?? bin2hex(random_bytes(16)));
        }
        for ($n = 0; ; $n++) {
            $wait = 2 ** $n;
            $c = curl_init(rtrim($this->base, '/').'/v1'.$path);
            curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
                CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$wait) {
                    if (stripos($h, 'retry-after:') === 0) {
                        $wait = (int) substr($h, 12);
                    }

                    return strlen($h);
                }] + ($body === null ? [] : [CURLOPT_POSTFIELDS => json_encode($body)]));
            $text = curl_exec($c);
            $status = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            $data = is_string($text) ? json_decode($text, true) : null;
            if ($status >= 200 && $status < 300) {
                return $data;
            }
            if (! in_array($status, [0, 429, 502, 503], true) || $n === 3) {
                throw new AuxorashipError($status, $data ?? []);
            }
            sleep($wait);
        }
    }

    public function waitForBooking(string $id, int $seconds = 60): array
    {
        $end = time() + $seconds;
        while (($s = $this->call('GET', "/shipments/$id"))['status'] === 'booking' && time() < $end) {
            sleep(2);
        }

        return $s;
    }

    /** $headers: lower-case names. $body: the raw text, for example file_get_contents('php://input'). */
    public static function webhookIsReal(string $secret, array $headers, string $body): bool
    {
        if (abs(time() - (int) ($headers['webhook-timestamp'] ?? 0)) > 300) {
            return false;
        }
        $want = 'v1,'.base64_encode(hash_hmac('sha256', "{$headers['webhook-id']}.{$headers['webhook-timestamp']}.$body", base64_decode(preg_replace('/^whsec_/', '', $secret)), true));
        foreach (explode(' ', $headers['webhook-signature'] ?? '') as $s) {
            if (hash_equals($want, $s)) {
                return true;
            }
        }

        return false;
    }
}
