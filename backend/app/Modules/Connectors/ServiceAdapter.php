<?php

namespace App\Modules\Connectors;

use App\Models\IntegrationAccount;

/** An account that is neither a store nor a courier: SMS, WhatsApp, a file server, the GST invoice portal. */
abstract class ServiceAdapter
{
    protected ProviderHttp $http;

    protected const PER_MINUTE = 300;

    protected const CHECK_URL = false;

    public function __construct(protected readonly IntegrationAccount $account)
    {
        $this->http = new ProviderHttp($account, static::PER_MINUTE, static::CHECK_URL);
    }

    abstract public static function code(): string;

    abstract public static function fields(): array;

    /** A real call that proves the login works and changes nothing. */
    abstract public function check(): Result;

    /**
     * Sends one message from a template that the provider has approved. data: {message_id}
     *
     * @param  array{to: string, template: string, language: string, params: array<string, string>}  $m  params keep the order of the words in the text
     */
    public function send(array $m): Result
    {
        return Result::unavailable('This account does not send messages.');
    }

    public function verifyWebhook(array $headers, string $body, string $secret): bool
    {
        return false;
    }

    /** @return list<array{message_id: string, status: string, error: ?string}> */
    public function messageUpdates(array $body): array
    {
        return [];
    }

    public static function webhookHelp(): string
    {
        return 'This service sends no messages to Auxoraship.';
    }

    protected function credential(string $key): string
    {
        return (string) ((Vault::get($this->account, 'api_key') ?: [])[$key] ?? '');
    }
}
