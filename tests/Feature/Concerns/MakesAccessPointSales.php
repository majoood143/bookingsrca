<?php

namespace Tests\Feature\Concerns;

use App\Models\AccessPoint;
use App\Models\Event;
use App\Models\ExtraService;
use App\Models\TicketType;
use App\Models\TimeSlot;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;

// It is 09:00; "Fort Night" sells Adult 15.000 and Guide 4.000 at 10:00 today (10 places), at Gate 1.
trait MakesAccessPointSales
{
    protected Event $event;

    protected TimeSlot $slot;

    protected TicketType $adult;

    protected ExtraService $guide;

    protected AccessPoint $gate;

    protected function setUpSale(): void
    {
        Mail::fake();
        Queue::fake();
        app()->setLocale('en');
        $this->travelTo(today()->setTime(9, 0));

        $this->event = $this->makeSaleEvent('Fort Night');
        $this->slot = $this->makeSlot($this->event);
        $this->adult = $this->makeTicketType($this->event, 'Adult', 15);
        $this->guide = $this->makeService($this->event, 4);
        $this->gate = AccessPoint::create(['name' => ['en' => 'Gate 1', 'ar' => 'البوابة 1']]);
    }

    protected function makeSaleEvent(string $title, array $attributes = []): Event
    {
        return Event::create($attributes + [
            'title' => ['en' => $title, 'ar' => $title],
            'description' => ['en' => 'd', 'ar' => 'و'],
            'slug' => 'event-'.uniqid(),
            'location' => ['en' => 'Venue', 'ar' => 'مكان'],
            'organizer' => 'Org',
            'start_date' => today()->format('Y-m-d'),
            'end_date' => today()->addMonth()->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
        ]);
    }

    protected function makeSlot(Event $event, array $attributes = []): TimeSlot
    {
        return TimeSlot::create($attributes + [
            'event_id' => $event->id,
            'date' => today()->format('Y-m-d'),
            'start_time' => '10:00',
            'end_time' => '11:00',
            'max_attendees' => 10,
            'is_active' => true,
        ]);
    }

    protected function makeTicketType(Event $event, string $name, float $price): TicketType
    {
        return TicketType::create([
            'event_id' => $event->id,
            'name' => ['en' => $name, 'ar' => $name],
            'description' => ['en' => '', 'ar' => ''],
            'price' => $price,
            'quantity_available' => 100,
            'is_active' => true,
        ]);
    }

    protected function makeService(Event $event, float $price): ExtraService
    {
        return ExtraService::create([
            'event_id' => $event->id,
            'name' => ['en' => 'Guide', 'ar' => 'مرشد'],
            'description' => ['en' => '', 'ar' => ''],
            'price' => $price,
            'quantity_available' => 50,
            'is_active' => true,
        ]);
    }

    protected function staff(string $name, string ...$permissions): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true]);
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }
}
