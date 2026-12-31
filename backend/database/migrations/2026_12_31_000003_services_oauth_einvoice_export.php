<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** SMS, WhatsApp, SFTP and e-invoice accounts; sign-in for other companies' apps; e-invoices; shipping abroad. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(file_get_contents(database_path('schema/003_services_oauth_einvoice_export.sql')));
    }
};
