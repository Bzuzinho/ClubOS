<?php

declare(strict_types=1);

use App\Services\DigitalOffice\AiBudgetLedger;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! app()->environment('testing') || DB::connection()->getDriverName() !== 'pgsql'
    || ! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    exit(2);
}

config([
    'digital_office.budget_reservations_enabled' => true,
    'digital_office.monthly_limit_micros' => 10_000_000,
]);

echo json_encode(['reserved' => app(AiBudgetLedger::class)->reserve($argv[1], 6_000_000)], JSON_THROW_ON_ERROR);
