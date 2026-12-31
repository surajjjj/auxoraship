<?php

use App\Models\ImportJob;
use App\Models\ReportExport;
use App\Models\User;
use App\Modules\Connectors\Catalogue;
use App\Modules\Connectors\Custom\OwnStore;
use App\Modules\Connectors\PlatformApps;
use App\Modules\Connectors\Vault;
use App\Modules\Orders\ChannelSync;
use App\Modules\Platform\Housekeeping;
use App\Modules\Platform\Monitor;
use App\Modules\Platform\TenantSetup;
use App\Modules\Prepaid\Razorpay;
use App\Modules\Prepaid\Rules;
use App\Modules\Tracking\Tracker;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** One company's error must not stop the others. */
$each = fn (Closure $work) => fn () => Tenancy::each(function () use ($work) {
    try {
        $work();
    } catch (Throwable $e) {
        report($e);
    }
});

Artisan::command('auxoraship:tick', fn () => $each(Housekeeping::tick(...))())->purpose('Restart whatever is due: events, webhooks, syncs, automation');
Artisan::command('auxoraship:track', fn () => $each(fn () => Tracker::poll())())->purpose('Ask couriers for the newest scans');
Artisan::command('auxoraship:watch', fn () => $each(Housekeeping::watch(...))())->purpose('Find late parcels and missed pickups');
Artisan::command('auxoraship:nightly', fn () => $each(Housekeeping::nightly(...))())->purpose('Courier statistics and money checks');

Artisan::command('auxoraship:monitor', fn () => Monitor::watch())->purpose('Check the server itself and tell the administrator about problems');

Artisan::command('auxoraship:clean', function () use ($each) {
    $each(function () {
        foreach (ReportExport::where('status', 'ready')->where('expires_at', '<', now())->get() as $r) {
            Storage::delete($r->file_key);
            $r->update(['status' => 'expired', 'file_key' => null]);
        }
        foreach (ImportJob::whereIn('status', ['completed', 'failed'])->where('created_at', '<', now()->subDays(90))->pluck('file_key') as $k) {
            Storage::delete($k);
        }
        DB::table('idempotency_keys')->where('tenant_id', Tenancy::require())->where('expires_at', '<', now())->delete();
        DB::table('notifications')->where('tenant_id', Tenancy::require())->where('created_at', '<', now()->subDays(180))->delete();
    })();
    DB::table('password_reset_tokens')->where('created_at', '<', now()->subDay())->delete();
})->purpose('Remove expired reports, uploads and keys');

Artisan::command('auxoraship:retain {--days=90}', function () {
    $days = max(30, (int) $this->option('days'));
    $db = DB::connection('owner');
    // These logs refuse changes, so the owner lifts the guard for this one statement. Bookings keep their proof.
    $n = $db->transaction(function () use ($db, $days) {
        $db->statement('alter table provider_requests disable trigger user');
        $n = $db->delete('delete from provider_requests p where created_at < now() - make_interval(days => ?) and not exists (select 1 from awbs a where a.provider_request_id = p.id) and not exists (select 1 from booking_attempts b where b.provider_request_id = p.id)', [$days]);
        $db->statement('alter table provider_requests enable trigger user');

        return $n;
    });
    $m = $db->delete("delete from inbound_events where created_at < now() - make_interval(days => ?) and status in ('processed','ignored')", [$days]);
    $this->info("Removed $n courier calls and $m received webhooks older than $days days.");
})->purpose('Remove old technical logs. Needs the owner database login');

Artisan::command('auxoraship:setup', function () {
    Catalogue::sync();
    $this->info('Connectors, permissions and pincodes are up to date.');
})->purpose('Write the connector catalogue, permissions and pincodes. Run it after every deploy');

