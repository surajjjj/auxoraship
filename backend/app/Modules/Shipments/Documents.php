<?php

namespace App\Modules\Shipments;

use App\Models\Awb;
use App\Models\CourierService;
use App\Models\Document;
use App\Models\IntegrationAccount;
use App\Models\Invoice;
use App\Models\Manifest;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Modules\Connectors\Registry;
use App\Modules\Events\Outbox;
use App\Support\Problem;
use App\Support\Settings;
use App\Support\Tenancy;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Picqer\Barcode\BarcodeGeneratorPNG;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

final class Documents
{
    public static function store(string $type, string $content, string $mime, ?Shipment $s, string $source, ?string $format = null): Document
    {
        $ext = ['application/pdf' => '.pdf', 'image/png' => '.png', 'text/csv' => '.csv'][$mime] ?? '.bin';
        $key = Tenancy::require()."/$type/".now()->format('Y/m').'/'.Str::uuid7().$ext;
        Storage::put($key, $content) ?: throw new \RuntimeException('The file could not be saved.');

        return Document::create(['type' => $type, 'shipment_id' => $s?->id, 'storage_key' => $key, 'mime_type' => $mime, 'sha256' => hash('sha256', $content, true), 'source' => $source, 'format' => $format]);
    }

    public static function present(Document $d): array
    {
        $until = now()->addMinutes(30);

        return ['id' => $d->id, 'type' => $d->type, 'url' => URL::temporarySignedRoute('files.show', $until, ['tenant' => Tenancy::require(), 'id' => $d->id]), 'source' => $d->source, 'mime_type' => $d->mime_type, 'created_at' => $d->created_at, 'expires_at' => $until->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    public static function list(Shipment $s): array
    {
        return Document::where('shipment_id', $s->id)->orderByDesc('created_at')->get()->map(self::present(...))->all();
    }

    /** The courier's own label when there is one, otherwise ours with the courier's real AWB as barcode. */
    public static function label(Shipment $s): Document
    {
        if (! $s->provider_confirmed_at || $s->status === 'cancelled') {
            throw Problem::conflict('not_booked', "{$s->number} has no confirmed AWB, so there is no label.");
        }
        $old = Document::where('shipment_id', $s->id)->where('type', 'label')->orderByRaw("source = 'provider' desc")->orderByDesc('created_at')->first();
        if ($old) {
            return $old;
        }
        $awbs = Awb::where('shipment_id', $s->id)->where('status', 'assigned')->orderByDesc('is_primary')->orderBy('created_at')->get();
        $a = IntegrationAccount::findOrFail(CourierService::findOrFail($s->courier_service_id)->integration_account_id);
        $r = Registry::safely($a, fn () => Registry::courier($a)->label($awbs[0]->awb_number, $s->provider_shipment_id));
        $d = $r->isOk() && $awbs->count() === 1 ? self::store('label', $r->data['content'], $r->data['mime'], $s, 'provider')
            : self::store('label', self::ownLabel($s, $awbs), 'application/pdf', $s, 'auxoraship', 'A6');
        Outbox::emit('shipment.label_ready', $s, ShipmentView::event($s) + ['document_id' => $d->id, 'source' => $d->source]);

        return $d;
    }

    /** The invoice that travels with a parcel to another country. Written once, when the parcel is booked. */
    public static function customs(Shipment $s): ?Document
    {
        $o = $s->order()->with('orderAddresses')->first();
        $to = $o->orderAddresses->firstWhere('type', 'shipping');
        if ($s->direction !== 'forward' || $to->country === 'IN') {
            return null;
        }

        return Document::where('shipment_id', $s->id)->where('type', 'customs')->first() ?? self::store('customs', Pdf::loadView('pdf.customs', ['s' => $s, 'o' => $o, 'to' => $to, 'w' => Warehouse::find($s->warehouse_id), 't' => $t = Tenant::find(Tenancy::require()), 'c' => Customs::of($o, $t),
            'awb' => Awb::where('shipment_id', $s->id)->where('is_primary', true)->value('awb_number'), 'number' => Invoice::where('order_id', $o->id)->where('type', 'tax_invoice')->where('status', 'issued')->value('number'), 'boxes' => $s->packages()->orderBy('sequence')->get(),
            'items' => $s->shipmentItems()->with('orderItem.sku.product')->get()->groupBy('order_item_id')])->setPaper('a4')->output(), 'application/pdf', $s, 'auxoraship', 'A4');
    }

    public static function barcode(string $text, int $height = 60): string
    {
        return 'data:image/png;base64,'.base64_encode((new BarcodeGeneratorPNG)->getBarcode($text, BarcodeGeneratorPNG::TYPE_CODE_128, 2, $height));
    }

    private static function ownLabel(Shipment $s, $awbs): string
    {
        $o = $s->order()->with('orderAddresses')->first();
        $boxes = $s->packages()->with('shipmentItems.orderItem.sku')->orderBy('sequence')->get();

        return Pdf::loadView('pdf.label', ['s' => $s, 'o' => $o, 'to' => $o->orderAddresses->firstWhere('type', 'shipping'), 'w' => Warehouse::find($s->warehouse_id), 'boxes' => $boxes, 'awbs' => $awbs, 'svc' => $s->courierService()->with('courier')->first(),
            't' => Tenant::find(Tenancy::require()), 'support' => Settings::get('brand')])->setPaper([0, 0, 297.64, 419.53])->output();
    }

    public static function manifest(Manifest $m, $shipments): string
    {
        return Pdf::loadView('pdf.manifest', ['m' => $m, 'shipments' => $shipments, 'w' => Warehouse::find($m->warehouse_id), 'a' => IntegrationAccount::find($m->integration_account_id), 't' => Tenant::find(Tenancy::require())])->setPaper('a4')->output();
    }

    /** Joins several labels into one PDF. On A4 paper four labels fit on a page. */
    public static function join(array $docs, string $size): string
    {
        $pdf = new Fpdi('P', 'mm', $size === 'A4' ? 'A4' : [105, 148]);
        $pdf->SetAutoPageBreak(false);
        $n = 0;
        $place = function (callable $draw) use ($pdf, $size, &$n) {
            if ($size !== 'A4') {
                $pdf->AddPage();
                $draw(0, 0, 105, 148);
            } else {
                if ($n % 4 === 0) {
                    $pdf->AddPage();
                }
                $draw(($n % 2) * 105, intdiv($n % 4, 2) * 148.5, 105, 148);
            }
            $n++;
        };
        foreach ($docs as $d) {
            $bytes = Storage::get($d->storage_key);
            if ($d->mime_type === 'image/png') {
                $f = tempnam(sys_get_temp_dir(), 'lbl').'.png';
                file_put_contents($f, $bytes);
                $place(fn ($x, $y, $w, $h) => $pdf->Image($f, $x, $y, $w, 0, 'PNG'));
                unlink($f);

                continue;
            }
            $pages = $pdf->setSourceFile(StreamReader::createByString($bytes));
            for ($p = 1; $p <= $pages; $p++) {
                $tpl = $pdf->importPage($p);
                $z = $pdf->getTemplateSize($tpl);
                $place(function ($x, $y, $w, $h) use ($pdf, $tpl, $z) {
                    $k = min($w / $z['width'], $h / $z['height']);
                    $pdf->useTemplate($tpl, $x, $y, $z['width'] * $k);
                });
            }
        }

        return $pdf->Output('S');
    }
}
