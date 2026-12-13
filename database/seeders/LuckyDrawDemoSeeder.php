<?php

namespace Database\Seeders;

use App\Models\Event;
use App\Models\LuckyDraw;
use App\Models\TicketType;
use App\Models\TimeSlot;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Demo data for the lucky draw: a "Lucky Draw Demo" event today with visitors (Arabic and English
// names), most of them checked in, plus a draw with five prizes. Raw inserts like
// LargeBookingAttendeeSeeder, so no ticket PDFs are queued.
// Visitors are added once per day; running again resets the draw (winners cleared).
//
// Run with: php artisan db:seed --class=LuckyDrawDemoSeeder
class LuckyDrawDemoSeeder extends Seeder
{
    private const FIRST = ['أحمد', 'مريم', 'خالد', 'فاطمة', 'سالم', 'نور', 'يوسف', 'عائشة', 'Amal', 'Omar', 'Sara', 'Khalid', 'Maryam', 'Saif', 'Huda', 'Yousef', 'Laila', 'Hamad', 'Aisha', 'Faisal'];

    private const LAST = ['البلوشي', 'الحارثي', 'الكندي', 'الرواحي', 'Al Busaidi', 'Al Harthy', 'Al Lawati', 'Al Hinai', 'Al Zadjali', 'Al Shukaili', 'Al Balushi', 'Al Rawahi'];

    // Subclasses set these to seed another day and event (see NovemberLuckyDrawSeeder). Null date = today.
    protected ?string $date = null;

    protected string $slug = 'lucky-draw-demo';

    protected array $title = ['en' => 'Lucky Draw Demo', 'ar' => 'تجربة السحب'];

    public function run(): void
    {
        $today = $this->date ?? now()->format('Y-m-d');

        $event = Event::firstOrCreate(['slug' => $this->slug], [
            'title' => $this->title,
            'description' => ['en' => 'Seeded event for trying the lucky draw.', 'ar' => 'فعالية تجريبية للسحب.'],
            'location' => ['en' => 'Main hall', 'ar' => 'القاعة الرئيسية'],
            'organizer' => ['en' => 'Demo', 'ar' => 'تجربة'],
            'start_date' => now()->parse($today)->subMonth(),
            'end_date' => now()->parse($today)->addMonth(),
            'is_recurring' => false,
            'status' => 'draft',
            'max_attendees' => 1000,
        ]);

        $slot = TimeSlot::firstOrCreate(
            ['event_id' => $event->id, 'date' => $today, 'start_time' => '09:00', 'end_time' => '23:00'],
            ['max_attendees' => 1000, 'current_bookings' => 0, 'is_active' => true],
        );

        $ticketType = TicketType::firstOrCreate(['event_id' => $event->id, 'name->en' => 'Entry'], [
            'name' => ['en' => 'Entry', 'ar' => 'دخول'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => 2.00,
            'quantity_available' => 1000,
            'is_active' => true,
        ]);

        if (! DB::table('bookings')->where('event_id', $event->id)->whereDate('event_date', $today)->exists()) {
            $this->seedVisitors($event->id, $slot->id, $ticketType->id, $today);
        }

        LuckyDraw::where('event_id', $event->id)->whereDate('draw_date', $today)->each(function (LuckyDraw $draw) {
            $draw->winners()->delete();
            $draw->delete();
        });

        $draw = LuckyDraw::create([
            'title' => 'Friday night draw',
            'event_id' => $event->id,
            'draw_date' => $today,
            'prizes' => ['iPad Air', 'Smart watch', 'Family dinner voucher', 'Coffee voucher', 'Coffee voucher'],
        ]);

        $this->command?->info('Entries in the draw: '.$draw->entries()->count());
        $this->command?->info('TV screen: '.$draw->screenUrl());
        $this->command?->info('Control:   '.url('/admin/lucky-draws/'.$draw->id.'/run'));
    }

    // 45 bookings of 1-3 visitors: ~85% checked in, every 9th booking cancelled (checked in anyway,
    // to show cancelled bookings stay out), every 7th visitor without a phone.
    private function seedVisitors(int $eventId, int $slotId, int $ticketTypeId, string $today): void
    {
        $now = now();
        $run = strtoupper(Str::random(4));
        $n = 0;

        for ($b = 1; $b <= 45; $b++) {
            $status = $b % 9 === 0 ? 'cancelled' : 'confirmed';
            $size = random_int(1, 3);

            $bookingId = DB::table('bookings')->insertGetId([
                'booking_reference' => "LD-{$run}-{$b}",
                'event_id' => $eventId,
                'time_slot_id' => $slotId,
                'ticket_type_id' => $ticketTypeId,
                'event_date' => $today,
                'quantity' => $size,
                'ticket_price' => 2.00 * $size,
                'services_price' => 0,
                'total_price' => 2.00 * $size,
                'source' => 'admin',
                'locale' => 'en',
                'status' => $status,
                'payment_method' => 'cash',
                'payment_status' => $status === 'confirmed' ? 'paid' : 'pending',
                'confirmed_at' => $status === 'confirmed' ? $now : null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            for ($a = 0; $a < $size; $a++) {
                $n++;
                $checkedIn = random_int(1, 100) <= 85;

                DB::table('booking_attendees')->insert([
                    'booking_id' => $bookingId,
                    'ticket_type_id' => $ticketTypeId,
                    'ticket_price' => 2.00,
                    'ticket_number' => "TKT-LD{$run}{$n}",
                    'first_name' => self::FIRST[array_rand(self::FIRST)],
                    'last_name' => self::LAST[array_rand(self::LAST)],
                    'email' => "visitor{$n}@example.com",
                    'phone' => $n % 7 === 0 ? null : (random_int(0, 1) ? '9' : '7').random_int(1000000, 9999999),
                    'checked_in' => $checkedIn,
                    'checked_in_at' => $checkedIn ? $now->copy()->subMinutes(random_int(5, 240)) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
