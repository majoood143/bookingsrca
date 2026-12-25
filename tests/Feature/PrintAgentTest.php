<?php

namespace Tests\Feature;

use App\Models\AccessPoint;
use App\Models\BookingSetting;
use App\Models\PrintJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

// The on-site print agents: each access point's agent gets its own jobs, the global one the rest.
class PrintAgentTest extends TestCase
{
    use RefreshDatabase;

    private AccessPoint $gate1;

    private AccessPoint $gate2;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        BookingSetting::clearCache();
        BookingSetting::set('printer.agent_token', 'global-token');
        $this->gate1 = $this->gate('Gate 1');
        $this->gate2 = $this->gate('Gate 2');
    }

    private function gate(string $name): AccessPoint
    {
        return AccessPoint::create(['name' => ['en' => $name, 'ar' => $name], 'has_printer' => true]);
    }

    private function job(?AccessPoint $gate, array $attributes = []): PrintJob
    {
        Storage::disk('local')->put($path = 'print-jobs/'.uniqid().'.bin', 'bytes');

        return PrintJob::create($attributes + ['access_point_id' => $gate?->id, 'type' => 'attendee_tickets', 'status' => 'pending', 'payload_path' => $path]);
    }

    private function poll(?string $token): TestResponse
    {
        return $this->withToken((string) $token)->getJson(route('print-agent.next'));
    }

    public function test_a_gate_agent_gets_only_its_own_jobs(): void
    {
        $this->job(null);
        $this->job($this->gate2);
        $mine = $this->job($this->gate1);

        $this->poll($this->gate1->print_token)->assertOk()->assertJson(['id' => $mine->id, 'payload_base64' => base64_encode('bytes')]);
        $this->poll($this->gate1->print_token)->assertNoContent();
    }

    public function test_the_global_agent_gets_only_unassigned_jobs(): void
    {
        $this->job($this->gate1);
        $office = $this->job(null);

        $this->poll('global-token')->assertOk()->assertJson(['id' => $office->id]);
        $this->poll('global-token')->assertNoContent();
    }

    public function test_expired_claims_stay_with_their_gate(): void
    {
        $stuck = $this->job($this->gate2, ['status' => 'claimed', 'claimed_at' => now()->subMinutes(3)]);

        $this->poll($this->gate1->print_token)->assertNoContent();
        $this->poll('global-token')->assertNoContent();
        $this->poll($this->gate2->print_token)->assertOk()->assertJson(['id' => $stuck->id]);
    }

    public function test_a_gate_cannot_acknowledge_another_gates_job(): void
    {
        $job = $this->job($this->gate2, ['status' => 'claimed', 'claimed_at' => now()]);
        $ack = fn (string $token) => $this->withToken($token)->postJson(route('print-agent.ack', $job), ['status' => 'printed']);

        $ack($this->gate1->print_token)->assertNotFound();
        $ack('global-token')->assertNotFound();
        $this->assertSame('claimed', $job->fresh()->status);

        $ack($this->gate2->print_token)->assertOk();
        $this->assertSame('printed', $job->fresh()->status);
    }

    #[DataProvider('badTokens')]
    public function test_wrong_blank_or_inactive_token_is_refused(string $token): void
    {
        $this->gate1->update(['is_active' => false]);

        $this->poll($token === 'inactive' ? $this->gate1->print_token : $token)->assertUnauthorized();
    }

    public static function badTokens(): array
    {
        return ['wrong' => ['nope'], 'blank' => [''], 'inactive' => ['inactive']];
    }

    public function test_only_the_global_agent_updates_the_office_printer_status(): void
    {
        $this->poll($this->gate1->print_token);
        $this->assertNull(BookingSetting::get('printer.agent_last_seen_at'));

        $this->poll('global-token');
        $this->assertNotNull(BookingSetting::get('printer.agent_last_seen_at'));
    }
}
