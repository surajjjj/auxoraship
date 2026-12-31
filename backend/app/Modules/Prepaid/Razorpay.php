<?php

namespace App\Modules\Prepaid;

use App\Modules\Connectors\Vault;
use App\Support\Problem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Orders and payments of Razorpay, by its public document:
 * https://razorpay.com/docs/payments/payment-gateway/web-integration/standard/integration-steps
 */
final class Razorpay
{
    /** @return array{key_id: string, key_secret: string, webhook_secret: ?string}|null */
    public static function keys(): ?array
    {
        $x = DB::table('platform_settings')->where('code', 'razorpay')->value('sealed');

        return $x ? json_decode(Vault::openForPlatform('setting|razorpay', $x), true) : null;
    }

    /** An empty secret keeps the saved one. The keys are tried before they are saved. */
    public static function save(array $d, string $by): void
    {
        $old = self::keys();
        $same = $old && $old['key_id'] === $d['key_id'];
        $new = ['key_id' => $d['key_id'], 'key_secret' => ($d['key_secret'] ?? null) ?: ($same ? $old['key_secret'] : throw Problem::invalid('key_secret', 'Enter the secret of this key.')), 'webhook_secret' => ($d['webhook_secret'] ?? null) ?: ($old['webhook_secret'] ?? null)];
        $r = self::call(fn (PendingRequest $h) => $h->get('orders', ['count' => 1]), $new);
        if (! $r->successful()) {
            throw Problem::invalid('key_secret', $r->status() === 401 ? 'Razorpay does not accept this key and secret.' : 'Razorpay answered: '.self::error($r));
        }
        self::write($new, $by);
    }

    public static function remove(): void
    {
        DB::table('platform_settings')->where('code', 'razorpay')->delete();
    }

    private static function write(array $k, ?string $by): void
    {
        DB::table('platform_settings')->updateOrInsert(['code' => 'razorpay'], ['sealed' => Vault::sealForPlatform('setting|razorpay', json_encode($k))] + ($by ? ['updated_by' => $by] : []));
    }

    public static function rewrap(): int
    {
        return ($k = self::keys()) ? (self::write($k, null) ?? 1) : 0;
    }

    public static function present(): array
    {
        $k = self::keys();

        return ['connected' => (bool) $k, 'key_id' => $k['key_id'] ?? null, 'test_mode' => str_starts_with($k['key_id'] ?? '', 'rzp_test_'), 'webhook_set' => ! empty($k['webhook_secret']), 'webhook_url' => rtrim(config('auxoraship.panel_url'), '/').'/public/razorpay'];
    }

    public static function order(int $amount, string $receipt): string
    {
        $r = self::call(fn (PendingRequest $h) => $h->post('orders', ['amount' => $amount, 'currency' => 'INR', 'receipt' => $receipt]));
        $id = $r->json('id');
        if (! $r->successful() || ! is_string($id) || $r->json('amount') !== $amount) {
            throw Problem::conflict('payment_not_started', 'Razorpay did not start the payment: '.self::error($r));
        }

        return $id;
    }

    /** The payment of this order that Razorpay has captured, in full and in rupees. */
    public static function captured(string $order, int $amount): ?string
    {
        $r = self::call(fn (PendingRequest $h) => $h->get('orders/'.rawurlencode($order).'/payments'));
        if (! $r->successful()) {
            throw Problem::conflict('payment_not_checked', 'Razorpay did not say if the payment arrived. It is checked again by itself.');
        }
        foreach ($r->json('items') ?? [] as $p) {
            if (($p['status'] ?? null) === 'captured' && ($p['order_id'] ?? null) === $order && ($p['amount'] ?? null) === $amount && ($p['currency'] ?? null) === 'INR') {
                return $p['id'];
            }
        }

        return null;
    }

    public static function signed(string $body, ?string $signature, ?string $secret): bool
    {
        return $signature && $secret && hash_equals(hash_hmac('sha256', $body, $secret), $signature);
    }

    /** @param \Closure(PendingRequest): Response $work */
    private static function call(\Closure $work, ?array $keys = null): Response
    {
        $k = $keys ?? self::keys() ?? throw Problem::conflict('payment_off', 'Online payment is not connected yet.');
        try {
            return $work(Http::baseUrl('https://api.razorpay.com/v1')->withBasicAuth($k['key_id'], $k['key_secret'])->acceptJson()->asJson()->connectTimeout(5)->timeout(20));
        } catch (ConnectionException) {
            throw Problem::conflict('payment_unreachable', 'Razorpay cannot be reached right now. Try again in a minute.');
        }
    }

    private static function error(Response $r): string
    {
        return mb_substr((string) ($r->json('error.description') ?? "error {$r->status()}"), 0, 200);
    }
}
