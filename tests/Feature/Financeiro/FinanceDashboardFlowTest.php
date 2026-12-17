<?php

namespace Tests\Feature\Financeiro;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\CostCenter;
use App\Models\FiscalDocumentRequest;
use App\Models\FinancialEntry;
use App\Models\Invoice;
use App\Models\Movement;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Financeiro\FinanceDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class FinanceDashboardFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-07-20 12:00:00'));

        $this->seed(\Database\Seeders\DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_historical_receipts_are_cash_once_but_not_new_operational_movements(): void
    {
        $ids = [];
        foreach ([25, 50, 60, 90, 35, 30] as $amount) {
            $ids[] = FinancialEntry::create([
                'data' => '2026-09-11', 'tipo' => 'receita', 'categoria' => 'Histórico',
                'descricao' => 'Parcela anterior', 'valor' => $amount, 'valor_pago' => $amount,
                'valor_em_aberto' => 0, 'estado' => 'pago', 'data_pagamento' => '2026-09-11',
                'origem_tipo' => 'opening_2526', 'origem_id' => (string) \Illuminate\Support\Str::uuid(),
            ])->id;
        }
        $facts = app(\App\Services\Financeiro\FinancialReportingFactService::class)
            ->paidFacts(Carbon::parse('2026-09-01'), Carbon::parse('2026-09-30'))
            ->whereIn('source_id', $ids);
        $this->assertCount(6, $facts);
        $this->assertSame(290.0, (float) $facts->sum('amount'));
        Cache::flush();
        $admin = User::where('email', 'admin@test.com')->firstOrFail();
        $response = $this->inertiaGetAs($admin, route('financeiro.index', ['fresh' => 1]))->assertOk();
        $this->assertIsArray($response->json('props.movimentosFinanceiros'));
        $this->assertCount(0, collect($response->json('props.movimentosFinanceiros'))->whereIn('financial_entry_id', $ids));
    }

    public function test_dashboard_ignores_hidden_and_future_monthly_invoices(): void
    {
        $costCenter = CostCenter::query()->firstOrFail();
        $user = User::factory()->create([
            'nome_completo' => 'Atleta Dashboard',
            'email' => 'dashboard-athlete@example.com',
            'nif' => '123123123',
        ]);

        Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->subDays(20)->toDateString(),
            'data_emissao' => now()->subDays(20)->toDateString(),
            'data_vencimento' => now()->subDays(10)->toDateString(),
            'valor_total' => 45.00,
            'valor_pago' => 0,
            'valor_em_aberto' => 45.00,
            'estado_pagamento' => 'vencido',
            'tipo' => 'mensalidade',
            'oculta' => false,
            'mes' => now()->format('Y-m'),
        ]);

        Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->addMonth()->toDateString(),
            'data_emissao' => now()->addMonth()->toDateString(),
            'data_vencimento' => now()->addMonth()->toDateString(),
            'valor_total' => 55.00,
            'valor_pago' => 0,
            'valor_em_aberto' => 55.00,
            'estado_pagamento' => 'pendente',
            'tipo' => 'mensalidade',
            'oculta' => true,
            'mes' => now()->addMonth()->format('Y-m'),
        ]);

        $summary = app(FinanceDashboardService::class)->build();

        $this->assertSame(45.0, $summary['mensalidades_vencidas']);
    }

    public function test_dashboard_sums_paid_monthly_fees_and_paid_revenue_movements(): void
    {
        $costCenter = CostCenter::query()->firstOrFail();
        $user = User::factory()->create([
            'nome_completo' => 'Atleta Dashboard Receita',
            'email' => 'dashboard-receita@example.com',
            'nif' => '456456456',
        ]);

        Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->subDays(5)->toDateString(),
            'data_emissao' => now()->subDays(5)->toDateString(),
            'data_vencimento' => now()->subDays(1)->toDateString(),
            'valor_total' => 45.00,
            'valor_pago' => 45.00,
            'valor_em_aberto' => 0,
            'estado_pagamento' => 'pago',
            'data_pagamento' => now()->subDay()->toDateString(),
            'tipo' => 'mensalidade',
            'oculta' => false,
            'mes' => now()->format('Y-m'),
        ]);

        FinancialEntry::query()->create([
            'data' => now()->toDateString(),
            'tipo' => 'receita',
            'categoria' => 'Servico',
            'descricao' => 'Receita de movimento paga',
            'documento_ref' => 'REC-1',
            'valor' => 80.00,
            'valor_pago' => 80.00,
            'valor_em_aberto' => 0,
            'estado' => 'pago',
            'data_pagamento' => now()->toDateString(),
            'centro_custo_id' => $costCenter->id,
            'user_id' => $user->id,
            'origem_tipo' => 'movement',
            'origem_modulo' => 'financeiro',
        ]);

        $summary = app(FinanceDashboardService::class)->build();

        $this->assertSame(125.0, $summary['receitas_mes']);
    }

    public function test_dashboard_includes_paid_non_monthly_invoice_in_revenue(): void
    {
        $costCenter = CostCenter::query()->firstOrFail();
        $user = User::factory()->create([
            'nome_completo' => 'Atleta Dashboard Material',
            'email' => 'dashboard-material@example.com',
            'nif' => '951753852',
        ]);

        Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->subDay()->toDateString(),
            'data_emissao' => now()->subDay()->toDateString(),
            'data_vencimento' => now()->addDays(5)->toDateString(),
            'valor_total' => 64.00,
            'valor_pago' => 64.00,
            'valor_em_aberto' => 0,
            'estado_pagamento' => 'pago',
            'data_pagamento' => now()->subDay()->toDateString(),
            'tipo' => 'material',
            'oculta' => false,
            'origem_tipo' => 'stock',
            'origem_id' => 'dashboard-material-origin',
        ]);

        $summary = app(FinanceDashboardService::class)->build();

        $this->assertSame(64.0, $summary['receitas_mes']);
    }

    public function test_dashboard_sums_paid_expense_movements(): void
    {
        $costCenter = CostCenter::query()->firstOrFail();

        FinancialEntry::query()->create([
            'data' => now()->toDateString(),
            'tipo' => 'despesa',
            'categoria' => 'Fornecedor',
            'descricao' => 'Despesa do mes',
            'documento_ref' => 'DESP-1',
            'valor' => 30.00,
            'valor_pago' => 30.00,
            'valor_em_aberto' => 0,
            'estado' => 'pago',
            'data_pagamento' => now()->toDateString(),
            'centro_custo_id' => $costCenter->id,
            'origem_tipo' => 'manual',
            'origem_modulo' => 'financeiro',
        ]);

        $summary = app(FinanceDashboardService::class)->build();

        $this->assertSame(30.0, $summary['despesas_mes']);
    }

    public function test_dashboard_normalizes_negative_paid_expense_movement_to_positive_amount(): void
    {
        $costCenter = CostCenter::query()->firstOrFail();

        Movement::query()->create([
            'classificacao' => 'despesa',
            'data_emissao' => now()->toDateString(),
            'data_vencimento' => now()->toDateString(),
            'valor_total' => -17.40,
            'estado_pagamento' => 'pago',
            'centro_custo_id' => $costCenter->id,
            'tipo' => 'fornecedor',
            'origem_tipo' => 'manual',
            'origem_id' => 'dash-negative-expense',
        ]);

        $summary = app(FinanceDashboardService::class)->build();

        $this->assertSame(17.4, $summary['despesas_mes']);
    }

    public function test_dashboard_counts_overdue_monthly_fees_open_amount(): void
    {
        $costCenter = CostCenter::query()->firstOrFail();
        $user = User::factory()->create([
            'nome_completo' => 'Atleta Dashboard Vencida',
            'email' => 'dashboard-vencida@example.com',
            'nif' => '789789789',
        ]);

        Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->subDays(20)->toDateString(),
            'data_emissao' => now()->subDays(20)->toDateString(),
            'data_vencimento' => now()->subDays(10)->toDateString(),
            'valor_total' => 45.00,
            'valor_pago' => 0,
            'valor_em_aberto' => 45.00,
            'estado_pagamento' => 'vencido',
            'tipo' => 'mensalidade',
            'oculta' => false,
            'mes' => now()->format('Y-m'),
        ]);

        $summary = app(FinanceDashboardService::class)->build();

        $this->assertSame(45.0, $summary['mensalidades_vencidas']);
    }

    public function test_dashboard_groups_revenue_and_expense_by_cost_center(): void
    {
        $centers = CostCenter::query()->take(2)->get();
        $firstCenter = $centers[0];
        $secondCenter = $centers[1] ?? CostCenter::query()->create([
            'codigo' => 'CC-DASH-02',
            'nome' => 'Centro Dashboard 02',
            'tipo' => 'departamento',
            'ativo' => true,
        ]);

        $user = User::factory()->create([
            'nome_completo' => 'Atleta Dashboard Centros',
            'email' => 'dashboard-centros@example.com',
            'nif' => '741741741',
        ]);

        Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $firstCenter->id,
            'data_fatura' => now()->subDays(5)->toDateString(),
            'data_emissao' => now()->subDays(5)->toDateString(),
            'data_vencimento' => now()->subDays(1)->toDateString(),
            'valor_total' => 40.00,
            'valor_pago' => 40.00,
            'valor_em_aberto' => 0,
            'estado_pagamento' => 'pago',
            'data_pagamento' => now()->subDay()->toDateString(),
            'tipo' => 'mensalidade',
            'oculta' => false,
            'mes' => now()->format('Y-m'),
        ]);

        FinancialEntry::query()->create([
            'data' => now()->toDateString(),
            'tipo' => 'receita',
            'categoria' => 'Patrocinio',
            'descricao' => 'Receita centro 1',
            'documento_ref' => 'REC-CC1',
            'valor' => 60.00,
            'valor_pago' => 60.00,
            'valor_em_aberto' => 0,
            'estado' => 'pago',
            'data_pagamento' => now()->toDateString(),
            'centro_custo_id' => $firstCenter->id,
            'origem_tipo' => 'manual',
            'origem_modulo' => 'financeiro',
        ]);

        FinancialEntry::query()->create([
            'data' => now()->toDateString(),
            'tipo' => 'despesa',
            'categoria' => 'Fornecedor',
            'descricao' => 'Despesa centro 2',
            'documento_ref' => 'DESP-CC2',
            'valor' => 25.00,
            'valor_pago' => 25.00,
            'valor_em_aberto' => 0,
            'estado' => 'pago',
            'data_pagamento' => now()->toDateString(),
            'centro_custo_id' => $secondCenter->id,
            'origem_tipo' => 'manual',
            'origem_modulo' => 'financeiro',
        ]);

        $summary = app(FinanceDashboardService::class)->build();

        $firstRow = collect($summary['receitas_despesas_por_centro_custo'])->firstWhere('centro_custo_id', $firstCenter->id);
        $secondRow = collect($summary['receitas_despesas_por_centro_custo'])->firstWhere('centro_custo_id', $secondCenter->id);

        $this->assertNotNull($firstRow);
        $this->assertNotNull($secondRow);
        $this->assertSame(100.0, (float) $firstRow['receitas']);
        $this->assertSame(0.0, (float) $firstRow['despesas']);
        $this->assertSame(0.0, (float) $secondRow['receitas']);
        $this->assertSame(25.0, (float) $secondRow['despesas']);
    }

    public function test_dashboard_pending_amount_includes_partial_non_monthly_entries(): void
    {
        $costCenter = CostCenter::query()->firstOrFail();
        $user = User::factory()->create([
            'nome_completo' => 'Atleta Dashboard Pendente',
            'email' => 'dashboard-pendente@example.com',
            'nif' => '852852852',
        ]);

        FinancialEntry::query()->create([
            'data' => now()->toDateString(),
            'tipo' => 'receita',
            'categoria' => 'Servico',
            'descricao' => 'Receita pendente',
            'documento_ref' => 'PEND-1',
            'valor' => 20.00,
            'valor_pago' => 5.00,
            'valor_em_aberto' => 15.00,
            'estado' => 'parcial',
            'centro_custo_id' => $costCenter->id,
            'user_id' => $user->id,
            'origem_tipo' => 'manual',
            'origem_modulo' => 'financeiro',
        ]);

        Movement::query()->create([
            'user_id' => $user->id,
            'classificacao' => 'despesa',
            'data_emissao' => now()->toDateString(),
            'data_vencimento' => now()->toDateString(),
            'valor_total' => 12.00,
            'estado_pagamento' => 'pendente',
            'centro_custo_id' => $costCenter->id,
            'tipo' => 'servico',
            'origem_tipo' => 'manual',
            'origem_id' => null,
            'nome_manual' => 'Despesa pendente legacy',
        ]);

        $summary = app(FinanceDashboardService::class)->build();

        $this->assertSame(27.0, $summary['movimentos_pendentes']);
    }

    public function test_financeiro_index_includes_dashboard_data_from_backend_payload(): void
    {
        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();

        $response = $this->actingAs($admin)->get(route('financeiro.index'));

        $response->assertOk();
        $response->assertSee('dashboardData', false);
        $response->assertSee('receitas_mes', false);
        $response->assertSee('mensalidades_vencidas', false);
    }

    public function test_financeiro_index_marks_zero_paid_zero_open_entry_as_not_applicable(): void
    {
        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $costCenter = CostCenter::query()->firstOrFail();
        $entry = FinancialEntry::query()->create([
            'data' => '2026-01-01',
            'tipo' => 'receita',
            'categoria' => 'Saldo inicial',
            'descricao' => 'Valor Transitado',
            'valor' => 15062.16,
            'valor_pago' => 0,
            'valor_em_aberto' => 0,
            'estado' => 'pendente',
            'centro_custo_id' => $costCenter->id,
            'origem_tipo' => 'manual',
            'origem_modulo' => 'financeiro',
        ]);

        Cache::flush();

        $response = $this->inertiaGetAs($admin, route('financeiro.index', ['fresh' => 1]));
        $movement = collect($response->json('props.movimentosFinanceiros'))
            ->firstWhere('financial_entry_id', $entry->id);

        $response->assertOk();
        $this->assertNotNull($movement);
        $this->assertSame('por_pagar', $movement['estado_pagamento']);
        $this->assertSame('nao_aplicavel', $movement['estado_pagamento_exibicao']);
        $this->assertSame(0.0, (float) $movement['valor_pago']);
        $this->assertSame(0.0, (float) $movement['valor_em_aberto']);
    }

    public function test_financeiro_index_exposes_only_active_payment_methods(): void
    {
        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();

        PaymentMethod::query()->create([
            'codigo' => 'teste-ativo',
            'nome' => 'Teste Ativo',
            'requer_linha_bancaria' => false,
            'ativo' => true,
            'ordem' => 99,
        ]);

        PaymentMethod::query()->create([
            'codigo' => 'teste-inativo',
            'nome' => 'Teste Inativo',
            'requer_linha_bancaria' => false,
            'ativo' => false,
            'ordem' => 100,
        ]);

        Cache::flush();

        $response = $this->inertiaGetAs($admin, route('financeiro.index', ['fresh' => 1]));
        $methods = collect($response->json('props.paymentMethods'));

        $response->assertOk();
        $this->assertTrue($methods->contains(fn (array $item): bool => ($item['codigo'] ?? null) === 'teste-ativo'));
        $this->assertFalse($methods->contains(fn (array $item): bool => ($item['codigo'] ?? null) === 'teste-inativo'));
    }

    public function test_financeiro_index_exposes_only_monthly_invoices_in_mensalidades_payload(): void
    {
        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $costCenter = CostCenter::query()->firstOrFail();
        $user = User::factory()->create([
            'nome_completo' => 'Atleta Payload Mensalidades',
            'email' => 'payload-mensalidades@example.com',
            'nif' => '963852741',
        ]);

        $monthlyInvoice = Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->subDays(15)->toDateString(),
            'data_emissao' => now()->subDays(15)->toDateString(),
            'data_vencimento' => now()->subDays(5)->toDateString(),
            'valor_total' => 30.00,
            'valor_pago' => 0,
            'valor_em_aberto' => 30.00,
            'estado_pagamento' => 'pendente',
            'tipo' => 'mensalidade',
            'oculta' => false,
            'mes' => now()->format('Y-m'),
        ]);

        Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->subDays(10)->toDateString(),
            'data_emissao' => now()->subDays(10)->toDateString(),
            'data_vencimento' => now()->subDays(2)->toDateString(),
            'valor_total' => 45.00,
            'valor_pago' => 0,
            'valor_em_aberto' => 45.00,
            'estado_pagamento' => 'pendente',
            'tipo' => 'servico',
            'oculta' => false,
        ]);

        Cache::flush();

        $response = $this->inertiaGetAs($admin, route('financeiro.index', ['fresh' => 1]));

        $response->assertOk();
        $response->assertJsonPath('component', 'Financeiro/Index');
        $response->assertJsonCount(1, 'props.mensalidadesFaturas');
        $response->assertJsonPath('props.mensalidadesFaturas.0.id', $monthlyInvoice->id);
        $response->assertJsonPath('props.mensalidadesFaturas.0.tipo', 'mensalidade');
        $response->assertJsonPath('props.mensalidadesFaturas.0.estado_pagamento', 'vencido');
    }

    public function test_financeiro_index_exposes_canonical_movements_payload_without_monthly_invoices(): void
    {
        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $costCenter = CostCenter::query()->firstOrFail();
        $user = User::factory()->create([
            'nome_completo' => 'Atleta Payload Movimentos',
            'email' => 'payload-movimentos@example.com',
            'nif' => '147258369',
        ]);

        Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->subDays(15)->toDateString(),
            'data_emissao' => now()->subDays(15)->toDateString(),
            'data_vencimento' => now()->subDays(5)->toDateString(),
            'valor_total' => 30.00,
            'valor_pago' => 0,
            'valor_em_aberto' => 30.00,
            'estado_pagamento' => 'pendente',
            'tipo' => 'mensalidade',
            'oculta' => false,
            'mes' => now()->format('Y-m'),
        ]);

        $legacyMovement = Movement::query()->create([
            'user_id' => $user->id,
            'classificacao' => 'receita',
            'data_emissao' => now()->subDays(2)->toDateString(),
            'data_vencimento' => now()->addDay()->toDateString(),
            'valor_total' => 70.00,
            'estado_pagamento' => 'pendente',
            'centro_custo_id' => $costCenter->id,
            'tipo' => 'servico',
            'origem_tipo' => 'manual',
            'origem_id' => null,
            'nome_manual' => 'Receita legacy',
        ]);

        $canonicalEntry = FinancialEntry::query()->create([
            'data' => now()->toDateString(),
            'tipo' => 'despesa',
            'categoria' => 'Fornecedor',
            'descricao' => 'Despesa canonica manual',
            'documento_ref' => 'DESP-CAN-1',
            'valor' => 25.00,
            'valor_pago' => 0,
            'valor_em_aberto' => 25.00,
            'estado' => 'pendente',
            'centro_custo_id' => $costCenter->id,
            'user_id' => $user->id,
            'origem_tipo' => 'manual',
            'origem_modulo' => 'financeiro',
            'entidade_nome' => 'Fornecedor Canonico',
        ]);

        Cache::flush();

        $response = $this->inertiaGetAs($admin, route('financeiro.index', ['fresh' => 1]));
        $movimentosFinanceiros = collect($response->json('props.movimentosFinanceiros'));

        $response->assertOk();
        $response->assertJsonPath('component', 'Financeiro/Index');
        $response->assertJsonCount(2, 'props.movimentosFinanceiros');

        $this->assertTrue($movimentosFinanceiros->contains(fn (array $item): bool =>
            ($item['movimento_id'] ?? null) === $legacyMovement->id
            && ($item['source_kind'] ?? null) === 'movement'
            && ($item['classificacao'] ?? null) === 'receita'
        ));

        $this->assertTrue($movimentosFinanceiros->contains(fn (array $item): bool =>
            ($item['financial_entry_id'] ?? null) === $canonicalEntry->id
            && ($item['source_kind'] ?? null) === 'financial_entry'
            && ($item['classificacao'] ?? null) === 'despesa'
        ));
    }

    public function test_financeiro_index_exposes_only_monthly_and_revenue_fiscal_requests(): void
    {
        $admin = User::query()->where('email', 'admin@test.com')->firstOrFail();
        $costCenter = CostCenter::query()->firstOrFail();
        $user = User::factory()->create([
            'nome_completo' => 'Atleta Fila Fiscal',
            'email' => 'fila-fiscal@example.com',
            'nif' => '963852741',
        ]);

        $monthlyInvoice = Invoice::query()->create([
            'user_id' => $user->id,
            'centro_custo_id' => $costCenter->id,
            'data_fatura' => now()->subDays(8)->toDateString(),
            'data_emissao' => now()->subDays(8)->toDateString(),
            'data_vencimento' => now()->subDays(2)->toDateString(),
            'valor_total' => 35.00,
            'valor_pago' => 35.00,
            'valor_em_aberto' => 0,
            'estado_pagamento' => 'pago',
            'tipo' => 'mensalidade',
            'oculta' => false,
            'mes' => now()->format('Y-m'),
        ]);

        $revenueEntry = FinancialEntry::query()->create([
            'data' => now()->subDay()->toDateString(),
            'tipo' => 'receita',
            'categoria' => 'Servicos',
            'descricao' => 'Receita liquidada fiscalizavel',
            'documento_ref' => 'REC-FISC-1',
            'valor' => 55.00,
            'valor_pago' => 55.00,
            'valor_em_aberto' => 0,
            'estado' => 'pago',
            'data_pagamento' => now()->subDay()->toDateString(),
            'centro_custo_id' => $costCenter->id,
            'user_id' => $user->id,
            'origem_tipo' => 'manual',
            'origem_modulo' => 'financeiro',
            'entidade_nome' => 'Cliente Receita',
        ]);

        $expenseEntry = FinancialEntry::query()->create([
            'data' => now()->subDay()->toDateString(),
            'tipo' => 'despesa',
            'categoria' => 'Fornecedores',
            'descricao' => 'Despesa liquidada sem fila fiscal',
            'documento_ref' => 'DESP-FISC-1',
            'valor' => 20.00,
            'valor_pago' => 20.00,
            'valor_em_aberto' => 0,
            'estado' => 'pago',
            'data_pagamento' => now()->subDay()->toDateString(),
            'centro_custo_id' => $costCenter->id,
            'user_id' => $user->id,
            'origem_tipo' => 'manual',
            'origem_modulo' => 'financeiro',
            'entidade_nome' => 'Fornecedor Despesa',
        ]);

        $monthlyRequest = FiscalDocumentRequest::query()->create([
            'invoice_id' => $monthlyInvoice->id,
            'user_id' => $user->id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_PENDING,
            'priority' => FiscalDocumentRequest::PRIORITY_NORMAL,
            'amount' => 35.00,
            'customer_name' => $user->nome_completo,
            'internal_reference' => 'MENS-QUEUE-1',
        ]);

        $revenueRequest = FiscalDocumentRequest::query()->create([
            'financial_entry_id' => $revenueEntry->id,
            'user_id' => $user->id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_PENDING,
            'priority' => FiscalDocumentRequest::PRIORITY_NORMAL,
            'amount' => 55.00,
            'customer_name' => $user->nome_completo,
            'internal_reference' => 'REV-QUEUE-1',
        ]);

        FiscalDocumentRequest::query()->create([
            'financial_entry_id' => $expenseEntry->id,
            'user_id' => $user->id,
            'provider' => FiscalDocumentRequest::PROVIDER_WINTOUCH,
            'document_type' => FiscalDocumentRequest::DOCUMENT_TYPE_RECEIPT,
            'status' => FiscalDocumentRequest::STATUS_PENDING,
            'priority' => FiscalDocumentRequest::PRIORITY_NORMAL,
            'amount' => 20.00,
            'customer_name' => 'Fornecedor Despesa',
            'internal_reference' => 'DESP-QUEUE-1',
        ]);

        Cache::flush();

        $response = $this->inertiaGetAs($admin, route('financeiro.index', ['fresh' => 1]));
        $fiscalRequests = collect($response->json('props.fiscalRequests'));

        $response->assertOk();
        $response->assertJsonPath('component', 'Financeiro/Index');

        $this->assertTrue($fiscalRequests->contains(fn (array $item): bool =>
            ($item['id'] ?? null) === $monthlyRequest->id
            && ($item['invoice_id'] ?? null) === $monthlyInvoice->id
        ));

        $this->assertTrue($fiscalRequests->contains(fn (array $item): bool =>
            ($item['id'] ?? null) === $revenueRequest->id
            && ($item['financial_entry_id'] ?? null) === $revenueEntry->id
        ));

        $this->assertFalse($fiscalRequests->contains(fn (array $item): bool =>
            ($item['financial_entry_id'] ?? null) === $expenseEntry->id
        ));
    }

    public function test_material_sales_are_visible_once_and_paid_sales_enter_fiscal_queue(): void
    {
        $admin = User::where('email', 'admin@test.com')->firstOrFail();
        $user = User::factory()->athlete()->create();
        $sales = collect(['logistics_request', 'store_order'])->map(function ($origin) use ($user) {
            return Invoice::create([
                'user_id' => $user->id, 'tipo' => 'material', 'origem_tipo' => $origin,
                'origem_id' => (string) \Illuminate\Support\Str::uuid(),
                'data_fatura' => now()->toDateString(), 'data_emissao' => now()->toDateString(),
                'data_vencimento' => now()->addDay()->toDateString(), 'valor_total' => 35,
                'valor_pago' => 0, 'valor_em_aberto' => 35, 'estado_pagamento' => 'pendente', 'oculta' => false,
            ]);
        });
        $paid = $sales->last();
        $paid->update(['valor_pago' => 35, 'valor_em_aberto' => 0, 'estado_pagamento' => 'pago', 'data_pagamento' => now()->toDateString()]);
        Cache::flush();
        $response = $this->inertiaGetAs($admin, route('financeiro.index', ['fresh' => 1]))->assertOk();
        $rows = collect($response->json('props.movimentosFinanceiros'));
        foreach ($sales as $sale) {
            $matches = $rows->where('invoice_id', $sale->id);
            $this->assertCount(1, $matches);
            $this->assertSame($user->id, $matches->first()['user_id']);
            $this->assertSame('material', $matches->first()['tipo']);
        }
        $this->assertSame(35.0, (float) $rows->firstWhere('invoice_id', $sales->first()->id)['valor_em_aberto']);
        $this->assertTrue(collect($response->json('props.fiscalRequests'))->contains('invoice_id', $paid->id));
        $this->assertFalse(collect($response->json('props.fiscalRequests'))->contains('invoice_id', $sales->first()->id));
        $this->getJson(route('financeiro.invoices.open', ['user_id' => $user->id]))->assertOk()->assertJsonFragment(['id' => $sales->first()->id]);
    }

    private function inertiaGetAs(User $user, string $uri)
    {
        $inertiaVersion = app(HandleInertiaRequests::class)->version(request());

        return $this->actingAs($user)->withHeaders([
            'X-Inertia' => 'true',
            'X-Requested-With' => 'XMLHttpRequest',
            'X-Inertia-Version' => (string) $inertiaVersion,
        ])->get($uri);
    }
}
