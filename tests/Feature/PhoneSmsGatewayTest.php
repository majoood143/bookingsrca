<?php

namespace Tests\Feature;

use App\Filament\Pages\Settings\GeneralSettings;
use App\Models\BookingSetting;
use App\Models\MessageLog;
use App\Models\User;
use App\Services\Messaging\CustomerMessenger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PhoneSmsGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        BookingSetting::set('whatsapp_enabled', 'false');
        BookingSetting::set('otp_sms_fallback_enabled', 'true');
        BookingSetting::set('sms_driver', 'phone');
        BookingSetting::set('sms_phone_url', 'http://192.168.1.50:8080/');
        BookingSetting::clearCache();
    }

    private function send(): bool
    {
        return app(CustomerMessenger::class)->send('91234567', 'Hello', 'test')->ok;
    }

    public function test_it_posts_the_message_to_the_phone(): void
    {
        Http::fake(['*' => Http::response(['id' => 'msg-1', 'status' => 'sent', 'error' => null])]);

        $this->assertTrue($this->send());

        Http::assertSent(fn ($request) => $request->url() === 'http://192.168.1.50:8080/send-sms'
            && $request->data() === ['to' => '+96891234567', 'message' => 'Hello']);
        $this->assertSame('msg-1', MessageLog::sole()->provider_reference);
    }

    public function test_a_refusal_from_the_phone_is_a_failure(): void
    {
        Http::fake(['*' => Http::response(['id' => 'msg-1', 'status' => 'failed', 'error' => 'No signal'])]);

        $this->assertFalse($this->send());
        $this->assertStringContainsString('No signal', MessageLog::sole()->error);
    }

    public function test_an_ok_answer_without_a_failure_counts_as_sent_but_a_web_page_does_not(): void
    {
        Http::fakeSequence()->push(['success' => true])->push('OK')->push('<html>Router</html>')->push(['status' => 'failed', 'error' => null]);

        $this->assertSame([true, true, false, false], [$this->send(), $this->send(), $this->send(), $this->send()]);
    }

    public function test_an_unreachable_phone_is_a_failure_and_does_not_throw(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->assertFalse($this->send());
        $this->assertStringContainsString('Could not reach the phone', MessageLog::sole()->error);
    }

    public function test_the_address_can_be_changed_and_survives_switching_gateway(): void
    {
        $role = Role::findOrCreate('super_admin', 'web');
        $role->givePermissionTo(Permission::findOrCreate('View:GeneralSettings', 'web'));
        $this->actingAs(User::factory()->create(['is_active' => true])->assignRole($role));

        Livewire::test(GeneralSettings::class)
            ->set('data.sms_phone_url', '')
            ->call('save')
            ->assertHasErrors('data.sms_phone_url')
            ->set('data.sms_phone_url', 'http://192.168.1.77:8080')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('http://192.168.1.77:8080', BookingSetting::get('sms_phone_url'));

        Livewire::test(GeneralSettings::class)
            ->set('data.sms_driver', 'tamimah')
            ->set('data.sms_tamimah_username', 'club')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('tamimah', BookingSetting::get('sms_driver'));
        $this->assertSame('http://192.168.1.77:8080', BookingSetting::get('sms_phone_url'));

        Livewire::test(GeneralSettings::class)
            ->set('data.sms_driver', 'phone')
            ->call('save')
            ->assertHasNoErrors();
        $this->assertSame('club', BookingSetting::get('sms_tamimah_username'));
    }
}
