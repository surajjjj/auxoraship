<?php

namespace App\Modules\Connectors;

use App\Support\Problem;
use Illuminate\Support\Facades\DB;

/** The apps that Auxoraship registers once with each provider. With them a company connects by signing in there, without copying a key. */
final class PlatformApps
{
    /** Permissions that Shopify asks the merchant for. Shopify::check() tests the same ones. */
    public const SHOPIFY_SCOPES = 'read_orders,write_merchant_managed_fulfillment_orders';

    /** @return array<string, array{name: string, docs: string, steps: list<string>, fields: list<array>}> */
    public static function all(): array
    {
        $text = fn ($k, $l, $h = null) => ['key' => $k, 'label' => $l, 'type' => 'text', 'required' => true, 'help' => $h];
        $secret = fn ($k, $l) => ['key' => $k, 'label' => $l, 'type' => 'password', 'required' => true];

        return [
            'shopify' => ['name' => 'Shopify', 'docs' => 'https://shopify.dev/docs/apps/build/authentication-authorization/access-tokens/authorization-code-grant',
                'steps' => ['Make an app in the Shopify Dev Dashboard and allow the return address as redirect URL.', 'Give it the scopes '.self::SHOPIFY_SCOPES.', and ask Shopify for access to protected customer data (name, address, phone, email).', 'To be installed on the stores of other companies, Shopify must review the app first.'],
                'fields' => [$text('client_id', 'Client ID'), $secret('client_secret', 'Client secret')]],
            'amazon_seller' => ['name' => 'Amazon marketplace orders', 'docs' => 'https://developer-docs.amazon.com/sp-api/docs/website-authorization-workflow',
                'steps' => ['Register as a public developer in Seller Central and make an SP-API app with the roles Inventory and Order Tracking, and Direct-to-Consumer Shipping.', 'Add the return address as OAuth redirect URI.', 'Until Amazon has published the app, choose Draft.'],
                'fields' => [$text('application_id', 'Application ID', 'Starts with amzn1.sp.solution or amzn1.sellerapps.app'), $text('client_id', 'LWA client ID'), $secret('client_secret', 'LWA client secret'), ['key' => 'stage', 'label' => 'State of the app', 'type' => 'select', 'required' => true, 'options' => ['draft' => 'Draft', 'published' => 'Published']]]],
            'amazon_shipping' => ['name' => 'Amazon Shipping', 'docs' => 'https://developer-docs.shipping.amazon.com/apis/docs/authorizing-amazon-shipping-api',
                'steps' => ['Make an app with the role Amazon Logistics and add the return address as OAuth redirect URI.', 'Amazon does not publish the sign-in address for India. Copy it from Amazon, up to and including your application ID.'],
                'fields' => [$text('authorize_url', 'Sign-in address from Amazon', 'For example https://ship.amazon.…/authorize/amzn1.…'), $text('client_id', 'LWA client ID'), $secret('client_secret', 'LWA client secret'), ['key' => 'stage', 'label' => 'State of the app', 'type' => 'select', 'required' => true, 'options' => ['draft' => 'Draft', 'published' => 'Published']]]],
            'flipkart' => ['name' => 'Flipkart marketplace orders', 'docs' => 'https://seller.flipkart.com/api-docs/FMSAPI.html',
                'steps' => ['Ask Flipkart for a partner (third-party) application.', 'Add the return address as redirect URL.'],
                'fields' => [$text('app_id', 'Application ID'), $secret('app_secret', 'Application secret')]],
            'wix' => ['name' => 'Wix', 'docs' => 'https://dev.wix.com/docs/build-apps/develop-your-app/access/app-instances/about-app-instances',
                'steps' => ['Make an app in the Wix dev center with the permission Manage Orders.', 'Allow the return address for the page that opens after installing.'],
                'fields' => [$text('app_id', 'App ID'), $secret('app_secret', 'App secret key'), ['key' => 'share_id', 'label' => 'Share link ID', 'type' => 'text', 'required' => false, 'help' => 'Only while the app is not in the Wix App Market']]],
            'bigcommerce' => ['name' => 'BigCommerce', 'docs' => 'https://developer.bigcommerce.com/docs/integrations/apps/guide/auth',
                'steps' => ['Make an app in the BigCommerce developer portal with the scope Orders: modify.', 'Use the return address as auth callback URL.'],
                'fields' => [$text('client_id', 'Client ID'), $secret('client_secret', 'Client secret')]],
        ];
    }

    /** @return array<string, string>|null */
    public static function get(string $code): ?array
    {
        $sealed = isset(self::all()[$code]) ? DB::table('platform_apps')->where('code', $code)->value('sealed') : null;

        return $sealed ? json_decode(Vault::openForPlatform("app|$code", $sealed), true) : null;
    }

    public static function save(string $code, array $given, string $by): void
    {
        $app = self::all()[$code] ?? throw Problem::notFound('App');
        $new = Accounts::clean($app['fields'], $given, self::get($code) ?? []);
        if ($code === 'amazon_shipping' && ! preg_match('#^https://([a-z0-9-]+\.)*amazon\.(in|com|co\.uk|it|fr|es)/[\w./-]+$#', $new['authorize_url'])) {
            throw Problem::invalid('credentials.authorize_url', 'This must be an https address on an Amazon site, without a question mark.');
        }
        DB::table('platform_apps')->upsert([['code' => $code, 'sealed' => Vault::sealForPlatform("app|$code", json_encode($new)), 'updated_by' => $by]], ['code'], ['sealed', 'updated_by']);
    }

    /** For the platform administrator. Secrets are never part of it. */
    public static function present(): array
    {
        return array_map(function (string $code, array $a) {
            $c = self::get($code) ?? [];

            return ['code' => $code, 'ready' => $c !== []] + ['fields' => array_map(fn ($f) => $f + ['value' => $f['type'] === 'password' ? null : ($c[$f['key']] ?? null), 'is_set' => ($c[$f['key']] ?? '') !== ''], $a['fields'])] + $a;
        }, array_keys(self::all()), self::all());
    }

    public static function rewrap(): int
    {
        $n = 0;
        foreach (DB::table('platform_apps')->get() as $x) {
            DB::table('platform_apps')->where('code', $x->code)->update(['sealed' => Vault::sealForPlatform("app|{$x->code}", Vault::openForPlatform("app|{$x->code}", $x->sealed))]);
            $n++;
        }

        return $n;
    }
}
