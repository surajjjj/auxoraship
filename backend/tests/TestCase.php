<?php

namespace Tests;

use App\Models\User;
use App\Support\Actor;
use App\Support\Settings;
use App\Support\Tenancy;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** Runs on a real PostgreSQL with row-level security. Every test makes its own company, so nothing has to be cleaned up. */
abstract class TestCase extends BaseTestCase
{
    protected string $tenant;

    protected ?User $user = null;

    protected ?string $key = null;

    protected function setUp(): void
    {
        parent::setUp();
        Tenancy::set(null);
        Settings::forget();
        Actor::become(new Actor);
        Cache::flush();
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        DB::disconnect();
        parent::tearDown();
    }

    /** Signs up a new company and works as its owner. */
    protected function company(string $name = 'Asha Store'): static
    {
        $email = Str::lower(Str::random(12)).'@example.com';
        $this->postJson('/panel/register', ['full_name' => 'Asha Rao', 'company' => $name, 'email' => $email, 'password' => 'correct-horse-9'])->assertCreated();
        $this->user = User::where('email', $email)->first();
        $this->tenant = session('tenant_id');

        return $this;
    }

    protected function call_(string $method, string $path, array $data = [], array $headers = []): TestResponse
    {
        Tenancy::set(null);
        Settings::forget();
        Actor::become(new Actor);
        if ($this->key) {
            return $this->json($method, "/v1/$path", $data, $headers + ['Authorization' => "Bearer {$this->key}"] + ($method === 'POST' ? ['Idempotency-Key' => (string) Str::uuid()] : []));
        }

        return $this->actingAs($this->user)->withSession(['tenant_id' => $this->tenant])->json($method, "/panel/v1/$path", $data, $headers);
    }

    protected function get_(string $path): TestResponse
    {
        return $this->call_('GET', $path);
    }

    protected function post_(string $path, array $data = []): TestResponse
    {
        return $this->call_('POST', $path, $data);
    }

    /** Runs code inside the company, as a background job would. */
    protected function inside(\Closure $work): mixed
    {
        return Tenancy::run($this->tenant, $work);
    }

    protected function warehouse(array $d = []): array
    {
        return $this->post_('warehouses', $d + ['code' => 'WH'.random_int(100, 999), 'name' => 'Main '.Str::random(4), 'contact_name' => 'Ravi', 'phone' => '9812345670', 'line1' => '12 MG Road', 'city' => 'New Delhi', 'state' => 'Delhi', 'postal_code' => '110001'])->assertCreated()->json();
    }

    protected function sku(string $code = 'TEE-M', int $stock = 0, ?string $warehouse = null): array
    {
        $p = $this->post_('products', ['name' => "Product $code", 'hsn_code' => '6109', 'tax_rate_bp' => 500, 'skus' => [['code' => $code, 'barcode' => "890$code", 'weight_g' => 300, 'length_mm' => 250, 'width_mm' => 200, 'height_mm' => 30]]])->assertCreated()->json('skus.0');
        if ($stock) {
            $this->post_('inventory/adjustments', ['sku_id' => $p['id'], 'warehouse_id' => $warehouse, 'quantity' => $stock, 'reason' => 'receipt'])->assertCreated();
        }

        return $p;
    }

    public static function orderData(array $d = [], array $to = [], string $sku = 'TEE-M', int $qty = 2): array
    {
        $total = 50000 * $qty;

        return $d + ['external_order_id' => 'X'.Str::random(10), 'order_number' => '#'.random_int(1000, 99999), 'placed_at' => now()->subHour()->toIso8601String(), 'currency' => 'INR', 'payment_method' => 'cod', 'total_minor' => $total,
            'shipping_address' => $to + ['name' => 'Meera Nair', 'phone' => '9876543210', 'line1' => 'Flat 4, Sea View, Carter Road', 'line2' => 'Bandra West', 'city' => 'Mumbai', 'state' => 'Maharashtra', 'postal_code' => '400050', 'country' => 'IN'],
            'items' => [['external_item_id' => '1', 'sku' => $sku, 'name' => 'Cotton tee', 'quantity' => $qty, 'unit_price_minor' => 50000]]];
    }

    protected function order(array $d = [], array $to = []): array
    {
        return $this->post_('orders', self::orderData($d, $to))->assertCreated()->json();
    }

    protected function addTestCourier(): array
    {
        return $this->post_('integrations', ['connector_code' => 'test_courier', 'label' => 'Test', 'environment' => 'sandbox'])->assertCreated()->json();
    }

    protected function booked(array $order, array $d = []): array
    {
        $s = $this->post_('shipments', $d + ['order_id' => $order['id']])->assertStatus(202)->json();

        return $this->get_("shipments/{$s['id']}")->assertOk()->json();
    }
}
