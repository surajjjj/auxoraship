# Laravel store

Send each paid or COD order to Auxoraship and keep the tracking in your own order table. Copy `Auxoraship.php` to `app/Services/` and add the namespace `App\Services`.

```php
// config/services.php
'auxoraship' => ['url' => env('AUXORASHIP_URL'), 'key' => env('AUXORASHIP_KEY'), 'channel' => env('AUXORASHIP_CHANNEL'), 'secret' => env('AUXORASHIP_WEBHOOK_SECRET')],

// app/Jobs/SendOrder.php, dispatched after the order is saved: SendOrder::dispatch($order)->afterCommit()
class SendOrder implements ShouldQueue
{
    use Queueable;

    public $tries = 10;

    public $backoff = [30, 120, 600];

    public function __construct(public Order $order) {}

    public function handle(): void
    {
        $o = $this->order;
        $api = new Auxoraship(config('services.auxoraship.url'), config('services.auxoraship.key'));
        $x = $api->call('POST', '/orders', [
            'external_order_id' => (string) $o->id, 'order_number' => $o->number, 'sales_channel_id' => config('services.auxoraship.channel'),
            'placed_at' => $o->created_at->toIso8601ZuluString(), 'currency' => 'INR', 'payment_method' => $o->is_cod ? 'cod' : 'prepaid',
            'subtotal_minor' => (int) round($o->subtotal * 100), 'total_minor' => (int) round($o->total * 100), 'cod_amount_minor' => $o->is_cod ? (int) round($o->total * 100) : 0,
            'shipping_address' => ['name' => $o->name, 'phone' => $o->phone, 'line1' => $o->address, 'city' => $o->city, 'state' => $o->state, 'postal_code' => $o->pincode, 'country' => 'IN'],
            'items' => $o->items->map(fn ($i) => ['external_item_id' => (string) $i->id, 'sku' => $i->sku, 'name' => $i->name, 'quantity' => $i->quantity, 'unit_price_minor' => (int) round($i->price * 100)])->all(),
        ], "order-$o->id"); // the same key for each try of this order
        $o->update(['auxoraship_id' => $x['id']]);
    }
}

// routes/api.php (no CSRF there)
Route::post('auxoraship', function (Request $r) {
    $h = array_map(fn ($v) => $v[0], $r->headers->all());
    abort_unless(Auxoraship::webhookIsReal(config('services.auxoraship.secret'), $h, $r->getContent()), 401);
    if (Cache::add('auxoraship:'.$r->input('id'), 1, now()->addDays(7))) { // each message once
        UpdateTracking::dispatch($r->all());
    }

    return response()->noContent();
});
```

Subscribe the webhook to `shipment.booked` and `tracking.*`.
