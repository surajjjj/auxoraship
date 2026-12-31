<?php

namespace App\Modules\Files;

use App\Models\CodRemittance;
use App\Models\CodRemittanceLine;
use App\Models\CourierInvoice;
use App\Models\CourierInvoiceLine;
use App\Models\ImportJob;
use App\Models\ImportJobError;
use App\Models\IntegrationAccount;
use App\Models\InventoryLevel;
use App\Models\Product;
use App\Models\RateCard;
use App\Models\RateCardSlab;
use App\Models\SalesChannel;
use App\Models\Sku;
use App\Models\Warehouse;
use App\Modules\Events\Outbox;
use App\Modules\Finance\Billing;
use App\Modules\Inventory\Stock;
use App\Modules\Orders\OrderIngestor;
use App\Modules\Prepaid\Prepaid;
use App\Support\Problem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Reads files that people upload. Good rows are kept and each bad row gets its own message. */
final class Importer
{
    /** type => field => [label, required, other names seen in real files] */
    public const FIELDS = [
        'orders' => ['order_number' => ['Order number', true, 'order id,order no,order,name'], 'placed_at' => ['Order date', false, 'date,created at'], 'name' => ['Buyer name', true, 'customer,customer name,shipping name'], 'phone' => ['Phone', true, 'mobile,contact,shipping phone'], 'email' => ['Email', false, ''], 'line1' => ['Address', true, 'address1,address line 1,shipping address,shipping address1'], 'line2' => ['Address line 2', false, 'address2,shipping address2'],
            'city' => ['City', false, 'shipping city'], 'state' => ['State', false, 'province,shipping province'], 'postal_code' => ['Pincode', true, 'pin,zip,postcode,postal code,shipping zip'], 'payment_method' => ['Payment (COD or prepaid)', true, 'payment,payment mode,mode'], 'sku' => ['SKU', false, 'item sku,lineitem sku'], 'item_name' => ['Product name', true, 'product,item,lineitem name'], 'quantity' => ['Quantity', true, 'qty,lineitem quantity'], 'price' => ['Price for one piece (₹)', true, 'unit price,rate,lineitem price'], 'total' => ['Order total (₹)', false, 'amount,order value,grand total'], 'cod_amount' => ['COD amount (₹)', false, 'collectable amount']],
        'products' => ['sku' => ['SKU', true, 'code,item code'], 'name' => ['Product name', true, 'product,title'], 'brand' => ['Brand', false, ''], 'category' => ['Category', false, ''], 'hsn' => ['HSN', false, 'hsn code'], 'gst' => ['GST %', false, 'gst rate,tax,gst'], 'barcode' => ['Barcode', false, 'ean,upc'], 'weight_g' => ['Weight (g)', false, 'weight,weight in grams'], 'length_cm' => ['Length (cm)', false, 'length'], 'width_cm' => ['Width (cm)', false, 'width,breadth'], 'height_cm' => ['Height (cm)', false, 'height'], 'cost' => ['Cost (₹)', false, 'cost price']],
        'inventory' => ['sku' => ['SKU', true, 'code'], 'warehouse' => ['Warehouse code', true, 'warehouse code'], 'quantity' => ['Counted quantity', true, 'qty,stock,on hand']],
        'rate_card' => ['zone' => ['Zone (A to E, INT, or a country code)', true, ''], 'direction' => ['Direction (forward, reverse, rto)', false, 'type'], 'base_weight_g' => ['First weight (g)', true, 'base weight,slab'], 'base_price' => ['First price (₹)', true, 'base price,price'], 'step_weight_g' => ['Extra weight (g)', true, 'additional weight'], 'step_price' => ['Extra price (₹)', true, 'additional price']],
        'courier_invoice' => ['awb' => ['AWB', true, 'awb number,awb no,waybill,tracking number,lrn'], 'amount' => ['Amount without GST (₹)', true, 'freight,charges,total charges,gross amount'], 'tax' => ['GST (₹)', false, 'gst,igst,tax amount'], 'weight_g' => ['Billed weight (g)', false, 'charged weight,billed weight,charged_weight'], 'zone' => ['Zone', false, ''], 'charge_type' => ['Charge type', false, 'type,status']],
        'cod_remittance' => ['awb' => ['AWB', true, 'awb number,awb no,waybill,tracking number'], 'amount' => ['Paid amount (₹)', true, 'cod amount,remitted amount,cod,remittance']],
    ];

