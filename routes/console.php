<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote')->hourly();

Schedule::command('communication:dispatch-due')
    ->everyMinute()
    ->withoutOverlapping(5);

if (config('clubos.automations.release_invoice_communications_schedule', false)) {
    Schedule::command('comunicacao:libertar-alertas-faturas')->dailyAt('00:05');
}

if (config('clubos.automations.monthly_fee_scheduler', false)) {
    Schedule::command('finance:generate-monthly-fees')->dailyAt('00:10')->withoutOverlapping();
    Schedule::command('finance:activate-due-monthly-fees')->dailyAt('00:20')->withoutOverlapping();
}

if (config('clubos.automations.reconciliation_observation', false)) {
    Schedule::command('financeiro:observar-conciliacao')->dailyAt('06:15')->withoutOverlapping(10);
}

// The command checks its database opt-in and emergency stop at execution time.
Schedule::command('agents:observe-scheduled')
    ->dailyAt(\App\Services\DigitalOffice\ObservationSchedule::TIME)
    ->timezone(\App\Services\DigitalOffice\ObservationSchedule::TIMEZONE)
    ->withoutOverlapping(10);

if (config('payment_evidence.gmail_enabled', false)) {
    Schedule::command('finance:receive-payment-evidence')->everyFiveMinutes()->withoutOverlapping(30);
}
