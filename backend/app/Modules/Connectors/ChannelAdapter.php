<?php

namespace App\Modules\Connectors;

use App\Models\IntegrationAccount;

/** One class per store platform. Orders are returned in the same shape that the public API accepts. */
abstract class ChannelAdapter
{
    use ReadsCredentials;

    protected ProviderHttp $http;

    protected const PER_MINUTE = 100;

    public function __construct(protected readonly IntegrationAccount $account)
    {
        $this->http = new ProviderHttp($account, static::PER_MINUTE, true);
    }

    abstract public static function code(): string;

    abstract public static function fields(): array;

    /** Proves the login works. data: {external_account_id, name} */
    abstract public function check(): Result;

    /** Orders changed since the cursor. data: {orders: [...], cursor: ?string, more: bool} */
    abstract public function changedOrders(?string $cursor, ?string $since): Result;

    /** data: {order} */
    abstract public function order(string $externalId): Result;

    /**
     * Writes tracking back. $f: {external_order_id, items: [{external_item_id, quantity}], awbs, courier, tracking_url, complete}
     * data: {external_ref}
     */
    abstract public function fulfil(array $f): Result;

    /** Can this store give an order to us that it would otherwise send to its own courier? */
    public function canHandOver(): bool
    {
        return false;
    }

    /** The store stops its own courier for this order. Ok only when the store has confirmed it. */
    public function handOver(string $externalId): Result
    {
        return Result::unavailable('This store cannot hand over an order.');
    }

    /** Registers our webhooks. data: {ids} */
    public function registerWebhooks(string $url, string $secret): Result
    {
        return Result::unavailable('Add the webhook in your store settings.');
    }

    abstract public function verifyWebhook(array $headers, string $body, string $secret): bool;

    /** @return array{topic: string, event_id: ?string, order: ?array, order_id: ?string} */
    abstract public function parseWebhook(array $headers, array $body): array;

    public static function webhookHelp(): string
    {
        return 'Auxoraship adds the webhooks to your store by itself, and also checks for changed orders every 5 minutes.';
    }

    protected static function minor(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }
}
