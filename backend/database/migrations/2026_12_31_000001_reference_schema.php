<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Loads the reviewed SQL schema. Run migrations as the owner role: `php artisan migrate --database=owner`. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(database_path('schema/001_auxoraship.sql')));
        DB::unprepared(file_get_contents(database_path('schema/002_runtime.sql')));
    }
};
