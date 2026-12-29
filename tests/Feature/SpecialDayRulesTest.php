<?php

namespace Tests\Feature;

use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Filament\Resources\PromoCodeResource\Pages\EditPromoCode;
use App\Livewire\EventBooking;
use App\Livewire\Kiosk\KioskBooking;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Models\Event;
use App\Models\Kiosk;
use App\Models\PromoCode;
use App\Models\TicketType;
use App\Models\User;
use App\Services\PromoCodeService;
use App\Services\StaffBookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

// What an admin can switch on for special days: who may be booked, promo codes by day, and
// tickets that need another ticket. All off by default.
class SpecialDayRulesTest extends TestCase
{
    use RefreshDatabase;

    private Event $event;

    private TicketType $ticket;

    private string $today;

    private string $tomorrow;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        BookingSetting::clearCache();
        BookingSetting::set('enabled_gateways', json_encode(['cash']));
        // The form normally asks for neither: a day's rule has to bring its own fields.
        BookingSetting::set('show_gender', '0');
        BookingSetting::set('show_date_of_birth', '0');
        app()->setLocale('en');
        session(['locale' => 'en']);
        $this->travelTo(now()->setTime(15, 0));
        $this->today = today()->format('Y-m-d');
        $this->tomorrow = today()->addDay()->format('Y-m-d');

        $this->event = Event::create([
            'title' => ['en' => 'Expo', 'ar' => 'معرض'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'expo',
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => ['en' => 'Org', 'ar' => 'منظم'],
            'start_date' => $this->today,
            'end_date' => today()->addDays(3)->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 1000,
            'dates_only' => true,
            'daily_capacity' => 50,
        ]);
        $this->ticket = $this->type('Adult pass');
    }

    private function type(string $name, array $attributes = []): TicketType
    {
        return TicketType::create($attributes + [
            'event_id' => $this->event->id, 'name' => ['en' => $name, 'ar' => $name], 'description' => ['en' => '', 'ar' => ''],
            'price' => 10, 'quantity_available' => 100, 'is_active' => true,
        ]);
    }

    private function tomorrowIs(array $day): void
    {
        $this->event->update(['special_days' => [$day + ['type' => 'females', 'dates' => [$this->tomorrow]]]]);
    }

    private function book(array $person, ?string $date = null): Testable
    {
        $page = Livewire::test(EventBooking::class, ['event' => $this->event->fresh()])
            ->call('selectDate', $date ?? $this->tomorrow, true)
            ->call('incrementQuantity', $this->ticket->id)
            ->call('nextStep');
        foreach ($person + ['first_name' => 'Sam', 'last_name' => 'Ali', 'email' => 's@example.com', 'phone' => '91234567', 'identity_number' => '1'] as $field => $value) {
            $page->set("attendees.0.{$field}", $value);
        }

        return $page->set('agreedToTerms', true)->call('submitBooking');
    }

    private function bornYearsAgo(int $years): string
    {
        return today()->subYears($years)->subMonth()->format('Y-m-d');
    }

    public function test_a_day_without_rules_only_informs(): void
    {
        $this->tomorrowIs([]);
        $this->book([])->assertHasNoErrors();
        $this->assertSame(1, Booking::count());
    }

    public function test_a_females_day_refuses_men_and_asks_for_gender(): void
    {
        $this->tomorrowIs(['gender' => 'female']);

        $this->book([])->assertHasErrors('attendees.0.gender');
        $this->book(['gender' => 'male'])->assertHasErrors('attendees.0.gender')->assertSee('Only females can be booked for this day.');
        $this->assertSame(0, Booking::count());

        $this->book(['gender' => 'female'])->assertHasNoErrors();
        $this->assertSame('female', Booking::sole()->attendees->sole()->gender);

        // Other days are not affected, and don't ask.
        $this->book([], $this->today)->assertHasNoErrors();
        $this->assertSame(2, Booking::count());
    }

    public function test_young_boys_may_come_when_the_admin_allows_it(): void
    {
        $this->tomorrowIs(['gender' => 'female', 'gender_free_under' => 10]);

        // No date of birth, or too old. A woman is not asked for hers.
        $this->book(['gender' => 'male'])->assertHasErrors('attendees.0.gender')->assertSee('Boys under 10 may also come');
        $this->book(['gender' => 'male', 'date_of_birth' => today()->addDay()->subYears(10)->format('Y-m-d')])->assertHasErrors('attendees.0.gender');
        $this->book(['gender' => 'male', 'date_of_birth' => today()->addDays(2)->subYears(10)->format('Y-m-d')])->assertHasNoErrors();
        $this->book(['gender' => 'female'])->assertHasNoErrors();
        $this->assertSame(2, Booking::count());
    }

    public function test_age_limits_are_checked_by_date_of_birth(): void
    {
        $this->tomorrowIs(['type' => 'kids', 'min_age' => 4, 'max_age' => 12]);

        foreach ([null, $this->bornYearsAgo(3), $this->bornYearsAgo(13)] as $born) {
            $this->book(['date_of_birth' => $born])->assertHasErrors('attendees.0.date_of_birth');
        }
        $this->assertSame(0, Booking::count());

        $this->book(['date_of_birth' => $this->bornYearsAgo(4)])->assertHasNoErrors();
        $this->book(['date_of_birth' => $this->bornYearsAgo(12)])->assertHasNoErrors();
        $this->assertSame(2, Booking::count());
    }

