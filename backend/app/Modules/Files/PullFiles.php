<?php

namespace App\Modules\Files;

use App\Models\ImportJob;
use App\Models\ImportJobError;
use App\Models\IntegrationAccount;
use App\Models\SyncCursor;
use App\Models\SyncRun;
use App\Modules\Connectors\Registry;
use App\Modules\Connectors\Services\Sftp;
use App\Support\Tenancy;
use App\Support\TenantJob;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Takes new files from an SFTP folder, imports each one and moves it away. */
final class PullFiles extends TenantJob implements ShouldBeUnique
{
    public int $timeout = 1800;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public function __construct(public string $accountId, public string $mode = 'poll')
    {
        $this->forTenant('sync');
    }

    public function uniqueId(): string
    {
        return $this->accountId;
    }

    protected function work(): void
    {
        $a = IntegrationAccount::whereIn('status', ['active', 'error'])->findOrFail($this->accountId);
        SyncCursor::where('integration_account_id', $a->id)->update(['last_polled_at' => now(), 'next_poll_at' => now()->addMinutes(10)]);
        $sftp = new Sftp($a);
        $list = Registry::safely($a, fn () => $sftp->files());
        if (! $list->isOk()) {
            SyncRun::create(['integration_account_id' => $a->id, 'resource' => 'files', 'mode' => $this->mode, 'status' => 'failed', 'error' => $list->message, 'finished_at' => now()]);

            return;
        }
        if (! $list->data['files']) {
            return;
        }
        $run = SyncRun::create(['integration_account_id' => $a->id, 'resource' => 'files', 'mode' => $this->mode, 'status' => 'running']);
        $errors = [];
        $good = 0;
        foreach (array_slice($list->data['files'], 0, 50) as $name) {
            $why = $this->take($sftp, $name);
            $why === null ? $good++ : $errors[] = "$name: $why";
            $moved = $sftp->move($name, $why === null ? 'done' : 'failed');
            if (! $moved->isOk()) {
                $errors[] = "$name: {$moved->message}";
            }
        }
        $run->update(['status' => $errors ? 'partial' : 'succeeded', 'read_count' => count($list->data['files']), 'changed_count' => $good, 'error_count' => count($errors), 'error' => $errors ? mb_substr(implode("\n", $errors), 0, 1000) : null, 'finished_at' => now()]);
    }

    /** Null when the file was imported, otherwise what went wrong. */
    private function take(Sftp $sftp, string $name): ?string
    {
        $r = $sftp->read($name);
        if (! $r->isOk()) {
            return $r->message;
        }
        $body = $r->data['content'];
        $sha = hash('sha256', $body, true);
        $old = ImportJob::where('type', $sftp->type())->where('file_sha256', '\\x'.bin2hex($sha))->first();
        if ($old && $old->status !== 'failed') {
            return 'This exact file was already imported.';
        }
        $key = Tenancy::require().'/uploads/'.now()->format('Y/m').'/'.Str::uuid7().(str_ends_with(strtolower($name), '.xlsx') ? '.xlsx' : '.csv');
        Storage::put($key, $body);
        if ($old) {
            ImportJobError::where('import_job_id', $old->id)->delete();
            $old->update(['status' => 'validating', 'file_key' => $key, 'total_rows' => null, 'failed_rows' => null]);
        }
        $j = $old ?? ImportJob::create(['type' => $sftp->type(), 'file_key' => $key, 'file_sha256' => $sha, 'status' => 'validating']);
        Importer::run($j, [], []);
        $j->refresh();
        if ($j->status === 'failed') {
            return (string) (ImportJobError::where('import_job_id', $j->id)->orderBy('row_number')->value('message') ?? 'The file could not be imported.');
        }

        return $j->failed_rows ? "{$j->failed_rows} of {$j->total_rows} rows have errors. See Imports." : null;
    }
}
