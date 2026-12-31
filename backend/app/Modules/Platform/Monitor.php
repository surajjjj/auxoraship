<?php

namespace App\Modules\Platform;

use App\Models\OutboxEvent;
use App\Modules\Connectors\Vault;
use App\Support\Problem;
use App\Support\SafeUrl;
use App\Support\Tenancy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\WaitTimeCalculator;

/**
 * Looks after the server itself, every five minutes. A new problem is told once, then once a day until it is gone.
 * A server that is down cannot tell anyone, so it also calls an outside address while it is well; that service
 * raises the alarm when the calls stop.
 */
final class Monitor
{
    /** @return list<array{code: string, name: string, state: string, value: string}> state: ok, bad or unknown */
    public static function checks(): array
    {
        return array_map(function (string $code, array $c) {
            try {
                [$state, $value] = $c[1]();
            } catch (\Throwable $e) {
                report($e);
                [$state, $value] = ['bad', 'This check could not run.'];
            }

            return ['code' => $code, 'name' => $c[0], 'state' => $state, 'value' => $value];
        }, array_keys($all = self::all()), $all);
    }

    private static function all(): array
    {
        $rate = fn (bool $bad, string $text) => [$bad ? 'bad' : 'ok', $text];

        return [
            'worker' => ['Background worker', function () use ($rate) {
                $on = collect(app(MasterSupervisorRepository::class)->all())->contains(fn ($m) => $m->status === 'running');

                return $rate(! $on, $on ? 'Running' : 'Not running. Bookings, syncs and messages wait.');
            }],
            'queue' => ['Waiting work', function () use ($rate) {
                $s = (int) max([0, ...array_values(app(WaitTimeCalculator::class)->calculate())]);

                return $rate($s > 600, $s > 60 ? 'About '.round($s / 60).' minutes behind' : 'No delay');
            }],
            'events' => ['Events for rules, webhooks and messages', function () use ($rate) {
                $old = null;
                Tenancy::each(function () use (&$old) {
                    $x = OutboxEvent::whereNull('published_at')->min('created_at');
                    $old = $x && (! $old || $x < $old) ? $x : $old;
                });
                $m = $old ? (int) CarbonImmutable::parse($old)->diffInMinutes(now(), true) : 0;

                return $rate($m > 15, $m > 1 ? "The oldest has waited for $m minutes" : 'No delay');
            }],
            'failed' => ['Failed background jobs', function () use ($rate) {
                $n = DB::table('failed_jobs')->where('failed_at', '>', now()->subHour())->count();

                return $rate($n >= 10, "$n in the last hour");
            }],
            'disk' => ['Free disk space', function () use ($rate) {
                $free = disk_free_space(storage_path());
                $part = $free / max(1, disk_total_space(storage_path()));

                return $rate($part < .1 || $free < 3e9, round($free / 1e9, 1).' GB, '.round($part * 100).'%');
            }],
            'backup' => ['Last backup', function () use ($rate) {
                $dir = config('auxoraship.state_path');
                if (! $dir || ! is_dir($dir)) {
                    return ['unknown', 'Backups are not made by this installation.'];
                }
                $done = is_file("$dir/backup") ? filemtime("$dir/backup") : null;
                $h = (int) ((time() - ($done ?? filemtime($dir))) / 3600);

                return $rate($h > 30, $done ? "$h hours ago" : 'None yet. The first one runs at 02:15 at night.');
            }],
        ];
    }

