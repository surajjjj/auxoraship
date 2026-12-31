<?php

namespace App\Modules\Connectors\Services;

use App\Modules\Connectors\Result;
use App\Modules\Connectors\ServiceAdapter;

/** WhatsApp Cloud API from Meta. Only approved templates are sent. */
final class WhatsApp extends ServiceAdapter
{
    private const BASE = 'https://graph.facebook.com/v26.0/';

    public static function code(): string
    {
        return 'whatsapp_cloud';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'phone_number_id', 'label' => 'Phone number ID', 'type' => 'text', 'required' => true, 'help' => 'Meta app dashboard, WhatsApp, API Setup. It is not the phone number itself.'],
            ['key' => 'token', 'label' => 'Access token', 'type' => 'password', 'required' => true, 'help' => 'Use a permanent token of a system user, with whatsapp_business_messaging.'],
            ['key' => 'app_secret', 'label' => 'App secret', 'type' => 'password', 'required' => false, 'help' => 'App settings, Basic. Needed only to see "delivered" and "read".'],
        ];
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.$this->credential('token')];
    }

    public function check(): Result
    {
        $r = $this->http->call('check', 'GET', self::BASE.rawurlencode($this->credential('phone_number_id')), ['query' => ['fields' => 'display_phone_number,verified_name'], 'headers' => $this->auth()]);

        return $r->ok() && $r->json('id') ? Result::ok(['name' => $r->json('verified_name'), 'external_account_id' => $r->json('id')], $r->requestId)
            : ((int) $r->json('error.code') === 190 ? Result::refused('login_failed', (string) $r->json('error.message'), $r->requestId) : $r->failure((string) $r->json('error.message', '')));
    }

    public function send(array $m): Result
    {
        // A value may not be empty and may not hold a line break.
        $params = array_map(fn ($v) => ['type' => 'text', 'text' => trim(preg_replace('/\s+/', ' ', $v)) ?: '-'], array_values($m['params']));
        $r = $this->http->call('send', 'POST', self::BASE.rawurlencode($this->credential('phone_number_id')).'/messages', ['headers' => $this->auth(), 'json' => ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => ltrim($m['to'], '+'), 'type' => 'template',
            'template' => ['name' => $m['template'], 'language' => ['code' => $m['language']]] + ($params ? ['components' => [['type' => 'body', 'parameters' => $params]]] : [])]]);

        return $r->ok() && $r->json('messages.0.id') ? Result::ok(['message_id' => $r->json('messages.0.id')], $r->requestId)
            : ($r->ok() ? Result::unknown('WhatsApp gave no message number.', $r->requestId) : $r->failure((string) $r->json('error.message', '')));
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        $key = $this->credential('app_secret');

        return $key !== '' && hash_equals('sha256='.hash_hmac('sha256', $body, $key), $headers['x-hub-signature-256'][0] ?? '');
    }

    public function messageUpdates(array $body): array
    {
        $out = [];
        foreach ($body['entry'] ?? [] as $e) {
            foreach ($e['changes'] ?? [] as $c) {
                foreach ($c['value']['statuses'] ?? [] as $s) {
                    $out[] = ['message_id' => (string) $s['id'], 'status' => (string) $s['status'], 'error' => $s['errors'][0]['title'] ?? null];
                }
            }
        }

        return $out;
    }

    public static function webhookHelp(): string
    {
        return 'In the Meta app open WhatsApp, Configuration. Enter this URL, use the secret below as the verify token, and subscribe to "messages".';
    }
}
