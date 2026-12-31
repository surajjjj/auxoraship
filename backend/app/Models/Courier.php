<?php

namespace App\Models;

use App\Support\GlobalModel;

/** The company that carries the parcel. */
class Courier extends GlobalModel
{
    protected $table = 'couriers';

    protected $attributes = ['country' => 'IN'];

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