    public static function watch(): void
    {
        $bad = array_column(array_filter(self::checks(), fn ($c) => $c['state'] === 'bad'), null, 'code');
        $open = DB::table('platform_problems')->get()->keyBy('code');
        $new = $gone = [];
        foreach ($bad as $code => $c) {
            $text = "{$c['name']}: {$c['value']}";
            DB::table('platform_problems')->updateOrInsert(['code' => $code], ['message' => $text]);
            $last = $open[$code]->last_sent_at ?? null;
            if (! $last || CarbonImmutable::parse($last)->lt(now()->subDay())) {
                $new[$code] = $text;
            }
        }
        foreach ($open as $code => $p) {
            if (! isset($bad[$code])) {
                $gone[$code] = $p;
            }
        }
        if ($new && self::tell('Auxoraship needs attention', implode("\n", $new))) {
            DB::table('platform_problems')->whereIn('code', array_keys($new))->update(['last_sent_at' => now()]);
        }
        // Nobody needs to hear the end of a problem they never heard of.
        $told = array_filter($gone, fn ($p) => $p->last_sent_at);
        if (! $told || self::tell('Auxoraship is well again', implode("\n", array_map(fn ($p) => 'Solved: '.strtok($p->message, ':'), $told)))) {
            DB::table('platform_problems')->whereIn('code', array_keys($gone))->delete();
        }
        if (! $bad && $url = self::settings()['heartbeat_url'] ?? null) {
            self::http($url)->get($url);
        }
    }

    /** True when at least one way took the message. Without any address there is nobody to tell. */
    private static function tell(string $title, string $text): bool
    {
        return in_array(null, self::send($title, $text), true);
    }

    /** @return array<string, ?string> each way with its error, or null when it was sent */
    public static function send(string $title, string $text): array
    {
        $s = self::settings();
        $out = [];
        $text .= "\n\n".rtrim(config('auxoraship.panel_url'), '/').'/platform?tab=health';
        foreach ($s['emails'] ?? [] as $to) {
            $out[$to] = self::attempt(function () use ($to, $title, $text) {
                if (in_array(config('mail.default'), ['log', 'array'], true) && ! app()->runningUnitTests()) {
                    throw new \RuntimeException('Email is not set up on this server. Fill in the MAIL_ lines in deploy/.env.');
                }
                Mail::raw($text, fn ($m) => $m->to($to)->subject($title));
            });
        }
        if ($url = $s['webhook_url'] ?? null) {
            $out['webhook'] = self::attempt(fn () => self::http($url)->post($url, ['text' => "$title\n$text"])->throw());
        }

        return $out;
    }

    private static function attempt(\Closure $work): ?string
    {
        try {
            $work();

            return null;
        } catch (\Throwable $e) {
            // The message of an HTTP error can hold the secret address.
            return $e instanceof \RuntimeException && ! $e instanceof HttpClientException ? mb_substr($e->getMessage(), 0, 200) : 'The address did not accept the message.';
        }
    }

    private static function http(string $url)
    {
        SafeUrl::check($url);

        return Http::withOptions(['allow_redirects' => false, 'curl' => SafeUrl::curlOptions($url)])->connectTimeout(5)->timeout(10);
    }

    public static function settings(): array
    {
        $x = DB::table('platform_settings')->where('code', 'alerts')->value('sealed');

        return $x ? (array) json_decode(Vault::openForPlatform('setting|alerts', $x), true) : [];
    }

    /** An address left empty keeps the saved one; "-" removes it. */
    public static function save(array $d, string $userId): void
    {
        $old = self::settings();
        $new = ['emails' => array_values(array_unique($d['emails'] ?? []))];
        foreach (['webhook_url', 'heartbeat_url'] as $k) {
            $v = trim((string) ($d[$k] ?? ''));
            $new[$k] = $v === '' ? ($old[$k] ?? null) : ($v === '-' ? null : SafeUrl::check($v, $k));
        }
        DB::table('platform_settings')->updateOrInsert(['code' => 'alerts'], ['sealed' => Vault::sealForPlatform('setting|alerts', json_encode($new)), 'updated_by' => $userId]);
    }

    public static function rewrap(): int
    {
        return DB::table('platform_settings')->where('code', 'alerts')->update(['sealed' => Vault::sealForPlatform('setting|alerts', json_encode(self::settings()))]);
    }

    public static function present(): array
    {
        $s = self::settings();

        return ['checks' => self::checks(), 'problems' => DB::table('platform_problems')->orderBy('since')->get(['message', 'since', 'last_sent_at']), 'emails' => $s['emails'] ?? [], 'email_ready' => ! in_array(config('mail.default'), ['log', 'array'], true),
            'webhook_set' => ! empty($s['webhook_url']), 'heartbeat_set' => ! empty($s['heartbeat_url'])];
    }
}
