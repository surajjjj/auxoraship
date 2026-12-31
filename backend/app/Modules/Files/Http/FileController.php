<?php

namespace App\Modules\Files\Http;

use App\Models\Document;
use App\Models\ImportJob;
use App\Models\ImportJobError;
use App\Models\ReportExport;
use App\Modules\Files\Importer;
use App\Modules\Files\RunImport;
use App\Modules\Files\Sheet;
use App\Support\Actor;
use App\Support\Audit;
use App\Support\Listing;
use App\Support\Problem;
use App\Support\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

final class FileController
{
    private const SCOPES = ['orders' => 'orders', 'products' => 'inventory', 'inventory' => 'inventory', 'rate_card' => 'rates', 'courier_invoice' => 'finance', 'cod_remittance' => 'finance'];

    /** A file key always starts with the company's own folder. */
    public static function own(array $keys): void
    {
        foreach ($keys as $k) {
            if (! str_starts_with($k, Tenancy::require().'/uploads/') || str_contains($k, '..') || ! Storage::exists($k)) {
                throw Problem::invalid('file_key', 'Upload the file first and send the file_key you got back.');
            }
        }
    }

    public function upload(Request $r)
    {
        $r->validate(['file' => 'required|file|max:20480', 'for' => 'required|in:import,photo']);
        $f = $r->file('file');
        $photo = $r->input('for') === 'photo';
        $ok = $photo ? ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'] : ['text/csv' => 'csv', 'text/plain' => 'csv', 'application/csv' => 'csv', 'application/zip' => 'xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx'];
        $ext = $ok[$f->getMimeType()] ?? throw Problem::invalid('file', $photo ? 'Use a JPG, PNG, WebP or PDF file.' : 'Use a CSV or Excel (.xlsx) file.');
        $key = $f->storeAs(Tenancy::require().'/uploads/'.now()->format('Y/m'), Str::uuid7().'.'.$ext);
        $out = ['file_key' => $key, 'name' => $f->getClientOriginalName()];
        if (! $photo && ($type = $r->input('type')) && isset(Importer::FIELDS[$type])) {
            $rows = array_slice(Sheet::rows($f->getRealPath()), 0, 6);
            $out += ['header' => $rows[0] ?? [], 'sample' => array_slice($rows, 1), 'mapping' => Importer::guess($type, $rows[0] ?? [])];
        }

        return response()->json($out, 201);
    }

    public function fields(string $type)
    {
        $f = Importer::FIELDS[$type] ?? throw Problem::notFound('Import type');

        return response()->json(['type' => $type, 'fields' => array_map(fn ($k, $v) => ['key' => $k, 'label' => $v[0], 'required' => $v[1]], array_keys($f), $f)]);
    }

    public static function start(Request $r, ?string $only = null)
    {
        $d = $r->validate(['type' => 'required|in:'.($only ?? implode(',', array_keys(Importer::FIELDS))), 'file_key' => 'required|string|max:300', 'mapping' => 'nullable|array', 'mapping.*' => 'nullable|string|max:200', 'options' => 'nullable|array']);
        if (! Actor::current()->can(self::SCOPES[$d['type']].':write')) {
            throw new Problem(403, 'missing_permission', 'This needs the '.self::SCOPES[$d['type']].':write permission.');
        }
        self::own([$d['file_key']]);
        $sha = hash('sha256', Storage::get($d['file_key']), true);
        $old = ImportJob::where('type', $d['type'])->where('file_sha256', '\\x'.bin2hex($sha))->first();
        if ($old && $old->status !== 'failed') {
            throw Problem::conflict('same_file', 'This exact file was already imported on '.$old->created_at->setTimezone('Asia/Kolkata')->format('j M Y, H:i').'.');
        }
        if ($old) {
            ImportJobError::where('import_job_id', $old->id)->delete();
            $old->update(['status' => 'queued', 'file_key' => $d['file_key'], 'total_rows' => null, 'failed_rows' => null]);
        }
        $j = $old ?? ImportJob::create(['type' => $d['type'], 'file_key' => $d['file_key'], 'file_sha256' => $sha, 'created_by' => Actor::current()->userId()]);
        Audit::log('import.started', $j, null, ['type' => $d['type']]);
        RunImport::dispatch($j->id, $d['mapping'] ?? [], $d['options'] ?? []);

        return response()->json(self::import($j->refresh()), 202);
    }

    public function importAny(Request $r)
    {
        return self::start($r);
    }

    public function importOrders(Request $r)
    {
        return self::start($r, 'orders');
    }

    public function importBills(Request $r)
    {
        return self::start($r, 'courier_invoice');
    }

    public function importCod(Request $r)
    {
        return self::start($r, 'cod_remittance');
    }

    public static function import(ImportJob $j, bool $full = false): array
    {
        $bad = (int) $j->failed_rows;

        return ['id' => $j->id, 'type' => $j->type, 'kind' => 'import', 'status' => ['queued' => 'queued', 'validating' => 'running', 'importing' => 'running', 'failed' => 'failed', 'completed' => $bad ? 'partly_failed' : 'completed'][$j->status],
            'total' => (int) $j->total_rows, 'succeeded' => $j->status === 'completed' ? max(0, $j->total_rows - $bad) : 0, 'failed' => $bad, 'created_at' => $j->created_at]
            + ($full ? ['results' => ImportJobError::where('import_job_id', $j->id)->orderBy('row_number')->limit(500)->get()->map(fn ($e) => ['reference' => $e->row_number ? "Row {$e->row_number}" : 'File', 'status' => 'failed', 'shipment_id' => null, 'error' => $e->message])] : []);
    }

    public function imports(Request $r)
    {
        return Listing::page($r, Listing::filter($r, ImportJob::query(), ['type', 'status']), self::import(...));
    }

    public static function report(ReportExport $e): array
    {
        return ['id' => $e->id, 'type' => $e->type, 'kind' => 'report', 'status' => ['queued' => 'queued', 'running' => 'running', 'ready' => 'completed', 'failed' => 'failed', 'expired' => 'failed'][$e->status], 'filters' => $e->filters, 'expires_at' => $e->expires_at, 'expired' => $e->status === 'expired', 'created_at' => $e->created_at,
            'url' => $e->status === 'ready' ? URL::temporarySignedRoute('files.report', now()->addMinutes(30), ['tenant' => Tenancy::require(), 'id' => $e->id]) : null];
    }

    /** Signed, short-lived links; the signature covers the company and the file. */
    public function show(string $tenant, string $id)
    {
        return Tenancy::run($tenant, function () use ($id) {
            $d = Document::findOrFail($id);
            $ext = pathinfo($d->storage_key, PATHINFO_EXTENSION);

            return Storage::response($d->storage_key, "{$d->type}-".substr($d->id, -8).".$ext", ['Content-Type' => $d->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'], 'inline');
        });
    }

    public function showReport(string $tenant, string $id)
    {
        return Tenancy::run($tenant, function () use ($id) {
            $e = ReportExport::where('status', 'ready')->findOrFail($id);

            return Storage::download($e->file_key, "{$e->type}-{$e->created_at->format('Y-m-d')}.csv", ['Content-Type' => 'text/csv; charset=utf-8']);
        });
    }

    public function photo(Request $r)
    {
        $k = (string) $r->query('key');
        self::own([$k]);

        return Storage::response($k, null, ['X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'"]);
    }
}
