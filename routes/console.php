<?php

use App\Console\Commands\CancelExpiredBookings;
use App\Console\Commands\ExpireGameAttempts;
use App\Console\Commands\PublishScheduledCmsContent;
use App\Console\Commands\RecoverLatePayments;
use App\Console\Commands\SendRentalReminders;
use App\Console\Commands\SendScheduledEventReports;
use App\Console\Commands\SyncRentalSlots;
use App\Models\MessageLog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command(SyncRentalSlots::class)->dailyAt('00:10')->withoutOverlapping();

Schedule::command(SendRentalReminders::class)->everyFiveMinutes()->withoutOverlapping();

Schedule::command(CancelExpiredBookings::class)->everyFiveMinutes()->withoutOverlapping();

Schedule::command(RecoverLatePayments::class)->everyFiveMinutes()->withoutOverlapping();

Schedule::command(SendScheduledEventReports::class)->everyMinute();

Schedule::command(PublishScheduledCmsContent::class)->everyFiveMinutes();

Schedule::command(ExpireGameAttempts::class)->everyTenMinutes();

Schedule::call(fn () => MessageLog::settleStale())->everyMinute();

// WhatsApp (Evolution API plugin): drop old webhook events and message history
// (config/filament-evolution.php → cleanup; customer messages are also in message_logs).
Schedule::command('evolution:cleanup')->dailyAt('03:30');

Artisan::command('project:refresh', function () {
    $runIfAvailable = function (string $command) {
        if (array_key_exists($command, Artisan::all())) {
            Artisan::call($command);
        }
    };

    $this->info('Cleaning everything...');
    Artisan::call('config:clear');
    Artisan::call('cache:clear');
    Artisan::call('view:clear');
    Artisan::call('route:clear');
    $runIfAvailable('filament:clear-cached-components');
    $runIfAvailable('icons:clear');

    $this->info('Rebuilding cache for production...');
    Artisan::call('config:cache');
    Artisan::call('route:cache');
    Artisan::call('view:cache');
    $runIfAvailable('filament:cache-components');

    $this->info('Project successfully refreshed!');
})->purpose('Clear and rebuild all Laravel and Filament caches');
