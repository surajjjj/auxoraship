<?php

namespace App\Models;

use App\Support\GlobalModel;

/** Catalogue of built-in adapters. */
class Connector extends GlobalModel
{
    protected $table = 'connectors';

    protected $attributes = ['status' => 'planned'];

    protected $casts = [
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
