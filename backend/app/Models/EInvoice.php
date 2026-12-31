<?php

namespace App\Models;

use App\Support\TenantModel;

/** Registration of a B2B invoice on the GST invoice portal. */
class EInvoice extends TenantModel
{
    protected $table = 'e_invoices';

    protected $attributes = ['status' => 'pending'];

    protected $casts = ['ack_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'updated_at' => 'immutable_datetime'];
}
