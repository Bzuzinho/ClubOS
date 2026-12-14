<?php

namespace Tests\Feature\Financeiro;

use App\Models\FinancialEntry;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancePeriodTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
    }

    public function test_season_carries_august_and_december_payment_is_cash_in_january(): void
    {
        $this->actingAs($admin = User::factory()->admin()->create());
        foreach (['2026-08-31', '2027-08-01'] as $date) {
            FinancialEntry::create([
                'data' => $date, 'tipo' => 'receita', 'categoria' => 'Servicos',
                'descricao' => 'Agosto', 'valor' => 20, 'valor_pago' => 20,
                'estado' => 'pago', 'data_pagamento' => $date,
            ]);
        }
        Invoice::create([
            'user_id' => $admin->id, 'data_fatura' => '2026-12-01', 'mes' => '2026-12',
            'data_emissao' => '2026-12-01', 'data_vencimento' => '2026-12-08',
            'valor_total' => 30, 'valor_pago' => 30, 'valor_em_aberto' => 0,
            'estado_pagamento' => 'pago', 'data_pagamento' => '2027-01-05',
            'tipo' => 'mensalidade', 'oculta' => false,
        ]);
        $requests = \App\Models\FiscalDocumentRequest::count();
        $url = route('financeiro.period-dashboard');
        $this->getJson($url.'?from=2026-09-01&to=2027-07-31')->assertOk()
            ->assertJsonPath('opening', 20)->assertJsonPath('closing', 50)
            ->assertJsonCount(11, 'evolucao_mensal_ultimos_6_meses');
        $this->getJson($url.'?from=2026-01-01&to=2026-12-31')->assertJsonPath('closing', 20);
        $this->getJson($url.'?from=2027-01-01&to=2027-12-31')->assertJsonPath('opening', 20)
            ->assertJsonPath('receitas_mes', 50);
        $this->getJson($url)->assertJsonPath('closing', 70);
        $this->getJson($url.'?section=invoices')->assertOk()->assertJsonCount(1, 'faturas');
        $this->getJson($url.'?section=movements')->assertOk()->assertJsonCount(2, 'lancamentos');
        $this->getJson($url.'?section=fiscal')->assertOk()->assertJsonCount($requests, 'fiscalRequests');
    }

    public function test_history_and_partial_ranges(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->getJson(route('financeiro.period-dashboard').'?from=2026-09-01')->assertUnprocessable();
        $url = route('financeiro.bank-statements.period');
        $this->getJson($url.'?history=1&page=1')->assertOk()->assertJsonCount(0);
        $this->getJson($url.'?history=1&date_from=2026-09-01')->assertUnprocessable();
    }
}
