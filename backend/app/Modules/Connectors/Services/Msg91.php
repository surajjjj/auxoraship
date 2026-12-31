<?php

namespace App\Modules\Connectors\Services;

use App\Modules\Connectors\Result;
use App\Modules\Connectors\ServiceAdapter;

/** SMS through a MSG91 flow. In India every text must be registered (DLT) first; the flow holds that text. */
final class Msg91 extends ServiceAdapter
{
    public static function code(): string
    {
        return 'msg91';
    }

    public static function fields(): array
    {
        return [
            ['key' => 'authkey', 'label' => 'Auth key', 'type' => 'password', 'required' => true, 'help' => 'MSG91 panel, under Authkey.'],
            ['key' => 'sender', 'label' => 'Sender ID', 'type' => 'text', 'required' => true, 'help' => 'The six letters that are approved for you.'],
        ];
    }

    public function check(): Result
    {
        $r = $this->http->call('check', 'GET', 'https://api.msg91.com/api/balance.php', ['query' => ['authkey' => $this->credential('authkey'), 'type' => '4'], 'secret' => true]);
        if (! $r->ok()) {
            return $r->failure();
        }

        // The balance comes as a plain number. An error comes as text or as {"type": "error"}.
        return is_numeric(trim($r->body, " \n\r\t\"")) ? Result::ok([], $r->requestId) : Result::refused('login_failed', (string) ($r->json('message') ?? $r->json('msg') ?? 'MSG91 did not accept this auth key.'), $r->requestId);
    }

    public function send(array $m): Result
    {
        $r = $this->http->call('send', 'POST', 'https://api.msg91.com/api/v5/flow/', ['headers' => ['authkey' => $this->credential('authkey')],
            'json' => ['flow_id' => $m['template'], 'sender' => $this->credential('sender'), 'recipients' => [['mobiles' => ltrim($m['to'], '+')] + $m['params']]]]);
        if (! $r->ok()) {
            return $r->failure();
        }

        return $r->json('type') === 'success' ? Result::ok(['message_id' => (string) ($r->json('request_id') ?? $r->json('message'))], $r->requestId) : Result::refused('provider_refused', (string) $r->json('message', 'MSG91 did not accept the message.'), $r->requestId);
    }
}
