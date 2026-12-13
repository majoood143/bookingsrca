<?php

namespace App\Providers;

use App\Models\BookingSetting;
use App\Policies\ActivityPolicy;
use App\Policies\EmailPolicy;
use App\Policies\QueueMonitorPolicy;
use App\Policies\TagPolicy;
use App\Policies\WhatsappInstancePolicy;
use App\Policies\WhatsappMessagePolicy;
use App\Policies\WhatsappWebhookPolicy;
use App\Support\DatabaseTranslationLoader;
use BezhanSalleh\LanguageSwitch\LanguageSwitch;
use Croustibat\FilamentJobsMonitor\Models\QueueMonitor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Livewire\Livewire;
use RickDBCN\FilamentEmail\Models\Email;
use Spatie\Activitylog\Models\Activity;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\DebugModeCheck;
use Spatie\Health\Checks\Checks\EnvironmentCheck;
use Spatie\Health\Checks\Checks\OptimizedAppCheck;
use Spatie\Health\Checks\Checks\PingCheck;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;
use Spatie\Tags\Tag;
use WallaceMartinss\FilamentEvolution\Models\WhatsappInstance;
use WallaceMartinss\FilamentEvolution\Models\WhatsappMessage;
use WallaceMartinss\FilamentEvolution\Models\WhatsappWebhook;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Admin-saved translations override the lang files for every __() call.
        $this->app->extend('translation.loader', fn ($loader) => new DatabaseTranslationLoader($loader));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Applied wherever a validation rule references Password::default() —
        // the Filament user form and the users API create/update requests.
        Password::defaults(function () {
            return Password::min(10)->mixedCase()->numbers()->uncompromised();
        });

        Gate::policy(Email::class, EmailPolicy::class);
        Gate::policy(QueueMonitor::class, QueueMonitorPolicy::class);
        // Vendor model: not auto-discovered, and without a policy Filament lets every panel user in (CmsTagResource).
        Gate::policy(Tag::class, TagPolicy::class);
        Gate::policy(Activity::class, ActivityPolicy::class);

        // Same for the WhatsApp plugin's models (Evolution API instances, messages, webhooks).
        Gate::policy(WhatsappInstance::class, WhatsappInstancePolicy::class);
        Gate::policy(WhatsappMessage::class, WhatsappMessagePolicy::class);
        Gate::policy(WhatsappWebhook::class, WhatsappWebhookPolicy::class);

        // Games: a crowd at a venue shares one IP (Wi-Fi, carrier NAT), so limits are per browser
        // session with only a high ceiling per IP. One-time codes also have per-phone limits.
        RateLimiter::for('games-code', fn (Request $request) => [
            Limit::perMinute(6)->by('session:'.$request->session()->getId()),
            Limit::perMinute(120)->by('ip:'.$request->ip()),
        ]);
        RateLimiter::for('games-api', fn (Request $request) => [
            Limit::perMinute(90)->by('session:'.$request->session()->getId()),
            Limit::perMinute(1500)->by('ip:'.$request->ip()),
        ]);

        // shuvroroy/filament-spatie-laravel-backup checks this ability to show
        // the "Create Backup" button; tie it to the same permission that already
        // gates access to the Backups page.
        Gate::define('create-backup', fn ($user) => $user->can('View:Backups'));

        // dedoc/scramble only auto-allows /docs/api when APP_ENV=local; since this
        // app runs with APP_ENV=production even in dev, restrict docs to any
        // authenticated panel user (there is no public-facing auth guard/user).
        Gate::define('viewApiDocs', fn ($user) => (bool) $user);

        // Force HTTPS if you are on production SSL
        // if (config('app.env') === 'production' || str_contains(config('app.url'), 'https://')) {
        //     URL::forceScheme('https');
        // }

        // Force Laravel to generate asset/action URLs with the /events prefix.
        // This is not gated by APP_ENV because the app is always served from the
        // /events subdirectory via an Apache Alias, regardless of environment.
        URL::forceRootUrl(config('app.url'));

        // Apply the configurable timezone from booking settings, falling back
        // to config/app.php when the settings table isn't migrated yet.
        try {
            $timezone = BookingSetting::get('timezone');

            if ($timezone) {
                config(['app.timezone' => $timezone]);
                date_default_timezone_set($timezone);
            }
        } catch (\Throwable $e) {
            // Settings table not ready yet (e.g. during initial migration).
        }

        // Direct Livewire to send its network polling/submits through the alias
        Livewire::setUpdateRoute(function ($handle) {
            // return Route::post('/events/livewire/update', $handle);
            return Route::post('/events/livewire/update', $handle)->middleware('web');
        });

        // Livewire's own package provider boots after this one and unconditionally
        // re-registers its default (non-aliased) script route, silently overwriting
        // this override if set here directly. Registering it once every provider has
        // booted guarantees this one is the one Livewire actually keeps.
        $this->app->booted(function () {
            Livewire::setScriptRoute(function ($handle) {
                $filename = config('app.debug') ? 'livewire.js' : 'livewire.min.js';

                return Route::get("/events/livewire/{$filename}", $handle);
            });
        });

        //
        Health::checks([
            OptimizedAppCheck::new(),
            DebugModeCheck::new(),
            EnvironmentCheck::new(),
            UsedDiskSpaceCheck::new(),
            PingCheck::new()->url('https://www.google.com'),
            QueueCheck::new(),
            DatabaseCheck::new(),
        ]);

        // Add RTL support for Arabic
        if (app()->getLocale() === 'ar') {
            view()->share('direction', 'rtl');
        }
        // } else {
        //     view()->share('direction', 'ltr');
        // }

        LanguageSwitch::configureUsing(function (LanguageSwitch $switch) {
            $switch
                ->locales(['ar', 'en']) // also accepts a closure
                ->visible(insidePanels: true, outsidePanels: true);
        });
    }
}
