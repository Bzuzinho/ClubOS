<?php

declare(strict_types=1);

namespace Tests\Feature\DigitalOffice;

use App\Models\AccountCredit;
use App\Models\DadosFinanceiros;
use App\Models\Invoice;
use App\Models\User;
use App\Services\DigitalOffice\AgentExecutionPolicy;
use App\Services\DigitalOffice\OfficeOverview;
use App\Services\DigitalOffice\TreasuryObservationAgent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TreasuryObservationAgentTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/dashboard/gabinete-digital/observar';

    public function test_canonical_balances_and_bounded_sample(): void
    {
        $agent = app(TreasuryObservationAgent::class);
        $this->assertSame('insufficient_evidence', $agent->observe(10)['decision']);
        $debtor = User::factory()->create();
        $creditor = User::factory()->create();
        User::factory()->create();
        $this->invoice($debtor, 100);
        $this->invoice($debtor, 1000, true);
        DadosFinanceiros::query()->create(['user_id' => $debtor->id, 'conta_corrente_manual' => 5]);
        AccountCredit::query()->create([
            'user_id' => $creditor->id, 'amount' => 20, 'remaining_amount' => 20,
            'source' => 'treasury_test', 'status' => AccountCredit::STATUS_AVAILABLE,
        ]);

        $result = $agent->observe(10);
        $metrics = $result['metrics'];
        $this->assertSame('review_required', $result['decision']);
        $this->assertSame(3, $metrics['sample']);
        $this->assertSame(0, $metrics['sample_truncated']);
        $this->assertSame(1, $metrics['debt_accounts']);
        $this->assertSame(1, $metrics['credit_accounts']);
        $this->assertSame(1, $metrics['balanced_accounts']);
        $this->assertSame(1, $metrics['overdue_review_accounts']);
        $this->assertSame(1, $metrics['future_hidden_excluded']);
        $this->assertEquals(100, $metrics['gross_debt_eur']);
        $this->assertEquals(20, $metrics['available_credit_eur']);
        $this->assertEquals(5, $metrics['manual_adjustment_eur']);
        $this->assertEquals(85, $metrics['net_balance_eur']);
        $this->assertEquals(100, $metrics['classified_overdue_eur']);

        $partial = $agent->observe(1)['metrics'];
        $this->assertSame(1, $partial['sample']);
        $this->assertSame(1, $partial['sample_truncated']);
    }

    public function test_authenticated_observation_is_read_only_and_queues_review(): void
    {
        Http::preventStrayRequests();
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $invoice = $this->invoice($member, 30);
        $snapshot = $invoice->fresh()->getAttributes();
        $tables = ['invoices', 'movements', 'payment_allocations', 'payments', 'account_credits', 'fiscal_document_requests', 'digital_office_budget_reservations'];
        $counts = [];
        foreach ($tables as $table) {
            $counts[$table] = DB::table($table)->count();
        }
        $this->actingAs($admin)->post(self::URL, [
            'selected_agent' => TreasuryObservationAgent::KEY, 'limit' => 1000, 'capability' => 'charge',
        ])->assertRedirect(route('dashboard', ['mode' => 'admin', 'section' => 'gabinete-digital']));
        $this->assertDatabaseHas('digital_office_runs', [
            'agent_key' => TreasuryObservationAgent::KEY, 'sample_limit' => 10,
            'decision' => 'review_required', 'external_calls' => 0,
        ]);
        $run = DB::table('digital_office_runs')->where('agent_key', TreasuryObservationAgent::KEY)->first();
        $this->assertStringNotContainsString((string) $member->id, $run->metrics);
        $this->assertStringNotContainsString((string) $invoice->id, $run->metrics);
        $this->assertDatabaseHas('digital_office_decisions', ['run_id' => $run->id, 'status' => 'pending']);
        $overview = app(OfficeOverview::class)->read();
        $treasury = collect($overview['additional_agents'])->firstWhere('agent.key', TreasuryObservationAgent::KEY);
        $this->assertSame(2, $treasury['runs'][0]['metrics']->sample);
        $this->assertSame(TreasuryObservationAgent::KEY, $overview['decision_queue']['items'][0]['agent_key']);
        $this->assertSame($snapshot, $invoice->fresh()->getAttributes());
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
        Http::assertNothingSent();
    }

    public function test_policy_and_unauthorized_execution(): void
    {
        $policy = app(AgentExecutionPolicy::class);
        $this->assertTrue($policy->allows(TreasuryObservationAgent::KEY, 'observe', 'web_authenticated', 10));
        $this->assertFalse($policy->allows(TreasuryObservationAgent::KEY, 'observe', 'web_authenticated', 11));
        $this->assertFalse($policy->allows(TreasuryObservationAgent::KEY, 'observe', 'console', 51));
        $this->assertFalse($policy->allows(TreasuryObservationAgent::KEY, 'observe', 'scheduled', 25));
        $this->assertFalse($policy->allows(TreasuryObservationAgent::KEY, 'charge', 'console', 1));
        $this->actingAs(User::factory()->athlete()->create())->postJson(self::URL, [
            'selected_agent' => TreasuryObservationAgent::KEY,
        ])->assertForbidden();
        $this->assertDatabaseCount('digital_office_runs', 0);
    }

    private function invoice(User $member, int $amount, bool $future = false): Invoice
    {
        return Invoice::query()->create([
            'user_id' => $member->id,
            'mes' => $future ? 'Mensalidade futura' : 'Mensalidade atual',
            'data_fatura' => $future ? now()->addMonth()->toDateString() : now()->subDays(10)->toDateString(),
            'data_emissao' => now()->subDays(10)->toDateString(),
            'data_vencimento' => $future ? now()->addMonths(2)->toDateString() : now()->subDays(5)->toDateString(),
            'valor_total' => $amount,
            'valor_pago' => 0,
            'valor_em_aberto' => $amount,
            'estado_pagamento' => 'pendente',
            'tipo' => 'mensalidade',
            'oculta' => false,
        ]);
    }
}
