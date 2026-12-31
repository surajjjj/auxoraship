<?php

namespace App\Modules\Connectors\Services;

use App\Modules\Connectors\ProviderResponse;
use App\Modules\Connectors\Result;
use App\Modules\Connectors\ServiceAdapter;

/** E-invoices (IRN) through the government-format API of ClearTax. */
final class ClearTax extends ServiceAdapter
{
    protected const CHECK_URL = true;

    public static function code(): string
    {
        return 'cleartax';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'url', 'label' => 'API address', 'type' => 'text', 'required' => true, 'help' => 'ClearTax gives you this address. It differs for the test and the live system.'],
            ['key' => 'token', 'label' => 'Auth token', 'type' => 'password', 'required' => true],
            ['key' => 'gstin', 'label' => 'Your GSTIN', 'type' => 'text', 'required' => true],
        ];
    }

    private function call(string $op, string $method, string $path, array $o = []): ProviderResponse
    {
        return $this->http->call($op, $method, rtrim($this->credential('url'), '/').'/einv/v1/govt/api'.$path, $o + ['headers' => ['x-cleartax-auth-token' => $this->credential('token'), 'x-cleartax-product' => 'EInvoice', 'gstin' => $this->credential('gstin')]]);
    }

    public function check(): Result
    {
        // There is no login test. Asking for an invoice that cannot exist shows whether the token is accepted.
        $r = $this->call('check', 'GET', '/Invoice/irn/'.str_repeat('0', 64));

        return $r->status === null || $r->status >= 500 || in_array($r->status, [401, 403], true) || ! is_array($r->json()) ? $r->failure($r->ok() ? 'This address did not answer like ClearTax.' : '') : Result::ok(['external_account_id' => strtoupper($this->credential('gstin'))], $r->requestId);
    }

    private static function read(ProviderResponse $r, \Closure $ok): Result
    {
        $j = is_array($r->json()) ? (array_is_list($r->json()) ? ($r->json()[0] ?? []) : $r->json()) : [];
        $j = $j['govt_response'] ?? $j;
        if (($j['Success'] ?? null) === 'Y') {
            return $ok($j);
        }
        $why = collect($j['ErrorDetails'] ?? [])->map(fn ($e) => trim(($e['error_code'] ?? '').' '.($e['error_message'] ?? '')))->implode('; ');

        return $why !== '' && $r->status < 500 ? Result::refused('irn_refused', $why, $r->requestId) : ($r->ok() ? Result::unknown('The invoice portal gave no clear answer.', $r->requestId) : $r->failure());
    }

    /** Sending the same document again is safe: the portal returns the number that exists. data: {irn, ack_number, ack_at, signed_qr} */
    public function register(array $body): Result
    {
        $r = $this->call('irn', 'POST', '/Invoice/', ['json' => $body, 'timeout' => 60]);

        return self::read($r, fn ($j) => empty($j['Irn']) ? Result::unknown('The invoice portal sent no IRN.', $r->requestId)
            : Result::ok(['irn' => $j['Irn'], 'ack_number' => (string) ($j['AckNo'] ?? ''), 'ack_at' => $j['AckDt'] ?? null, 'signed_qr' => $j['SignedQRCode'] ?? null], $r->requestId));
    }

    /** $reason: 1 duplicate, 2 data entry mistake, 3 order cancelled, 4 other */
    public function cancel(string $irn, string $reason, string $text): Result
    {
        $r = $this->call('irn_cancel', 'POST', '/Cancel', ['json' => ['irn' => $irn, 'CnlRsn' => $reason, 'CnlRem' => mb_substr($text, 0, 100)]]);

        return self::read($r, fn ($j) => Result::ok(['cancelled_at' => $j['CancelDate'] ?? null], $r->requestId));
    }
}
