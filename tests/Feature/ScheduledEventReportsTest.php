<?php

namespace Tests\Feature;

use App\Jobs\SendEventInsightsReport;
use App\Models\Event;
use App\Models\EventReportSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

// AUDIT #31: a scheduler run that misses the exact minute must not skip the week.
class ScheduledEventReportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_is_sent_once_even_when_the_exact_minute_was_missed(): void
    {
        Queue::fake();
        $this->travelTo(now()->startOfWeek()->setTime(9, 0)); // Monday 09:00
        $event = Event::create([
            'title' => ['en' => 'Event', 'ar' => 'فعالية'], 'description' => ['en' => 'd', 'ar' => 'و'],
            'slug' => 'report-event', 'location' => ['en' => 'V', 'ar' => 'م'], 'organizer' => 'Org',
            'start_date' => now()->format('Y-m-d'), 'end_date' => now()->addMonth()->format('Y-m-d'),
            'status' => 'published', 'max_attendees' => 10,
        ]);
        EventReportSubscription::create([
            'event_id' => $event->id, 'recipients' => ['ops@example.com'], 'is_enabled' => true,
            'send_day' => now()->dayOfWeek, 'send_time' => '08:00:00',
        ]);

        $this->artisan('event-reports:send-scheduled')->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('event-reports:send-scheduled')->assertSuccessful();

        Queue::assertPushed(SendEventInsightsReport::class, 1);
    }
}
