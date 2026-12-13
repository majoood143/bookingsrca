<?php

namespace App\Http\Middleware;

use App\Models\BookingSetting;
use Closure;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Illuminate\Http\Request;

/**
 * Filament's "two-factor required" check, switched on and off by General Settings → Site Status.
 * Filament attaches this middleware when routes are registered, so the setting is read per request
 * here (not at boot): it works with route:cache and before the settings table exists.
 */
class RequireAdminTwoFactor extends EnsureMultiFactorAuthenticationIsEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! filter_var(BookingSetting::get('admin_2fa_required', false), FILTER_VALIDATE_BOOL)) {
            return $next($request);
        }

        return parent::handle($request, $next);
    }
}
