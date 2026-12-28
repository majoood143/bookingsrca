<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\TicketType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomeCardPriceTest extends TestCase
{
    use RefreshDatabase;

    private function eventWithPrices(array $prices): void
    {
        $event = Event::create([
            'title' => ['en' => 'Test Event', 'ar' => 'فعالية تجريبية'],
            'description' => ['en' => 'desc', 'ar' => 'وصف'],
            'slug' => 'test-event',
            'location' => ['en' => 'Test Venue', 'ar' => 'مكان'],
            'organizer' => 'Test Org',
            'start_date' => now()->addDay()->format('Y-m-d'),
            'end_date' => now()->addMonth()->format('Y-m-d'),
            'status' => 'published',
            'max_attendees' => 100,
        ]);

        foreach ($prices as $price) {
            TicketType::create([
                'event_id' => $event->id,
                'name' => ['en' => "Type {$price}", 'ar' => "نوع {$price}"],
                'price' => $price,
                'quantity_available' => 100,
                'is_active' => true,
            ]);
        }
    }

    public function test_card_shows_the_lowest_paid_price_when_one_ticket_is_free(): void
    {
        $this->eventWithPrices([0.5, 0.3, 0]);

        $this->get('/')->assertOk()
            ->assertSee(__('home.card.from'))
            ->assertSee('0.300')
            ->assertDontSee('0.000');
    }

    public function test_card_says_free_when_every_ticket_is_free(): void
    {
        $this->eventWithPrices([0, 0]);

        $this->get('/')->assertOk()
            ->assertSee(__('home.card.free'))
            ->assertDontSee(__('home.card.from'));
    }
}
