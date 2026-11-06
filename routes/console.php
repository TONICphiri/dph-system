<?php

use App\Services\SettingService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| Scheduled tasks. On cPanel, add one cron job that runs every minute:
| php /home/USERNAME/health-passport/artisan schedule:run >> /dev/null 2>&1
*/

Schedule::command('reminders:send')->dailyAt('07:00')->withoutOverlapping();
Schedule::call(function (): void {
    $settings = app(SettingService::class);

    if ($settings->get('backup_enabled', '1') !== '1') {
        return;
    }

    $backupTime = (string) $settings->get('backup_time', '02:00');
    if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $backupTime)) {
        $backupTime = '02:00';
    }

    if (now('Africa/Blantyre')->format('H:i') < $backupTime) {
        return;
    }

    Artisan::call('backup:run --scheduled');
})->name('scheduled-backup')->everyMinute()->timezone('Africa/Blantyre')->withoutOverlapping();
Schedule::command('patients:separate-adults')->dailyAt('01:00')->withoutOverlapping();
Schedule::command('audit:prune')->dailyAt('03:00')->withoutOverlapping();
