<?php

namespace App\Modules\Connectors;

use App\Models\IntegrationAccount;
use App\Models\IntegrationCredential;
use App\Support\Tenancy;
use Illuminate\Support\Facades\DB;

/**
 * Envelope encryption for provider credentials. Each secret has its own data key; the data key is wrapped by a
 * master key from the environment. The tenant and account are bound in, so a copied row cannot be opened elsewhere.
 */
final class Vault
{
    public static function put(IntegrationAccount $account, string $type, array|string $secret, ?\DateTimeInterface $expires = null): void
    {
        $plain = is_array($secret) ? json_encode($secret) : $secret;
        $aad = self::aad($account->id, $type);
        [$kid, $master] = self::keys()[0];
        $dataKey = random_bytes(32);
        DB::transaction(function () use ($account, $type, $plain, $aad, $kid, $master, $dataKey, $expires) {
            IntegrationCredential::where('integration_account_id', $account->id)->where('credential_type', $type)->whereNull('superseded_at')
                ->update(['superseded_at' => now(), 'ciphertext' => '\\x', 'wrapped_data_key' => '\\x']);
            IntegrationCredential::create([
                'integration_account_id' => $account->id, 'credential_type' => $type, 'kms_key_id' => $kid,
                'ciphertext' => self::seal($plain, $dataKey, $aad), 'wrapped_data_key' => self::seal($dataKey, $master, $aad),
                'expires_at' => $expires, 'rotated_at' => now(),
            ]);
        });
    }

    public static function get(IntegrationAccount $account, string $type): array|string|null
    {
        $c = IntegrationCredential::where('integration_account_id', $account->id)->where('credential_type', $type)->whereNull('superseded_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))->first();
        if (! $c) {
            return null;
        }
        $aad = self::aad($account->id, $type);
        $plain = self::open($c->ciphertext, self::open($c->wrapped_data_key, self::master($c->kms_key_id), $aad), $aad);
        $json = json_decode($plain, true);

        return is_array($json) ? $json : $plain;
    }

    /** Wraps every data key with the newest master key. The secrets themselves are not touched. */
    public static function rewrap(): int
    {
        [$kid, $master] = self::keys()[0];
        $n = 0;
        foreach (IntegrationCredential::whereNull('superseded_at')->where('kms_key_id', '!=', $kid)->get() as $c) {
            $aad = self::aad($c->integration_account_id, $c->credential_type);
            $c->update(['wrapped_data_key' => self::seal(self::open($c->wrapped_data_key, self::master($c->kms_key_id), $aad), $master, $aad), 'kms_key_id' => $kid, 'rotated_at' => now()]);
            $n++;
        }

        return $n;
    }

    /** For secrets that are not tied to a provider account, such as a webhook signing secret. */
    public static function sealFor(string $purpose, string $plain): string
    {
        [$kid, $master] = self::keys()[0];

        return $kid.':'.base64_encode(self::seal($plain, $master, Tenancy::require().'|'.$purpose));
    }

    public static function openFor(string $purpose, string $sealed): string
    {
        [$kid, $data] = explode(':', $sealed, 2);

        return self::open(base64_decode($data), self::master($kid), Tenancy::require().'|'.$purpose);
    }

    public static function sealForUser(string $userId, string $plain): string
    {
        [$kid, $master] = self::keys()[0];

        return $kid.':'.base64_encode(self::seal($plain, $master, 'user|'.$userId));
    }

    public static function openForUser(string $userId, string $sealed): string
    {
        [$kid, $data] = explode(':', $sealed, 2);

        return self::open(base64_decode($data), self::master($kid), 'user|'.$userId);
    }

    /** For things that belong to Auxoraship itself and not to one company. */
    public static function sealForPlatform(string $purpose, string $plain): string
    {
        [$kid, $master] = self::keys()[0];

        return $kid.':'.base64_encode(self::seal($plain, $master, 'platform|'.$purpose));
    }

    public static function openForPlatform(string $purpose, string $sealed): string
    {
        [$kid, $data] = explode(':', $sealed, 2);

        return self::open(base64_decode($data), self::master($kid), 'platform|'.$purpose);
    }

    private static function aad(string $account, string $type): string
    {
        return Tenancy::require()."|$account|$type";
    }

    private static function seal(string $plain, string $key, string $aad): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return $nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $aad, $nonce, $key);
    }

    private static function open(string $box, string $key, string $aad): string
    {
        $n = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($box, $n), $aad, substr($box, 0, $n), $key);

        return $plain === false ? throw new \RuntimeException('A stored credential could not be decrypted.') : $plain;
    }

    /** @return non-empty-list<array{string, string}> */
    private static function keys(): array
    {
        $out = [];
        foreach (array_filter(explode(',', (string) config('auxoraship.credential_keys'))) as $pair) {
            [$id, $b64] = explode(':', trim($pair), 2);
            $key = base64_decode($b64, true);
            if ($key === false || strlen($key) !== 32) {
                throw new \RuntimeException("CREDENTIAL_KEYS entry $id must be 32 bytes in base64.");
            }
            $out[] = [$id, $key];
        }

        return $out ?: throw new \RuntimeException('CREDENTIAL_KEYS is not set.');
    }

    private static function master(string $id): string
    {
        foreach (self::keys() as [$k, $key]) {
            if ($k === $id) {
                return $key;
            }
        }
        throw new \RuntimeException("The master key $id is not configured.");
    }
}