    /** Finds a column for each field from the header names. */
    public static function guess(string $type, array $header): array
    {
        $norm = fn ($s) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower((string) $s)));
        $have = array_map($norm, $header);
        $out = [];
        foreach (self::FIELDS[$type] as $f => [$label, , $alias]) {
            foreach ([$f, $label, preg_replace('/\(.*/', '', $label), ...explode(',', $alias)] as $try) {
                $i = $norm($try) === '' ? false : array_search($norm($try), $have, true);
                if ($i !== false) {
                    $out[$f] = $header[$i];
                    break;
                }
            }
        }

        return $out;
    }

    public static function run(ImportJob $job, array $mapping, array $options): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'imp');
        try {
            file_put_contents($tmp, Storage::get($job->file_key));
            $rows = Sheet::rows($tmp);
            $header = array_shift($rows) ?? [];
            $mapping = array_filter($mapping) + self::guess($job->type, $header);
            $missing = array_filter(array_keys(self::FIELDS[$job->type]), fn ($f) => self::FIELDS[$job->type][$f][1] && ! in_array($mapping[$f] ?? null, $header, true));
            if ($missing) {
                throw Problem::invalid('mapping', 'These columns are missing: '.implode(', ', array_map(fn ($f) => self::FIELDS[$job->type][$f][0], $missing)).'.');
            }
            $at = array_map(fn ($name) => array_search($name, $header, true), array_intersect_key($mapping, self::FIELDS[$job->type]));
            $data = [];
            foreach ($rows as $n => $r) {
                $data[$n + 2] = array_map(fn ($i) => $i === false ? '' : trim((string) ($r[$i] ?? '')), $at) + array_fill_keys(array_keys(self::FIELDS[$job->type]), '');
            }
            $job->update(['status' => 'importing', 'total_rows' => count($data)]);
            $bad = self::{$job->type}($job, $data, $options);
            $job->update(['status' => $bad >= count($data) && $data ? 'failed' : 'completed', 'failed_rows' => $bad]);
        } catch (Problem|ValidationException $e) {
            self::error($job, 0, null, $e->getMessage());
            $job->update(['status' => 'failed', 'failed_rows' => $job->total_rows]);
        } catch (\Throwable $e) {
            self::error($job, 0, null, 'The import stopped because of an error on our side.');
            $job->update(['status' => 'failed']);
            report($e);
        } finally {
            @unlink($tmp);
        }
    }

    private static function error(ImportJob $job, int $row, ?string $field, string $message): void
    {
        ImportJobError::create(['import_job_id' => $job->id, 'row_number' => $row, 'field' => $field, 'message' => mb_substr($message, 0, 500)]);
    }

    /** Runs the work for each row in its own savepoint. */
    private static function each(ImportJob $job, array $data, callable $work): int
    {
        $bad = 0;
        foreach ($data as $n => $row) {
            try {
                DB::transaction(fn () => $work($row, $n));
            } catch (Problem $e) {
                $bad++;
                self::error($job, $n, $e->errors[0]['field'] ?? null, $e->getMessage());
            } catch (ValidationException $e) {
                $bad++;
                self::error($job, $n, array_key_first($e->errors()), $e->validator->errors()->first());
            }
        }

        return $bad;
    }

    private static function money(string $v, string $field, bool $required = true): ?int
    {
        $c = preg_replace('/[₹,\s]|Rs\.?|INR/i', '', $v);
        if ($c === '') {
            return $required ? throw Problem::invalid($field, self::label($field).' is empty.') : null;
        }

        return is_numeric($c) ? (int) round(((float) $c) * 100) : throw Problem::invalid($field, "\"$v\" is not an amount.");
    }

    private static function whole(string $v, string $field, int $min = 0): int
    {
        $c = str_replace(',', '', $v);

        return is_numeric($c) && (float) $c == floor((float) $c) && $c >= $min ? (int) $c : throw Problem::invalid($field, "\"$v\" is not a whole number of at least $min.");
    }

    private static function label(string $f): string
    {
        foreach (self::FIELDS as $t) {
            if (isset($t[$f])) {
                return $t[$f][0];
            }
        }

        return $f;
    }

    private static function when(string $v): CarbonImmutable
    {
        if ($v === '') {
            return CarbonImmutable::now();
        }
        // Indian files write the day first.
        if (preg_match('#^(\d{1,2})[/\-.](\d{1,2})[/\-.](\d{2,4})(.*)$#', $v, $m)) {
            if (! checkdate((int) $m[2], (int) $m[1], (int) (strlen($m[3]) === 2 ? "20$m[3]" : $m[3]))) {
                throw Problem::invalid('placed_at', "\"$v\" is not a date. Use day/month/year.");
            }
            $v = (strlen($m[3]) === 2 ? "20$m[3]" : $m[3])."-$m[2]-$m[1]$m[4]";
        }
        try {
            return CarbonImmutable::parse($v, 'Asia/Kolkata');
        } catch (\Throwable) {
            throw Problem::invalid('placed_at', "\"$v\" is not a date.");
        }
    }

    private static function orders(ImportJob $job, array $data, array $o): int
    {
        $c = empty($o['sales_channel_id']) ? SalesChannel::where('type', 'file')->firstOrFail() : SalesChannel::whereIn('type', ['file', 'manual'])->findOrFail($o['sales_channel_id']);
        $groups = [];
        foreach ($data as $n => $r) {
            $groups[$r['order_number'] !== '' ? $r['order_number'] : "row $n"][$n] = $r;
        }
        $bad = 0;
        foreach ($groups as $number => $rows) {
            $n = array_key_first($rows);
            $r = $rows[$n];
            try {
                if ($r['order_number'] === '') {
                    throw Problem::invalid('order_number', 'The order number is empty.');
                }
                $items = [];
                foreach (array_values($rows) as $k => $x) {
                    $items[] = ['external_item_id' => ($x['sku'] ?: 'item').'-'.($k + 1), 'sku' => $x['sku'] ?: null, 'name' => $x['item_name'] ?: $x['sku'], 'quantity' => self::whole($x['quantity'], 'quantity', 1), 'unit_price_minor' => self::money($x['price'], 'price')];
                }
                $sum = array_sum(array_map(fn ($i) => $i['quantity'] * $i['unit_price_minor'], $items));
                $total = self::money($r['total'], 'total', false) ?? $sum;
                $cod = (bool) preg_match('/cod|cash|collect/i', $r['payment_method']);
                if (! $cod && ! preg_match('/pre|paid|online|upi|card/i', $r['payment_method'])) {
                    throw Problem::invalid('payment_method', "\"{$r['payment_method']}\" is not COD or prepaid.");
                }
                $amount = $cod ? (self::money($r['cod_amount'], 'cod_amount', false) ?: $total) : 0;
                $order = ['external_order_id' => (string) $number, 'order_number' => (string) $number, 'placed_at' => self::when($r['placed_at']), 'currency' => 'INR', 'payment_method' => $cod ? ($amount < $total ? 'partial_cod' : 'cod') : 'prepaid', 'cod_amount_minor' => $amount, 'total_minor' => $total, 'subtotal_minor' => $sum,
                    'discount_minor' => max(0, $sum - $total), 'shipping_minor' => max(0, $total - $sum), 'items' => $items, 'warehouse_id' => $o['warehouse_id'] ?? null,
                    'shipping_address' => ['name' => $r['name'], 'phone' => $r['phone'], 'email' => $r['email'] ?: null, 'line1' => $r['line1'], 'line2' => $r['line2'] ?: null, 'city' => $r['city'] ?: null, 'state' => $r['state'] ?: null, 'postal_code' => $r['postal_code'], 'country' => 'IN']];
                Validator::make($order, OrderIngestor::RULES)->validate();
                DB::transaction(fn () => OrderIngestor::ingest($c, $order, 'file'));
            } catch (Problem $e) {
                $bad += count($rows);
                self::error($job, $n, $e->errors[0]['field'] ?? null, $e->getMessage());
            } catch (ValidationException $e) {
                $bad += count($rows);
                self::error($job, $n, array_key_first($e->errors()), $e->validator->errors()->first());
            }
        }

        return $bad;
    }

    private static function products(ImportJob $job, array $data): int
    {
        return self::each($job, $data, function ($r) {
            if ($r['sku'] === '' || $r['name'] === '') {
                throw Problem::invalid('sku', 'SKU and product name are needed.');
            }
            $num = fn ($v, $f, $k = 1) => $v === '' ? null : (is_numeric($v) && $v > 0 ? (int) round($v * $k) : throw Problem::invalid($f, "\"$v\" is not a number."));
            $p = ['name' => $r['name'], 'brand' => $r['brand'] ?: null, 'category' => $r['category'] ?: null, 'hsn_code' => $r['hsn'] ?: null, 'tax_rate_bp' => $r['gst'] === '' ? null : (int) round((float) $r['gst'] * 100)];
            $sku = Sku::where('code', $r['sku'])->first();
            $product = $sku ? tap($sku->product)->update(array_filter($p, fn ($v) => $v !== null)) : Product::create($p);
            Sku::updateOrCreate(['code' => $r['sku']], ['product_id' => $product->id] + array_filter(['barcode' => $r['barcode'] ?: null, 'weight_g' => $num($r['weight_g'], 'weight_g'), 'length_mm' => $num($r['length_cm'], 'length_cm', 10), 'width_mm' => $num($r['width_cm'], 'width_cm', 10), 'height_mm' => $num($r['height_cm'], 'height_cm', 10), 'cost_minor' => self::money($r['cost'], 'cost', false)], fn ($v) => $v !== null));
        });
    }

    /** A stock count: the difference is booked as an adjustment. */
    private static function inventory(ImportJob $job, array $data): int
    {
        return self::each($job, $data, function ($r) use ($job) {
            $sku = Sku::where('code', $r['sku'])->first() ?? throw Problem::invalid('sku', "SKU {$r['sku']} does not exist.");
            $w = Warehouse::where('code', $r['warehouse'])->first() ?? throw Problem::invalid('warehouse', "Warehouse {$r['warehouse']} does not exist.");
            $l = Stock::defaultLocation($w->id);
            $now = (int) InventoryLevel::where('location_id', $l->id)->where('sku_id', $sku->id)->value('on_hand');
            $diff = self::whole($r['quantity'], 'quantity') - $now;
            if ($diff) {
                Stock::move($sku, $l, $diff, 'adjustment', 'import_jobs', $job->id);
            }
        });
    }

    private static function rate_card(ImportJob $job, array $data, array $o): int
    {
        Prepaid::guardPrices();
        $card = RateCard::where('status', 'draft')->findOrFail($o['rate_card_id'] ?? '');

        return self::each($job, $data, function ($r) use ($card) {
            $dir = strtolower($r['direction']) ?: 'forward';
            if (! preg_match('/^([A-E]|INT|[A-Z]{2})$/', strtoupper($r['zone'])) || ! in_array($dir, ['forward', 'reverse', 'rto'], true)) {
                throw Problem::invalid('zone', 'The zone is A to E, INT or a country code, and the direction is forward, reverse or rto.');
            }
            RateCardSlab::updateOrCreate(['rate_card_id' => $card->id, 'zone' => strtoupper($r['zone']), 'direction' => $dir, 'base_weight_g' => self::whole($r['base_weight_g'], 'base_weight_g', 1)], ['base_price_minor' => self::money($r['base_price'], 'base_price'), 'step_weight_g' => self::whole($r['step_weight_g'], 'step_weight_g', 1), 'step_price_minor' => self::money($r['step_price'], 'step_price')]);
        });
    }

    private static function courier_invoice(ImportJob $job, array $data, array $o): int
    {
        $v = Validator::make($o, ['integration_account_id' => 'required|uuid', 'invoice_number' => 'required|string|max:100', 'period_start' => 'required|date', 'period_end' => 'required|date|after_or_equal:period_start', 'due_on' => 'nullable|date'])->validate();
        $a = IntegrationAccount::where('kind', 'courier')->findOrFail($v['integration_account_id']);
        if (CourierInvoice::where('integration_account_id', $a->id)->where('invoice_number', $v['invoice_number'])->exists()) {
            throw Problem::conflict('duplicate', "Bill {$v['invoice_number']} is already imported.");
        }
        $bad = 0;
        $inv = DB::transaction(function () use ($job, $data, $v, &$bad) {
            $inv = CourierInvoice::create($v + ['currency' => 'INR', 'subtotal_minor' => 0, 'tax_minor' => 0, 'total_minor' => 0]);
            $bad = self::each($job, $data, function ($r, $n) use ($inv) {
                if ($r['awb'] === '') {
                    throw Problem::invalid('awb', 'The AWB is empty.');
                }
                $w = $r['weight_g'];
                CourierInvoiceLine::create(['courier_invoice_id' => $inv->id, 'line_number' => $n, 'awb_number' => $r['awb'], 'charge_type' => $r['charge_type'] ?: 'freight', 'billed_weight_g' => $w === '' ? null : (is_numeric($w) ? (int) round($w < 50 && str_contains($w, '.') ? $w * 1000 : $w) : throw Problem::invalid('weight_g', "\"$w\" is not a weight.")),
                    'zone' => $r['zone'] ?: null, 'amount_minor' => self::money($r['amount'], 'amount'), 'tax_minor' => self::money($r['tax'], 'tax', false) ?? 0]);
            });
            $sum = CourierInvoiceLine::where('courier_invoice_id', $inv->id)->selectRaw('coalesce(sum(amount_minor),0) as a, coalesce(sum(tax_minor),0) as t')->first();
            $inv->update(['subtotal_minor' => $sum->a, 'tax_minor' => $sum->t, 'total_minor' => $sum->a + $sum->t]);

            return $inv;
        });
        if ($bad >= count($data)) {
            $inv->delete();

            return $bad;
        }
        Billing::matchInvoice($inv);
        Outbox::emit('courier_invoice.imported', $inv, ['courier_invoice_id' => $inv->id, 'invoice_number' => $inv->invoice_number, 'total_minor' => $inv->total_minor, 'currency' => $inv->currency]);

        return $bad;
    }

    private static function cod_remittance(ImportJob $job, array $data, array $o): int
    {
        $v = Validator::make($o, ['integration_account_id' => 'required|uuid', 'provider_reference' => 'required|string|max:100', 'bank_utr' => 'nullable|string|max:60', 'remitted_on' => 'required|date', 'deductions_minor' => 'nullable|integer|min:0'])->validate();
        $a = IntegrationAccount::where('kind', 'courier')->findOrFail($v['integration_account_id']);
        if (CodRemittance::where('integration_account_id', $a->id)->where('provider_reference', $v['provider_reference'])->exists()) {
            throw Problem::conflict('duplicate', "Payment {$v['provider_reference']} is already imported.");
        }
        $sum = 0;
        $good = [];
        $bad = 0;
        foreach ($data as $n => $r) {
            try {
                if ($r['awb'] === '' || isset($good[$r['awb']])) {
                    throw Problem::invalid('awb', $r['awb'] === '' ? 'The AWB is empty.' : 'This AWB is in the file twice.');
                }
                $good[$r['awb']] = self::money($r['amount'], 'amount');
            } catch (Problem $e) {
                $bad++;
                self::error($job, $n, $e->errors[0]['field'] ?? null, $e->getMessage());
            }
        }
        $sum = array_sum($good);
        $cut = (int) ($v['deductions_minor'] ?? 0);
        if (! $good || $cut > $sum) {
            throw Problem::invalid('deductions_minor', $good ? 'The deductions are more than the paid COD.' : 'No row could be read.');
        }
        DB::transaction(function () use ($v, $sum, $cut, $good) {
            $r = CodRemittance::create(['deductions_minor' => $cut] + $v + ['gross_minor' => $sum, 'net_minor' => $sum - $cut, 'currency' => 'INR']);
            foreach ($good as $awb => $amount) {
                CodRemittanceLine::create(['cod_remittance_id' => $r->id, 'awb_number' => (string) $awb, 'remitted_minor' => $amount]);
            }
            Billing::matchCod($r);
        });

        return $bad;
    }
}
