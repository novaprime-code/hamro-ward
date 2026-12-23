<?php

declare(strict_types=1);

use App\Modules\Accounts\Jobs\EraseDeletedAccounts;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Central indexes (docs/12 §4.3). The outbox drain is also queued by every
| import; the minute-by-minute run is the safety net for anything else that
| writes holdings. The hourly rebuild catches changes no outbox announces —
| a person published centrally, a ward published after onboarding.
*/
Schedule::command('hw:outbox:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('hw:index:rebuild')->hourly()->withoutOverlapping();

/*
| Leaving the platform (docs/12 §15). The drain carries each deletion into the
| municipalities that hold the citizen's reports; it is queued by the request
| itself, and this is the safety net for a municipality that was down then.
|
| The purge runs daily rather than every minute because it waits seven days to
| begin with, and it refuses to delete an account any municipality has not
| finished with — so a late run costs a day and a wrong one would be
| irreversible.
*/
Schedule::job(new EraseDeletedAccounts)->everyFiveMinutes()->withoutOverlapping();
Schedule::command('hw:accounts:purge')->dailyAt('03:17')->withoutOverlapping();

/*
| The 90 days of docs/12 §15 — the other half of the same sentence as the
| account purge above, and a sweep over every municipality rather than a
| person's own ledger. Daily, just after the account purge: an account erased
| this morning has already had its links nulled by its own drain, so this
| finds only the reports whose reporters asked for nothing.
*/
Schedule::command('hw:accounts:purge-reporter-links')->dailyAt('03:47')->withoutOverlapping();
