<?php

namespace App\Support;

final class Phone
{
    /** Returns +91XXXXXXXXXX for Indian numbers, +digits for others, or null when it cannot be a phone number. */
    public static function e164(?string $raw, string $country = 'IN'): ?string
    {
        $raw = trim((string) $raw);
        $digits = preg_replace('/\D/', '', $raw);
        if ($country === 'IN' && ! (str_starts_with($raw, '+') && ! str_starts_with($raw, '+91'))) {
            $digits = preg_replace('/^(?:0+|91(?=\d{10}$)|0?91(?=\d{10}$))/', '', $digits);

            return preg_match('/^[6-9]\d{9}$/', $digits) ? '+91'.$digits : null;
        }

        return strlen($digits) >= 7 && strlen($digits) <= 15 ? '+'.$digits : null;
    }

    public static function hash(string $e164): string
    {
        return hash_hmac('sha256', $e164, config('auxoraship.hash_key'), true);
    }

    public static function local(?string $e164): string
    {
        return $e164 ? preg_replace('/^\+91(?=\d{10}$)/', '', $e164) : '';
    }

    public static function mask(?string $e164): ?string
    {
        return $e164 ? str_repeat('•', max(0, strlen($e164) - 4)).substr($e164, -4) : null;
    }
}
