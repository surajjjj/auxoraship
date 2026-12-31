<?php

namespace App\Modules\Connectors\Custom;

use App\Models\CustomConnector;
use App\Models\CustomConnectorVersion;
use App\Models\IntegrationAccount;
use App\Models\Product;
use App\Models\Sku;
use App\Modules\Connectors\Accounts;
use App\Modules\Connectors\ProviderHttp;
use App\Support\Audit;
use App\Support\SafeUrl;
use Illuminate\Support\Facades\DB;

/** A shop of the company itself with one small file that offers its orders in our own field names. It is an ordinary builder connector. */
final class OwnStore
{
    public const ORDER = ['external_order_id', 'order_number', 'placed_at', 'source_updated_at', 'source_version', 'cancelled_at', 'payment_method', 'payment_status', 'subtotal_minor', 'discount_minor', 'shipping_minor', 'total_minor', 'cod_amount_minor', 'notes', 'tags', 'shipping_address', 'store_shipment'];

    public const ITEM = ['external_item_id', 'sku', 'name', 'quantity', 'unit_price_minor'];

    public static function definition(string $path): array
    {
        $read = ['method' => 'GET', 'path' => $path, 'query' => ['what' => '{{what}}', 'since' => '{{since}}', 'page' => '{{page}}'], 'list' => 'orders', 'paged' => true];

        return Definition::from(['auth' => ['in' => 'header', 'name' => 'X-Api-Key'], 'operations' => ['orders' => $read],
            'mapping' => ['order' => array_combine(self::ORDER, self::ORDER) + ['currency' => ['value' => 'INR']], 'item' => array_combine(self::ITEM, self::ITEM)]]);
    }

    public static function connect(string $label, string $url, string $key, ?string $since): IntegrationAccount
    {
        SafeUrl::check($url, 'url');
        $p = parse_url($url);
        $have = CustomConnector::where('name', $label)->where('kind', 'channel')->first();
        $old = $have ? IntegrationAccount::whereIn('custom_connector_version_id', CustomConnectorVersion::where('custom_connector_id', $have->id)->select('id'))->where('status', '!=', 'revoked')->first() : null;
        if ($old) { // Run again: only the key is new.
            Accounts::update($old, ['credentials' => ['api_key' => $key]]);

            return $old->refresh();
        }
        $c = DB::transaction(function () use ($have, $label, $p) {
            $c = $have ?? tap(new CustomConnector(['name' => $label, 'kind' => 'channel']), fn ($c) => Audit::save('custom_connector.created', $c));
            CustomConnectorVersion::create(['custom_connector_id' => $c->id, 'version' => 1 + (int) CustomConnectorVersion::where('custom_connector_id', $c->id)->max('version'), 'base_url' => "https://{$p['host']}", 'auth_type' => 'api_key', 'definition' => self::definition($p['path'] ?? '/'), 'published_at' => now()]);
            $c->update(['status' => 'active']);

            return $c;
        });

        return Accounts::create(['custom_connector_id' => $c->id, 'label' => $label, 'environment' => 'live', 'credentials' => ['api_key' => $key]] + ($since ? ['import_from' => $since] : []));
    }

    /** Names and weights, so that a parcel can be weighed later. A product that is here already keeps what people wrote. */
    public static function products(IntegrationAccount $a): int
    {
        $n = 0;
        $api = CustomHttp::for($a, new ProviderHttp($a, 100, true));
        for ($page = 1; $page <= 50; $page++) {
            $r = $api->run('orders', ['page' => $page, 'what' => 'products']);
            $rows = $r->json('products', []);
            foreach ($rows as $x) {
                DB::transaction(function () use ($x) {
                    if (! Sku::where('code', $x['sku'])->exists()) {
                        Sku::create(['code' => $x['sku'], 'product_id' => Product::create(['name' => $x['name']])->id] + ($x['weight_g'] > 0 ? ['weight_g' => $x['weight_g']] : []));
                    }
                });
                $n++;
            }
            if (count($rows) < 1) {
                break;
            }
        }

        return $n;
    }
}
