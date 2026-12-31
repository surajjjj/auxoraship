<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Auxoraship's own apps at Shopify, Amazon and others, for connecting with one click. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(database_path('schema/004_platform_apps.sql')));
    }
};
