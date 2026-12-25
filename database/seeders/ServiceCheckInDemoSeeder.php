<?php

namespace Database\Seeders;

use App\Models\Booking;
use App\Models\BookingAttendee;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\ServiceEntry;
use App\Models\TicketType;
use App\Models\TimeSlot;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

// Demo data for Service Check-In: a draft "Circus Demo" event with one fixed ticket per outcome,
// plus visitors already let in, so the report has numbers. No emails, messages or ticket PDFs.
// Running again moves the demo to today and clears its service entries.
//
// Run with: php artisan db:seed --class=ServiceCheckInDemoSeeder
class ServiceCheckInDemoSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $event = Event::updateOrCreate(['slug' => 'circus-demo'], [
                'title' => ['en' => 'Circus Demo', 'ar' => 'تجربة السيرك'],
                'description' => ['en' => 'Seeded event for trying service check-in.', 'ar' => 'فعالية تجريبية لتسجيل دخول الخدمات.'],
                'location' => ['en' => 'Main hall', 'ar' => 'القاعة الرئيسية'],
                'organizer' => ['en' => 'Demo', 'ar' => 'تجربة'],
                'start_date' => today()->subMonth(),
                'end_date' => today()->addMonth(),
                'is_recurring' => false,
                'status' => 'draft',
                'max_attendees' => 1000,
            ]);
            $type = TicketType::firstOrCreate(['event_id' => $event->id, 'name->en' => 'Entry'], [
                'name' => ['en' => 'Entry', 'ar' => 'دخول'], 'description' => ['en' => '', 'ar' => ''],
                'price' => 2, 'quantity_available' => 1000, 'is_active' => true,
            ]);
            $circus = $this->service($event, 'Circus', 'السيرك', true);
            $rides = $this->service($event, 'Rides', 'الألعاب', true);
            $lunch = $this->service($event, 'Lunch', 'الغداء', false);

            ServiceEntry::whereIn('extra_service_id', [$circus->id, $rides->id, $lunch->id])->delete();

            $this->booking($event, $type, 'FAMILY', 4, [$circus->id => 2]);
            $this->booking($event, $type, 'BOTH', 1, [$circus->id => 1, $rides->id => 1]);
            $this->booking($event, $type, 'NONE', 1, [$lunch->id => 1]);
            $this->booking($event, $type, 'TOMORROW', 1, [$circus->id => 1], date: today()->addDay()->format('Y-m-d'));
            $this->booking($event, $type, 'CANCELLED', 1, [$circus->id => 1], status: Booking::STATUS_CANCELLED);

            // Visitors already let in: every circus unit used, rides used by half of them.
            foreach (range(1, 8) as $n) {
                $attendees = $this->booking($event, $type, "PAST{$n}", 2, [$circus->id => 2, $rides->id => 1]);
                foreach ($attendees as $attendee) {
                    $circus->entries()->create(['booking_attendee_id' => $attendee->id, 'entered_at' => now()->subMinutes($n * 20)]);
                }
                if ($n % 2 === 0) {
                    $rides->entries()->create(['booking_attendee_id' => $attendees[0]->id, 'entered_at' => now()->subMinutes($n * 15)]);
                }
            }

            $this->command?->info('Scan at: '.url('/admin/service-check-in?service='.$circus->id));
            $this->command?->info('Report:  '.url('/admin/service-entries-report'));
        });
    }

    private function service(Event $event, string $en, string $ar, bool $controlled): ExtraService
    {
        return ExtraService::updateOrCreate(['event_id' => $event->id, 'name->en' => $en], [
            'name' => ['en' => $en, 'ar' => $ar], 'description' => ['en' => '', 'ar' => ''],
            'price' => 3, 'is_active' => true, 'requires_checkin' => $controlled,
        ]);
    }

    /**
     * @param  array<int, int>  $services  [service id => units]
     * @return list<BookingAttendee>
     */
    private function booking(Event $event, TicketType $type, string $key, int $tickets, array $services, ?string $date = null, string $status = Booking::STATUS_CONFIRMED): array
    {
        $date ??= today()->format('Y-m-d');
        $slot = TimeSlot::firstOrCreate(
            ['event_id' => $event->id, 'date' => $date, 'start_time' => '09:00', 'end_time' => '23:00'],
            ['max_attendees' => 1000, 'current_bookings' => 0, 'is_active' => true],
        );
        $extras = 3 * array_sum($services);
        $values = [
            'event_id' => $event->id, 'time_slot_id' => $slot->id, 'ticket_type_id' => $type->id, 'event_date' => $date,
            'quantity' => $tickets, 'ticket_price' => 2 * $tickets, 'services_price' => $extras, 'total_price' => 2 * $tickets + $extras,
            'source' => 'admin', 'locale' => 'en', 'status' => $status, 'payment_method' => 'cash', 'payment_status' => 'paid', 'updated_at' => now(),
        ];
        // Raw booking writes and no attendee events, so nothing is sent or queued.
        DB::table('bookings')->updateOrInsert(['booking_reference' => "DEMO-{$key}"], $values);
        $booking = Booking::where('booking_reference', "DEMO-{$key}")->firstOrFail();
        $booking->extraServices()->sync(array_map(fn ($units) => ['quantity' => $units, 'price' => 3], $services));

        return BookingAttendee::withoutEvents(fn () => array_map(fn ($n) => BookingAttendee::firstOrCreate(
            ['ticket_number' => "TKT-DEMO-{$key}-{$n}"],
            [
                'booking_id' => $booking->id, 'ticket_type_id' => $type->id, 'ticket_price' => 2,
                'first_name' => ucfirst(strtolower($key)), 'last_name' => "Guest {$n}", 'email' => 'visitor@example.com',
            ],
        ), range(1, $tickets)));
    }
}
