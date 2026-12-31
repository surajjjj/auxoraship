<?php

namespace App\Modules\Notifications;

use App\Models\NotificationTemplate;

final class Templates
{
    public const ALL = [
        'out_for_delivery' => ['Your order {{order_number}} is out for delivery', "Hello {{name}},\n\nYour order {{order_number}} from {{brand}} is out for delivery today with {{courier}}. {{cod_line}}\n\nTrack it: {{tracking_url}}"],
        'delivered' => ['Your order {{order_number}} was delivered', "Hello {{name}},\n\nYour order {{order_number}} from {{brand}} was delivered. Thank you for shopping with us."],
        'ndr' => ['We could not deliver your order {{order_number}}', "Hello {{name}},\n\n{{courier}} could not deliver your order {{order_number}} from {{brand}}. Reason: {{reason}}.\n\nCheck your address and phone, or ask for a new date here: {{tracking_url}}"],
    ];

    public static function seed(): void
    {
        foreach (self::ALL as $code => [$subject, $body]) {
            NotificationTemplate::firstOrCreate(['code' => $code, 'channel' => 'email', 'language' => 'en'], ['subject' => $subject, 'body' => $body, 'status' => 'approved']);
        }
    }

    public static function fill(string $text, array $data): string
    {
        return trim(preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => (string) ($data[$m[1]] ?? ''), $text));
    }
}