Artisan::command('auxoraship:rewrap', function () {
    $n = 0;
    Tenancy::each(function () use (&$n) {
        $n += Vault::rewrap();
    });
    $n += PlatformApps::rewrap() + Monitor::rewrap() + Rules::rewrap() + Razorpay::rewrap();
    $this->info("$n secrets now use the newest key.");
})->purpose('After adding a new CREDENTIAL_KEYS entry: move all stored secrets to it');

Artisan::command('auxoraship:company {name} {email} {--person=Owner} {--staff}', function (TenantSetup $setup) {
    $email = strtolower($this->argument('email'));
    if (validator(['email' => $email], ['email' => 'required|email:rfc'])->fails() || User::whereRaw('lower(email) = ?', [$email])->exists()) {
        $this->error('This email is not valid or already has an account.');

        return 1;
    }
    $u = User::create(['email' => $email, 'full_name' => $this->option('person'), 'password_hash' => Hash::make(Str::random(40))]);
    $setup->create($this->argument('name'), $u);
    if ($this->option('staff')) {
        $this->call('auxoraship:platform-admin', ['email' => $email]);
    }
    $token = Str::random(48);
    DB::table('password_reset_tokens')->upsert(['email' => $email, 'token' => hash('sha256', $token), 'created_at' => now()], 'email');
    $this->info('The company is ready. Choose the password of '.$email.' here within one hour:');
    $this->line(rtrim(config('auxoraship.panel_url'), '/')."/reset?token=$token&email=".urlencode($email));
})->purpose('Make a company and its owner while sign-up is closed');

Artisan::command('auxoraship:own-store {company} {label} {url} {--since=}', function () {
    // The key comes in on standard input, so it is never in the list of processes or in the shell history.
    $key = trim((string) fgets(STDIN));
    $t = DB::connection('owner')->table('tenants')->where('name', $this->argument('company'))->get();
    if ($t->count() !== 1 || strlen($key) < 32) {
        $this->error($t->count() !== 1 ? 'No single company has this name.' : 'Send the key of the store on standard input.');

        return 1;
    }

    return Tenancy::run($t[0]->id, function () use ($key) {
        $a = OwnStore::connect($this->argument('label'), $this->argument('url'), $key, $this->option('since'));
        $this->info("{$a->label}: {$a->status}".($a->last_error ? ". {$a->last_error}" : ''));
        if ($a->status !== 'active') {
            return 1;
        }
        $this->info(OwnStore::products($a).' products are ready.');
        $r = ChannelSync::pull($a, 'manual');
        $this->info("Orders read: {$r->read_count}, new or changed: {$r->changed_count}, not taken: {$r->error_count}. {$r->error}");

        return 0;
    });
})->purpose('Connect a shop of your own that offers orders in our own format, see docs/connectors.md');

Artisan::command('auxoraship:platform-admin {email} {--remove}', function () {
    $u = User::whereRaw('lower(email) = ?', [strtolower($this->argument('email'))])->first();
    if (! $u) {
        $this->error('No account with this email.');

        return 1;
    }
    DB::connection('owner')->table('users')->where('id', $u->id)->update(['is_platform_admin' => ! $this->option('remove'), 'mfa_required' => true]);
    $this->info($this->option('remove') ? 'Removed.' : 'Done. This person must turn on two-step sign-in.');
})->purpose('Give or take away access to the Auxoraship staff page');

Schedule::command('auxoraship:tick')->everyMinute()->withoutOverlapping(10)->onOneServer();
Schedule::command('auxoraship:monitor')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer()->runInBackground();
Schedule::command('auxoraship:track')->everyFiveMinutes()->withoutOverlapping(30)->onOneServer()->runInBackground();
Schedule::command('auxoraship:watch')->hourly()->withoutOverlapping()->onOneServer()->runInBackground();
Schedule::command('auxoraship:nightly')->dailyAt('01:30')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('auxoraship:clean')->dailyAt('03:00')->timezone('Asia/Kolkata')->onOneServer();
Schedule::command('horizon:snapshot')->everyFiveMinutes()->onOneServer();
Schedule::command('queue:prune-failed --hours=336')->daily();
