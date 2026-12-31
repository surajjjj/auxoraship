<?php

namespace App\Support;

/** A link that anyone with it can open. It names the company and the record and holds a signature, so it cannot be guessed. */
final class PublicLink
{
    public static function token(string $purpose, string $id): string
    {
        $raw = hex2bin(str_replace('-', '', Tenancy::require().$id));

        return rtrim(strtr(base64_encode($raw.self::sign($purpose, $raw)), '+/', '-_'), '=');
    }

    /** @return array{string, string}|null tenant and record */
    public static function open(string $purpose, string $token): ?array
    {
        $b = base64_decode(strtr($token, '-_', '+/'), true);
        if ($b === false || strlen($b) !== 42 || ! hash_equals(self::sign($purpose, substr($b, 0, 32)), substr($b, 32))) {
            return null;
        }
        $id = fn (string $x) => preg_replace('/^(.{8})(.{4})(.{4})(.{4})(.{12})$/', '$1-$2-$3-$4-$5', bin2hex($x));

        return [$id(substr($b, 0, 16)), $id(substr($b, 16, 16))];
    }

    private static function sign(string $purpose, string $raw): string
    {
        return substr(hash_hmac('sha256', $purpose.$raw, config('auxoraship.hash_key'), true), 0, 10);
    }
}
