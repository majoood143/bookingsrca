<?php

namespace App\Http\Middleware;

use App\Models\BookingSetting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows the maintenance page on the public site when it is switched on in General Settings.
 */
class EnsureSiteIsOpen
{
    // Staff screens, devices, payment returns and webhooks must keep working during maintenance.
    protected const ALWAYS_OPEN = [
        'admin', 'admin/*', 'livewire/*', 'events/livewire/*', 'filament/*', 'install', 'up', 'lang/*',
        'booking/payment/*', 'booking/success/*', 'shop/payment/*', 'shop/order/*',
        'kiosk/*', 'print-agent/*', 'sms-agent/*', 'draw/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! BookingSetting::isSiteInMaintenance()
            || $request->is(...self::ALWAYS_OPEN)
            || $request->hasHeader('X-Livewire')
            || $request->user()) {
            return $next($request);
        }

        return response()->view('errors.503', [
            'maintenanceMessage' => BookingSetting::localized('site_maintenance_message'),
        ], 503)->header('Retry-After', '600');
    }
}
