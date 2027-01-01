<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings\GeneralSettings;
use App\Models\BookingSetting;
use App\Models\MessageLog;
use App\Models\User;
use App\Services\Messaging\CustomerMessenger;
use App\Services\Messaging\MessageResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SmsAgentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        BookingSetting::set('whatsapp_enabled', 'false');
        BookingSetting::set('otp_sms_fallback_enabled', 'true');
        BookingSetting::set('sms_driver', 'phone_agent');
        BookingSetting::set('sms_phone_url', 'http://192.168.1.50:8080/');
        BookingSetting::set('sms_agent_token', 'secret-token');
        BookingSetting::clearCache();
    }

    private function send(string $text = 'Hello', bool $sensitive = false): MessageResult
    {
        return app(CustomerMessenger::class)->send('91234567', $text, 'test', $sensitive);
    }

    private function next(string $token = 'secret-token'): TestResponse
    {
        return $this->withToken($token)->getJson('/sms-agent/messages/next');
    }

    private function ack(int $id, array $data): TestResponse
    {
        return $this->withToken('secret-token')->postJson("/sms-agent/messages/{$id}/ack", $data);
    }

    public function test_a_message_waits_is_fetched_once_and_is_sent_when_the_laptop_says_so(): void
    {
        $result = $this->send();
        $log = MessageLog::sole();
        $this->assertTrue($result->ok);
        $this->assertSame($log->id, $result->queuedLogId);
        $this->assertSame('queued', $log->status);

        $this->next()->assertOk()->assertExactJson([
            'id' => $log->id, 'phone_url' => 'http://192.168.1.50:8080', 'to' => '+96891234567', 'message' => 'Hello',
        ]);
        $this->next()->assertNoContent();

        $this->ack($log->id, ['status' => 'sent', 'reference' => 'msg-1'])->assertOk();
        $log->refresh();
        $this->assertSame(['sent', 'msg-1', null], [$log->status, $log->provider_reference, $log->queued_text]);

        // A repeated or late answer changes nothing.
        $this->ack($log->id, ['status' => 'failed'])->assertOk();
        $this->assertSame('sent', $log->fresh()->status);
    }

    public function test_only_the_right_token_gets_in(): void
    {
        $this->send();
        $this->next('wrong')->assertUnauthorized();
        $this->withToken('wrong')->postJson('/sms-agent/messages/1/ack', ['status' => 'sent'])->assertUnauthorized();

        BookingSetting::set('sms_agent_token', '');
        $this->next('')->assertUnauthorized();
        $this->assertSame('queued', MessageLog::sole()->status);
    }

    public function test_an_unreached_phone_puts_the_message_back_and_a_new_address_is_used(): void
    {
        $this->send();
        $id = $this->next()->json('id');
        $this->ack($id, ['status' => 'retry', 'error' => 'no route'])->assertOk();

        BookingSetting::set('sms_phone_url', 'http://192.168.1.77:8080');
        $this->next()->assertOk()->assertJson(['id' => $id, 'phone_url' => 'http://192.168.1.77:8080']);
    }

    public function test_a_one_time_code_needs_the_laptop_and_is_encrypted_first_in_line_and_dropped_when_late(): void
    {
        $this->assertFalse($this->send('1234', sensitive: true)->ok);

        $this->next()->assertNoContent(); // the laptop is there now
        $this->send('Ticket');
        $this->assertTrue($this->send('1234', sensitive: true)->ok);
        $log = MessageLog::latest('id')->first();
        $this->assertNull($log->message);
        $this->assertStringNotContainsString('1234', DB::table('message_logs')->where('id', $log->id)->value('queued_text'));
        $this->next()->assertOk()->assertJson(['message' => '1234']);

        $this->send('5678', sensitive: true);
        $this->travel(6)->minutes();
        $this->next()->assertOk()->assertJson(['message' => 'Ticket']);
        MessageLog::settleStale();
        $late = MessageLog::latest('id')->first();
        $this->assertSame(['expired', null], [$late->status, $late->queued_text]);
    }

    public function test_a_message_the_laptop_never_reported_on_is_unknown_and_not_sent_again(): void
    {
        $this->send();
        $id = $this->next()->json('id');
        $this->travel(3)->minutes();
        MessageLog::settleStale();

        $this->assertSame('unknown', MessageLog::sole()->status);
        $this->next()->assertNoContent();

        $this->ack($id, ['status' => 'sent'])->assertOk();
        $this->assertSame('sent', MessageLog::sole()->status);
    }

    public function test_the_settings_page_creates_the_token_and_can_replace_it(): void
    {
        BookingSetting::set('sms_agent_token', '');
        $role = Role::findOrCreate('super_admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('View:GeneralSettings', 'web'));
        $this->actingAs(User::factory()->create(['is_active' => true])->assignRole($role));

        $page = Livewire::test(GeneralSettings::class)->assertSee(__('general_settings.fields.sms_agent_token'));
        $token = BookingSetting::get('sms_agent_token');
        $this->assertSame(40, strlen($token));

        $page->set('data.sms_agent_token', 'tampered')->call('save')->assertHasNoErrors();
        $this->assertSame($token, BookingSetting::get('sms_agent_token'));

        $page->callFormComponentAction('sms_agent_token', 'regenerateSmsAgentToken');
        $this->assertNotSame($token, BookingSetting::get('sms_agent_token'));
        $this->assertSame(40, strlen(BookingSetting::get('sms_agent_token')));
    }
}
