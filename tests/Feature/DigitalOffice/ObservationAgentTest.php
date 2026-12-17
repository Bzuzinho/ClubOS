<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\BankStatement;
use App\Services\DigitalOffice\FinanceObservationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ObservationAgentTest extends TestCase
{
    use RefreshDatabase;

    public function test_finance_observation_persists_only_metrics_and_does_not_change_business_data(): void
    {
        Http::preventStrayRequests();
        $bank = BankStatement::query()->create([
            'data_movimento' => '2026-09-10',
            'descricao' => 'PRIVATE_TEST_DESCRIPTION',
            'referencia' => 'PRIVATE_TEST_REFERENCE',
            'valor' => 20,
            'saldo' => 20,
            'conciliado' => true,
            'valor_conciliado' => 20,
            'valor_por_conciliar' => 0,
            'conciliacao_status' => 'reconciled',
        ]);
        $before = $bank->fresh()->getAttributes();
        $tables = ['payments', 'payment_allocations', 'movements', 'fiscal_document_requests', 'stock_movements'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        $exit = Artisan::call('agents:observe', ['agent' => FinanceObservationAgent::KEY, '--limit' => 1]);
        $output = Artisan::output();
        $this->assertSame(0, $exit);
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('insufficient_evidence', $report['decision']);
        $this->assertSame(1, $report['metrics']['sample']);
        $this->assertSame(0, $report['external_calls']);
        $this->assertStringNotContainsString('PRIVATE_TEST', $output);
        $this->assertStringNotContainsString($bank->id, $output);
        $this->assertDatabaseCount('digital_office_runs', 1);
        $this->assertSame($before, $bank->fresh()->getAttributes());
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Http::assertNothingSent();

        $this->assertSame(0, Artisan::call('agents:history', ['--limit' => 1]));
        $history = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($report['id'], $history[0]['id']);
        $this->assertSame($report['metrics'], $history[0]['metrics']);
    }

    public function test_unregistered_agent_and_out_of_range_limit_cannot_create_runs(): void
    {
        $this->assertNotSame(0, Artisan::call('agents:observe', ['agent' => 'unknown']));
        $this->assertNotSame(0, Artisan::call('agents:observe', [
            'agent' => FinanceObservationAgent::KEY, '--limit' => 1001,
        ]));
        $this->assertDatabaseCount('digital_office_runs', 0);
    }

    public function test_observation_respects_existing_finance_lock(): void
    {
        $lock = Cache::lock('financeiro:observar-conciliacao', 300);
        $this->assertTrue($lock->get());
        try {
            $this->assertNotSame(0, Artisan::call('agents:observe', ['agent' => FinanceObservationAgent::KEY]));
            $this->assertDatabaseCount('digital_office_runs', 0);
        } finally {
            $lock->release();
        }
    }
}
