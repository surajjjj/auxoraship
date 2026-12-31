<?php

namespace Tests\Feature;

use App\Modules\Platform\Monitor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Server problems reach the administrator once, not every five minutes. */
class MonitorTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company();
        $this->dir = sys_get_temp_dir().'/state-'.getmypid();
        @mkdir($this->dir);
        touch("$this->dir/backup");
        config(['auxoraship.state_path' => $this->dir, 'auxoraship.allow_private_urls' => true]);
        Http::fake();
    }

    protected function tearDown(): void
    {
        @unlink("$this->dir/backup");
        @rmdir($this->dir);
        DB::table('platform_problems')->delete();
        DB::table('platform_settings')->delete();
        parent::tearDown();
    }

    private function state(string $code): string
    {
        return array_column(Monitor::checks(), 'state', 'code')[$code];
    }

    public function test_an_old_backup_is_a_problem(): void
    {
        $this->assertSame('ok', $this->state('backup'));
        touch("$this->dir/backup", time() - 40 * 3600);
        clearstatcache();
        $this->assertSame('bad', $this->state('backup'));
        config(['auxoraship.state_path' => null]);
        $this->assertSame('unknown', $this->state('backup'));
    }

    public function test_a_problem_is_told_once_then_daily_and_then_solved(): void
    {
        Monitor::save(['emails' => [], 'webhook_url' => 'https://chat.example.com/secret'], $this->user->id);
        touch("$this->dir/backup", time() - 40 * 3600);
        clearstatcache();
        $said = fn (string $part) => Http::recorded(fn ($r) => str_contains($r['text'] ?? '', $part))->count();
        Monitor::watch();
        Monitor::watch();
        $this->assertSame(1, $said('Last backup: 40 hours ago'));
        $this->travel(25)->hours();
        Monitor::watch();
        $this->assertSame(2, $said('needs attention'));
        touch("$this->dir/backup");
        clearstatcache();
        Monitor::watch();
        $this->assertSame(1, $said('Solved: Last backup'));
        $this->assertFalse(DB::table('platform_problems')->where('code', 'backup')->exists());
    }

    public function test_only_staff_with_two_step_sign_in_can_change_it_and_addresses_stay_hidden(): void
    {
        $this->getJson('/panel/platform/health')->assertStatus(403);
        Monitor::save(['emails' => ['a@example.com'], 'webhook_url' => 'https://chat.example.com/secret'], $this->user->id);
        $staff = clone $this->user;
        $staff->is_platform_admin = true;
        $this->actingAs($staff)->putJson('/panel/platform/alerts', ['emails' => []])->assertStatus(403)->assertJsonPath('code', 'mfa_required');
        $r = $this->actingAs($staff)->getJson('/panel/platform/health')->assertOk()->assertJsonPath('webhook_set', true);
        $this->assertStringNotContainsString('secret', $r->getContent());
        Monitor::save(['emails' => [], 'webhook_url' => ''], $this->user->id);
        $this->assertSame('https://chat.example.com/secret', Monitor::settings()['webhook_url']);
        Monitor::save(['webhook_url' => '-'], $this->user->id);
        $this->assertNull(Monitor::settings()['webhook_url']);
    }
}
