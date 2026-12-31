<?php

namespace Tests\Feature;

use App\Models\CodConfirmation;
use App\Models\Notification;
use App\Models\Order;
use App\Modules\Orders\CodConfirm;
use Tests\TestCase;

/** The buyer of a cash order says yes or no before the parcel leaves. */
class CodConfirmTest extends TestCase
{
    private function on(array $d = []): void
    {
        $this->company();
        $w = $this->warehouse();
        $this->sku('TEE-M', 20, $w['id']);
        $this->call_('PUT', 'settings', ['settings' => ['cod_confirm' => $d + ['mode' => 'all', 'min_minor' => 0, 'hours' => 24, 'no_answer' => 'hold']]])->assertOk();
    }

    private function token(string $id): string
    {
        return basename($this->get_("orders/$id")->assertOk()->json('cod_confirmation.url'));
    }

    public function test_the_buyer_says_yes_and_the_order_goes_on(): void
    {
        $this->on();
        $o = $this->order();
        $shown = $this->get_("orders/{$o['id']}")->assertJsonPath('status', 'on_hold')->assertJsonPath('cod_confirmation.status', 'waiting')->json();
        // Email is not connected here: the team must see that nothing went out.
        $this->assertSame(0, $shown['cod_confirmation']['sent_count']);
        $this->assertStringContainsString('not connected', $shown['cod_confirmation']['messages'][0]['error']);
        $t = $this->token($o['id']);
        $page = $this->getJson("/public/confirm/$t")->assertOk()->assertJsonPath('open', true)->assertJsonPath('city', 'Mumbai');
        $this->assertStringNotContainsString('9876543210', $page->getContent());
        $this->assertStringNotContainsString('Carter', $page->getContent());
        $this->get_("orders/{$o['id']}")->assertJsonPath('status', 'on_hold');
        $this->postJson("/public/confirm/$t", ['answer' => 'yes'])->assertOk()->assertJsonPath('status', 'confirmed')->assertJsonPath('open', false);
        $this->get_("orders/{$o['id']}")->assertJsonPath('status', 'ready')->assertJsonPath('cod_confirmation.answered_by', 'buyer');
        $this->postJson("/public/confirm/$t", ['answer' => 'no'])->assertStatus(409);
        $this->get_("orders/{$o['id']}")->assertJsonPath('status', 'ready');
    }

    public function test_the_buyer_says_no(): void
    {
        $this->on();
        $o = $this->order();
        $this->postJson('/public/confirm/'.$this->token($o['id']), ['answer' => 'no'])->assertOk()->assertJsonPath('cancelled', true);
        $this->get_("orders/{$o['id']}")->assertJsonPath('status', 'cancelled')->assertJsonPath('cod_confirmation.status', 'declined');
    }

    public function test_who_is_asked(): void
    {
        $this->on(['min_minor' => 60000]);
        $this->get_('orders/'.$this->order(self::orderData([], [], 'TEE-M', 1))['id'])->assertJsonPath('cod_confirmation', null);
        $this->get_('orders/'.$this->order(['payment_method' => 'prepaid'])['id'])->assertJsonPath('cod_confirmation', null);
        $this->get_('orders/'.$this->order()['id'])->assertJsonPath('cod_confirmation.status', 'waiting');
    }

    public function test_links_cannot_be_changed_and_tracking_links_do_not_work_here(): void
    {
        $this->on();
        $t = $this->token($this->order()['id']);
        $bad = substr($t, 0, 20).($t[20] === 'A' ? 'B' : 'A').substr($t, 21);
        $this->getJson("/public/confirm/$bad")->assertNotFound();
        $this->getJson("/public/track/$t")->assertNotFound();
    }

    public function test_no_answer_and_a_late_yes_on_the_phone(): void
    {
        $this->on();
        $o = $this->order();
        $this->travel(25)->hours();
        $this->inside(fn () => CodConfirm::watch());
        $this->get_("orders/{$o['id']}")->assertJsonPath('status', 'on_hold')->assertJsonPath('cod_confirmation.status', 'no_answer');
        $this->inside(fn () => $this->assertTrue(Notification::where('channel', 'in_app')->where('title', 'like', 'No answer for COD%')->exists()));
        $this->post_("orders/{$o['id']}/cod-confirmation", ['action' => 'yes'])->assertOk()->assertJsonPath('status', 'ready');
    }

    public function test_no_answer_can_cancel(): void
    {
        $this->on(['no_answer' => 'cancel']);
        $o = $this->order();
        $this->travel(25)->hours();
        $this->inside(fn () => CodConfirm::watch());
        $this->get_("orders/{$o['id']}")->assertJsonPath('status', 'cancelled')->assertJsonPath('cod_confirmation.status', 'no_answer');
    }

    public function test_a_release_by_hand_ends_the_question_and_a_higher_amount_asks_again(): void
    {
        $this->on();
        $a = $this->order();
        $t = $this->token($a['id']);
        $this->post_("orders/{$a['id']}/release")->assertOk();
        $this->get_("orders/{$a['id']}")->assertJsonPath('cod_confirmation.status', 'closed');
        $this->postJson("/public/confirm/$t", ['answer' => 'no'])->assertStatus(409);

        $b = $this->order();
        $this->postJson('/public/confirm/'.$this->token($b['id']), ['answer' => 'yes'])->assertOk();
        $this->inside(function () use ($b) {
            $o = Order::find($b['id']);
            $o->update(['cod_amount_minor' => $o->cod_amount_minor + 100, 'total_minor' => $o->total_minor + 100]);
            CodConfirm::changed($o);
            $this->assertSame('waiting', CodConfirmation::where('order_id', $o->id)->value('status'));
            $this->assertSame('on_hold', $o->refresh()->status);
        });
    }
}
