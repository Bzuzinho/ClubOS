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

// Independent opt-in, so retention continues even if Gmail intake is paused.
if (filled(config('payment_evidence.raw_retention_days'))) {
    Schedule::command('finance:purge-raw-email-evidence --apply')
        ->dailyAt('03:25')->timezone('Europe/Lisbon')->withoutOverlapping(10);
}

// Only exact single-obligation bank receipts may issue automatically until grouped fiscal documents are supported.
if (config('fiscal.auto_exact_bank_receipt_enabled', false) && config('fiscal.operation_mode') === 'provider_api') {
    Schedule::call(fn () => app(\App\Services\Financeiro\FiscalDocumentRequestProcessingService::class)->dispatchApprovedRequests())
        ->name('finance:continue-exact-bank-fiscal')->everyFiveMinutes()->withoutOverlapping(10);
}

// Grouped issuance is independent and requires an explicitly registered idempotent adapter.
if (config('fiscal.auto_grouped_receipt_enabled', false) && config('fiscal.operation_mode') === 'provider_api') {
    Schedule::call(fn () => app(\App\Services\Financeiro\FiscalGroupedReceiptContinuation::class)->dispatch())
        ->name('finance:continue-grouped-fiscal')->everyFiveMinutes()->withoutOverlapping(10);
}

// Fetch already issued originals independently of the issuing scheduler.
if (config('fiscal.auto_archive_enabled', false) && config('fiscal.operation_mode') === 'provider_api') {
    Schedule::call(fn () => app(\App\Services\Financeiro\FiscalReceiptArchiveContinuation::class)->dispatch())
        ->name('finance:archive-issued-fiscal')->everyFiveMinutes()->withoutOverlapping(10);
    Schedule::call(fn () => app(\App\Services\Financeiro\FiscalGroupedReceiptContinuation::class)->dispatchArchive())
        ->name('finance:archive-grouped-fiscal')->everyFiveMinutes()->withoutOverlapping(10);
}

// Independent opt-in: archive completion alone does not authorise real email.
if (config('fiscal.auto_receipt_delivery_enabled', false) && config('fiscal.operation_mode') === 'provider_api') {
    Schedule::call(fn () => app(\App\Services\Financeiro\FiscalReceiptDeliveryService::class)->dispatch())
        ->name('finance:deliver-archived-receipts')->everyFiveMinutes()->withoutOverlapping(10);
}
