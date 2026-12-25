<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\Login;
use App\Filament\Widgets\BalanceDueBookingsWidget;
use App\Filament\Widgets\BookingOverviewWidget;
use App\Filament\Widgets\LowStockAlertsWidget;
use App\Filament\Widgets\PosOverviewWidget;
use App\Filament\Widgets\RecentBookingsWidget;
use App\Filament\Widgets\RevenueChartWidget;
use App\Filament\Widgets\TicketStockWidget;
use App\Filament\Widgets\TodayEntriesWidget;
use App\Filament\Widgets\TodayServiceEntriesWidget;
use App\Filament\Widgets\TotalBalanceDueWidget;
use App\Filament\Widgets\UpcomingEventsWidget;
use App\Http\Middleware\EnsureAppIsInstalled;
use App\Http\Middleware\RequireAdminTwoFactor;
use App\Models\BookingSetting;
use Backstage\FilamentMails\Facades\FilamentMails;
use Backstage\FilamentMails\FilamentMailsPlugin;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Croustibat\FilamentJobsMonitor\FilamentJobsMonitorPlugin;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Joaopaulolndev\FilamentEditProfile\FilamentEditProfilePlugin;
use MarcoGermani87\FilamentCaptcha\FilamentCaptcha;
use RickDBCN\FilamentEmail\FilamentEmail;
use Rupadana\ApiService\ApiServicePlugin;
use ShuvroRoy\FilamentSpatieLaravelBackup\FilamentSpatieLaravelBackupPlugin;
use ShuvroRoy\FilamentSpatieLaravelHealth\FilamentSpatieLaravelHealthPlugin;
use Swis\Filament\Backgrounds\FilamentBackgroundsPlugin;
use WallaceMartinss\FilamentEvolution\FilamentEvolutionPlugin;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Reads the control panel theme color from settings. Falls back to the
     * default green when the table isn't migrated yet (e.g. fresh install).
     */
    protected function panelPrimaryColor(): string|array
    {
        try {
            $color = BookingSetting::get('panel_primary_color');

            return $color ? Color::generateV3Palette($color) : Color::Green;
        } catch (\Throwable $e) {
            return Color::Green;
        }
    }

    /**
     * Reads the favicon from settings. Falls back to the default
     * favicon when the table isn't migrated yet (e.g. fresh install).
     */
    protected function panelFavicon(): ?string
    {
        try {
            $favicon = BookingSetting::get('favicon');

            return $favicon ? asset('storage/'.$favicon) : asset('favicon.ico');
        } catch (\Throwable $e) {
            return asset('favicon.ico');
        }
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->profile()
            // Two-factor sign-in, set up per user on the profile page. Whether it is required is the
            // Site Status setting, checked per request by RequireAdminTwoFactor (always registered).
            ->multiFactorAuthentication(
                [AppAuthentication::make()->recoverable(), EmailAuthentication::make()],
                isRequired: true,
            )
            ->multiFactorAuthenticationRequiredMiddlewareName(RequireAdminTwoFactor::class)
            ->passwordReset()
            ->font('Almarai', url: asset('fonts/almarai/almarai.css'), provider: LocalFontProvider::class)
            ->viteTheme('resources/css/filament/admin/theme.css')
            // Tiny Alpine helper for the AR zone "Compile targets" modal; MindAR itself loads only when run.
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => app(Vite::class)('resources/js/ar/compiler.js'))
            ->brandLogo(fn () => view('filament.admin.logo'))
            ->brandLogoHeight('5rem')
            ->favicon(fn () => $this->panelFavicon())
            ->databaseNotifications()
            // ->routes(fn() => FilamentMails::routes())
            ->colors([
                'primary' => $this->panelPrimaryColor(),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                // Widgets\AccountWidget::class,
                // Widgets\FilamentInfoWidget::class,
                BookingOverviewWidget::class,
                TodayEntriesWidget::class,
                TodayServiceEntriesWidget::class,
                TotalBalanceDueWidget::class,
                LowStockAlertsWidget::class,
                RevenueChartWidget::class,
                TicketStockWidget::class,
                UpcomingEventsWidget::class,
                RecentBookingsWidget::class,
                BalanceDueBookingsWidget::class,
                PosOverviewWidget::class,

            ])
            ->middleware([
                EnsureAppIsInstalled::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->plugins([
                FilamentCaptcha::make(),
                FilamentShieldPlugin::make(),
                FilamentSpatieLaravelHealthPlugin::make()
                    ->authorize(fn () => auth()->user()?->can('View:HealthCheckResults') ?? false),
                // FilamentMailsPlugin::make(),
                FilamentEmail::make(),
                FilamentSpatieLaravelBackupPlugin::make()
                    ->authorize(fn () => auth()->user()?->can('View:Backups') ?? false),
                FilamentBackgroundsPlugin::make()
                    ->showAttribution(false),
                FilamentEditProfilePlugin::make()
                    ->setIcon('heroicon-o-user')
                    ->shouldShowMultiFactorAuthentication()
                    ->shouldShowAvatarForm(
                        value: true,
                        directory: 'avatars', // image will be stored in 'storage/app/public/avatars
                        rules: 'mimes:jpeg,png|max:1024' // only accept jpeg and png files with a maximum size of 1MB
                    ),
                FilamentJobsMonitorPlugin::make()
                    ->navigationIcon('heroicon-o-queue-list')
                    ->navigationGroup('System')
                    ->navigationSort(99)
                    ->navigationCountBadge()
                    ->enablePruning()
                    ->pruningRetention(7),
                ApiServicePlugin::make(),
                // WhatsApp through Evolution API: instances (QR connect), sent messages, webhook log.
                // One-time codes and winner messages use it via App\Services\WhatsApp\WhatsAppNotifier.
                FilamentEvolutionPlugin::make()
                    ->whatsappInstanceResource()
                    ->viewMessageHistory()
                    ->viewWebhookLogs(),

            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
