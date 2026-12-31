<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The unfiltered lists are sorted by time, so they need the time right after the company. */
return new class extends Migration
{
    public function up(): void
    {
        // Compiling a query takes longer than running it here: the overview went from 0.9 to 0.3 seconds without it.
        DB::statement('do $$ begin execute format(\'alter database %I set jit = off\', current_database()); end $$');
        DB::statement('create index if not exists orders_newest on orders (tenant_id, placed_at desc, id)');
        DB::statement('create index if not exists shipments_newest on shipments (tenant_id, created_at desc, id)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists orders_newest, shipments_newest');
    }
};
