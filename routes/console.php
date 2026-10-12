<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Scheduled tasks
|--------------------------------------------------------------------------
|
| Production needs a single cron entry running `php artisan schedule:run`
| every minute; see the deployment checklist in the README.
|
*/

// The activity log is kept for a year (config/activitylog.php).
Schedule::command('activitylog:clean')->dailyAt('02:30')->onOneServer();

Schedule::command('media:prune-unattached')->dailyAt('03:00')->onOneServer();

Schedule::command('accounts:prune-unverified')->dailyAt('03:15')->onOneServer();

// A visitor's cart lives only in their browser's token; one left behind is
// closed rather than kept usable for ever.
Schedule::command('carts:abandon-idle')->dailyAt('03:20')->onOneServer();

// Spent and expired one-time codes are useless after a day.
Schedule::command('model:prune', ['--model' => [App\Models\OtpCode::class]])->dailyAt('03:30')->onOneServer();

Schedule::command('inventory:low-stock-digest')->dailyAt('08:00')->onOneServer();

// An online order that was never paid for holds stock nobody is buying.
Schedule::command('orders:expire-unpaid')->everyFiveMinutes()->onOneServer()->withoutOverlapping();

// The gateway never says when a refund has actually gone through, so it is
// asked.
Schedule::command('payments:poll-refunds')->hourly()->onOneServer()->withoutOverlapping();

// Parcels whose courier webhook never arrived. Steadfast caches its status
// answers for a minute, so asking more often than this tells us nothing new.
Schedule::command('shipments:sync')->everyTwoHours()->onOneServer()->withoutOverlapping();

// Report files hold every sale the shop has made; they do not linger.
Schedule::command('reports:prune-exports')->dailyAt('04:00')->onOneServer();
