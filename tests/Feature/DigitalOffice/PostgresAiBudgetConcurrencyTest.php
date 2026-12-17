<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class PostgresAiBudgetConcurrencyTest extends TestCase
{
    public function test_independent_connections_cannot_overreserve_the_monthly_budget(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Requires a dedicated PostgreSQL database.');
        }

        $this->assertTrue(app()->environment('testing'));
        $this->assertStringEndsWith('_test', (string) DB::connection()->getDatabaseName());
        $table = 'digital_office_budget_reservations';
        $this->assertSame(0, DB::table($table)->count());
        $ids = [(string) Str::uuid(), (string) Str::uuid()];
        $environment = collect([
            'APP_ENV', 'APP_KEY', 'CACHE_STORE', 'SESSION_DRIVER', 'QUEUE_CONNECTION', 'MAIL_MAILER',
            'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
        ])->mapWithKeys(fn (string $key): array => [$key => (string) getenv($key)])->all();
        $processes = array_map(fn (string $id): Process => new Process([
            PHP_BINARY, base_path('tests/Support/run_digital_office_budget_reservation.php'), $id,
        ], base_path(), $environment, null, 20), $ids);

        try {
            // Hold the real guard while both independent processes start.
            DB::transaction(function () use ($processes): void {
                DB::table('digital_office_budget_guard')->where('id', 1)->lockForUpdate()->first();
                foreach ($processes as $process) {
                    $process->start();
                }
                usleep(300_000);
            });
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR)['reserved'];
            }

            $this->assertSame(1, count(array_filter($results)));
            $this->assertSame(1, DB::table($table)->whereIn('id', $ids)->count());
            $this->assertSame(6_000_000, (int) DB::table($table)->whereIn('id', $ids)->sum('reserved_micros'));
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
            DB::table($table)->whereIn('id', $ids)->delete();
        }
    }
}
