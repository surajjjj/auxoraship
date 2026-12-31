<?php

namespace App\Modules\Notifications;

use App\Models\NotificationTemplate;

final class Templates
{
    public const ALL = [
        'out_for_delivery' => ['Your order {{order_number}} is out for delivery', "Hello {{name}},\n\nYour order {{order_number}} from {{brand}} is out for delivery today with {{courier}}. {{cod_line}}\n\nTrack it: {{tracking_url}}"],
        'delivered' => ['Your order {{order_number}} was delivered', "Hello {{name}},\n\nYour order {{order_number}} from {{brand}} was delivered. Thank you for shopping with us."],
        'ndr' => ['We could not deliver your order {{order_number}}', "Hello {{name}},\n\n{{courier}} could not deliver your order {{order_number}} from {{brand}}. Reason: {{reason}}.\n\nCheck your address and phone, or ask for a new date here: {{tracking_url}}"],
        'cod_confirm' => ['Please confirm your order {{order_number}}', "Hello {{name}},\n\nThank you for your order {{order_number}} from {{brand}}. You pay {{amount}} in cash when it arrives.\n\nPlease confirm that you want it, or cancel it here: {{confirm_url}}\n\nWe send the parcel after you confirm."],
    ];

    /** Texts about an order that has no parcel yet. A rule about a parcel cannot use them. */
    public const ORDER_ONLY = ['cod_confirm'];

    /** Short texts. The same words must be approved at the provider: DLT for SMS, Meta for WhatsApp. */
    public const SHORT = [
        'out_for_delivery' => 'Your order {{order_number}} from {{brand}} is out for delivery today with {{courier}}. Track: {{tracking_url}}',
        'delivered' => 'Your order {{order_number}} from {{brand}} was delivered. Thank you for shopping with us.',
        'ndr' => '{{courier}} could not deliver your order {{order_number}} from {{brand}}. Choose a new date or correct your address: {{tracking_url}}',
        'cod_confirm' => 'Your order {{order_number}} from {{brand}} is cash on delivery, {{amount}}. Please confirm or cancel it here: {{confirm_url}}',
    ];

    /** The words in {{ }} in the order they appear. */
    public static function words(string $body): array
    {
        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $body, $m);

        return array_values(array_unique($m[1]));
    }

    public static function original(string $code, string $channel): ?array
    {
        return $channel === 'email' ? (self::ALL[$code] ?? null) : (isset(self::SHORT[$code]) ? [null, self::SHORT[$code]] : null);
    }

    public static function seed(): void
    {
        foreach (self::ALL as $code => [$subject, $body]) {
            NotificationTemplate::firstOrCreate(['code' => $code, 'channel' => 'email', 'language' => 'en'], ['subject' => $subject, 'body' => $body, 'status' => 'approved']);
        }
        foreach (self::SHORT as $code => $body) {
            foreach (['sms', 'whatsapp'] as $channel) {
                NotificationTemplate::where('code', $code)->where('channel', $channel)->exists() || NotificationTemplate::create(['code' => $code, 'channel' => $channel, 'language' => 'en', 'body' => $body, 'status' => 'draft']);
            }
        }
    }

    public static function fill(string $text, array $data): string
    {
        return trim(preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => (string) ($data[$m[1]] ?? ''), $text));
    }
}
