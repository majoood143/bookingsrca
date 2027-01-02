<?php

namespace Tests\Feature;

use App\Filament\Pages\AccessPointSale;
use App\Filament\Pages\Settings\PrinterSettings;
use App\Models\Booking;
use App\Models\BookingSetting;
use App\Services\Printing\ThermalPrintService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\MakesAccessPointSales;
use Tests\TestCase;

// What admins choose for printed tickets in Printer Settings.
class PrintedTicketSettingsTest extends TestCase
{
    use MakesAccessPointSales, RefreshDatabase;

    private Booking $booking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpSale();
        Storage::fake('public');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->staff('Admin', 'View:AccessPointSale', 'View:PrinterSettings'));

        Livewire::test(AccessPointSale::class)->call('changeQuantity', $this->adult->id, 1)->call('confirm');
        $this->booking = Booking::sole();
        $this->booking->attendees[0]->update(['first_name' => 'Salim', 'phone' => '+96891234567', 'email' => 'salim@example.com']);
    }

    private function html(): string
    {
        return app(ThermalPrintService::class)->attendeeTicketsHtml($this->booking, $this->booking->attendees);
    }

    public function test_defaults(): void
    {
        BookingSetting::set('site_name_en', 'Visit Musandam');
        $html = $this->html();

        foreach (['Salim', '96891234567', '<div>Visit Musandam</div>', 'lang="en"'] as $present) {
            $this->assertStringContainsString($present, $html);
        }
        $this->assertStringNotContainsString('15.000', $html);
    }

    public function test_an_admin_changes_the_printed_ticket(): void
    {
        Livewire::test(PrinterSettings::class)
            ->assertFormSet(['ticket_show_name' => true, 'ticket_show_contact' => true, 'ticket_show_price' => false])
            ->fillForm([
                'ticket_language' => 'ar',
                'ticket_show_name' => false,
                'ticket_show_contact' => false,
                'ticket_show_price' => true,
                'ticket_footer_ar' => 'لا يمكن <b>الاسترداد</b>',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $html = $this->html();
        foreach (['Salim', '96891234567', 'salim@example.com', '<b>الاسترداد'] as $absent) {
            $this->assertStringNotContainsString($absent, $html);
        }
        foreach (['15.000', 'dir="rtl"', 'لا يمكن &lt;b&gt;'] as $present) {
            $this->assertStringContainsString($present, $html);
        }
        $this->assertSame('en', app()->getLocale());

        Livewire::test(PrinterSettings::class)->assertFormSet(['ticket_language' => 'ar', 'ticket_show_name' => false, 'ticket_show_price' => true]);
    }

    public function test_the_ticket_logo_falls_back_to_the_site_logo(): void
    {
        Storage::disk('public')->put('branding/site.svg', '<svg>site</svg>');
        Storage::disk('public')->put('branding/ticket.svg', '<svg>ticket</svg>');

        BookingSetting::set('site_logo', 'branding/site.svg');
        $this->assertStringContainsString('data:image/svg+xml;base64,'.base64_encode('<svg>site</svg>'), $this->html());

        BookingSetting::set('printer.ticket_logo', 'branding/ticket.svg');
        $this->assertStringContainsString(base64_encode('<svg>ticket</svg>'), $this->html());

        Storage::disk('public')->delete('branding/ticket.svg');
        $this->assertStringContainsString(base64_encode('<svg>site</svg>'), $this->html());
    }

    public function test_narrow_paper_prints_only_the_qr(): void
    {
        $barcode = $this->booking->attendees[0]->getBarcodeBase64();
        $this->assertStringContainsString($barcode, $this->html());

        BookingSetting::set('printer.paper_width_dots', '384');
        $this->assertStringNotContainsString($barcode, $this->html());
        $this->assertStringContainsString(__('event_booking.ticket.present_qr'), $this->html());
    }

    public function test_a_sample_ticket_prints_without_saving_anything(): void
    {
        Livewire::test(PrinterSettings::class)->callAction('print_sample')
            ->assertDispatched('print-tickets', fn (string $event, array $params) => str_contains($params['documents'][0], 'TKT-SAMPLE0000'));

        $this->assertSame(1, Booking::count());
    }
}