    public function test_kiosk_follows_the_rule(): void
    {
        $this->event->update(['special_days' => [['type' => 'females', 'dates' => [$this->today], 'gender' => 'female']]]);
        $kiosk = Kiosk::create([
            'name' => 'K', 'code' => 'k', 'event_id' => $this->event->id, 'is_active' => true,
            'idle_timeout_seconds' => 90, 'enabled_payment_methods' => ['pay_at_counter'], 'reader_connected' => true,
        ]);

        Livewire::test(KioskBooking::class, ['kiosk' => $kiosk])
            ->assertSet('requireGender', true)
            ->call('incrementQuantity', $this->ticket->id)
            ->call('nextStep')
            ->set('attendees.0.gender', 'male')
            ->call('confirmAttendee', 0)
            ->assertHasErrors('attendees.0.gender');
    }

    public function test_staff_are_refused_only_by_details_they_entered(): void
    {
        $this->tomorrowIs(['gender' => 'female']);
        $sell = fn (array $person, string $date) => app(StaffBookingService::class)->create([
            'event_id' => $this->event->id,
            'time_slot_id' => $this->event->timeSlots()->where('date', $date)->value('id'),
            'event_date' => $date,
        ], [$person + ['ticket_type_id' => $this->ticket->id, 'first_name' => 'Sam', 'last_name' => 'Ali']]);
        $slot = $this->event->timeSlots()->where('date', $this->tomorrow)->value('id');

        $sell([], $this->tomorrow);
        $sell(['gender' => 'female'], $this->today)->reschedule($slot);

        foreach ([
            fn () => $sell(['gender' => 'male'], $this->tomorrow),
            fn () => $sell(['gender' => 'male'], $this->today)->reschedule($slot),
        ] as $refused) {
            try {
                $refused();
                $this->fail('Admitted a man to a females day.');
            } catch (\Exception $e) {
                $this->assertStringContainsString('Only females', $e->getMessage());
            }
        }
    }

    public function test_promo_code_works_only_on_its_days(): void
    {
        $this->tomorrowIs([]);
        $promo = PromoCode::create([
            'code' => 'HALF', 'name' => 'Half', 'discount_type' => 'percentage', 'discount_value' => 50,
            'is_active' => true, 'day_types' => ['normal'],
        ]);
        $service = app(PromoCodeService::class);
        $this->assertTrue($service->validate('HALF', $this->event->id, 10, null, $this->today)['valid']);
        $this->assertFalse($service->validate('HALF', $this->event->id, 10, null, $this->tomorrow)['valid']);

        // Applied on a normal day, then the customer changes to the special day.
        Livewire::test(EventBooking::class, ['event' => $this->event->fresh()])
            ->call('selectDate', $this->today)
            ->call('incrementQuantity', $this->ticket->id)
            ->set('promoCode', 'HALF')->call('applyPromoCode')
            ->assertSet('discountAmount', 5.0)
            ->set('step', 1)
            ->call('selectDate', $this->tomorrow, true)
            ->assertSet('discountAmount', 0.0)->assertSet('promoApplied', false)
            ->assertSet('promoMessage', __('promo.code_other_day'));

        $promo->update(['day_types' => null]);
        $this->assertTrue($service->validate('HALF', $this->event->id, 10, null, $this->tomorrow)['valid']);
    }

    public function test_a_ticket_that_needs_another_can_be_sold_alone_on_days_without_it(): void
    {
        $this->tomorrowIs(['type' => 'kids']);
        $this->ticket->update(['day_types' => ['normal']]);
        $child = $this->type('Child pass');
        $child->dependsOnMany()->attach($this->ticket->id);

        $next = fn (string $date) => Livewire::test(EventBooking::class, ['event' => $this->event->fresh()])
            ->call('selectDate', $date, true)
            ->call('incrementQuantity', $child->id)
            ->call('nextStep');

        $next($this->tomorrow)->assertHasErrors('ticketQuantities');
        $child->update(['dependency_optional_by_day' => true]);
        $next($this->tomorrow)->assertHasNoErrors()->assertSet('step', 5);
        // The adult ticket is on sale today, so it is still required.
        $next($this->today)->assertHasErrors('ticketQuantities');
    }

    public function test_admin_sets_the_rules_and_a_codes_days(): void
    {
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create(['is_active' => true]));
        $this->tomorrowIs([]);

        $form = Livewire::test(EditEvent::class, ['record' => $this->event->getRouteKey()]);
        $row = 'data.special_days.'.array_key_first($form->get('data.special_days'));
        $form->set("{$row}.gender", 'female')->set("{$row}.gender_free_under", 10)
            ->set("{$row}.min_age", 20)->set("{$row}.max_age", 5)
            ->call('save')->assertHasErrors("{$row}.max_age");
        $form->set("{$row}.min_age", null)->set("{$row}.max_age", null)
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['gender' => 'female', 'gender_free_under' => 10], $this->event->fresh()->admissionRules($this->tomorrow));

        $promo = PromoCode::create(['code' => 'ALL', 'name' => 'All', 'discount_type' => 'fixed', 'discount_value' => 1, 'is_active' => true]);
        Livewire::test(EditPromoCode::class, ['record' => $promo->getRouteKey()])
            ->set('data.day_types', ['females'])->call('save')->assertHasNoFormErrors();
        $this->assertSame(['females'], $promo->fresh()->day_types);
    }
}
