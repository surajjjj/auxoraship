<?php

namespace App\Modules\Shipments;

use App\Models\Order;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Support\Problem;
use App\Support\Settings;

/** What customs asks for when a parcel leaves India. */
final class Customs
{
    /** @return array{purpose: string, terms: string, description: ?string, iec: ?string, lut: ?string, company: string} */
    public static function of(Order $o, Tenant $t): array
    {
        $x = Settings::get('export');

        return ['purpose' => $o->customs['purpose'] ?? 'sale', 'terms' => $o->customs['terms'] ?? $x['terms'] ?? 'DAP', 'description' => $o->customs['description'] ?? null, 'iec' => $x['iec'] ?? null, 'lut' => $x['lut'] ?? null, 'company' => $t->legal_name ?: $t->name];
    }

    /** Stops the booking before a parcel is held at the border for a missing fact. */
    public static function check(Shipment $s): void
    {
        $o = $s->order;
        if ($s->cod_amount_minor > 0) {
            throw Problem::conflict('customs_incomplete', 'Cash on delivery is not possible to another country.');
        }
        if (($o->customs['purpose'] ?? 'sale') === 'sale' && ! Settings::get('export.iec')) {
            throw Problem::conflict('customs_incomplete', 'Goods that are sold abroad need your IEC (Importer Exporter Code). Add it under Settings, Company.');
        }
        foreach ($s->shipmentItems()->with('orderItem')->get() as $i) {
            if (! preg_match('/^\d{6,8}$/', (string) $i->orderItem->hsn_code)) {
                throw Problem::conflict('customs_incomplete', "\"{$i->orderItem->name}\" needs an HSN code with 6 or 8 digits. Add it to the product, or to the order.");
            }
        }
    }
}
